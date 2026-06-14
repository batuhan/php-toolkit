<?php

namespace WordPress\Git;

use WordPress\ByteStream\MemoryPipe;
use WordPress\Git\Model\Commit;
use WordPress\Git\Protocol\GitProtocolEncoderPipe;
use WordPress\Git\Protocol\Parser\GitProtocolDecoder;
use WordPress\Git\Protocol\Parser\PacketParser;
use WordPress\HttpServer\Response\ResponseWriteStream;

/**
 * Implement Git server protocol v2
 * https://git-scm.com/docs/protocol-v2
 */
class GitEndpoint {
	/**
	 * @var GitRepository
	 */
	private $repository;
	private $options;

	public function __construct( GitRepository $repository, $options = array() ) {
		$this->repository = $repository;
		$this->options    = $options;
	}

	public function handle_request( $path, $request_bytes, ResponseWriteStream $http_response ) {
		if ( preg_match( '#^/info/refs\?service=#', $path ) && ! in_array( $path, array( '/info/refs?service=git-upload-pack', '/info/refs?service=git-receive-pack' ), true ) ) {
			$this->send_forbidden_service( $http_response );
			return null;
		}

		$git_response = new GitProtocolEncoderPipe();
		$result = null;
		switch ( $path ) {
			case '/HEAD':
				$this->send_head_ref( $http_response );
				return null;
			case '/info/refs':
				$this->send_dumb_info_refs( $http_response );
				return null;
			case '/info/refs?service=git-upload-pack':
				$this->send_protocol_v2_headers( $http_response, 'git-upload-pack' );
				$git_response->append_packet_lines(
					array(
						"# service=git-upload-pack\n",
						'0000',
						"version 2\n",
						"agent=git/github-395dce4f6ecf\n",
						"ls-refs=unborn\n",
						"fetch=shallow wait-for-done filter\n",
						"server-option\n",
						"object-format=sha1\n",
						'0000',
					)
				);
				break;
			case '/info/refs?service=git-receive-pack':
				$this->send_protocol_v2_headers( $http_response, 'git-receive-pack' );
				$git_response->append_packet_lines(
					array(
						"# service=git-receive-pack\n",
						'0000',
					)
				);
				$this->respond_with_ls_refs(
					$git_response,
					array(
						'capabilities' => 'report-status report-status-v2 delete-refs side-band-64k ofs-delta atomic object-format=sha1 quiet agent=github/spokes-receive-pack-bff11521ff0f3fc96efd2ba7a18ecebb89dc6949 session-id=26DD:527D3:3A481E46:3BF47E4D:677BF4BA push-options',
						'advertise-empty-capabilities' => true,
					)
				);
				break;
			case '/git-upload-pack':
				$this->send_protocol_v2_headers( $http_response, 'git-upload-pack' );
				$http_response->send_header( 'Content-Type', 'application/x-git-upload-pack-result' );
				$parsed = $this->parse_message( $request_bytes );
				switch ( $parsed['capabilities']['command'] ) {
					case 'ls-refs':
						$this->handle_ls_refs_request( $request_bytes, $git_response );
						break;
					case 'fetch':
						$this->handle_fetch_request( $request_bytes, $git_response );
						break;
					default:
						throw new GitException( 'Unknown command: ' . $parsed['capabilities']['command'] );
				}
				break;
			case '/git-receive-pack':
				$this->send_protocol_v2_headers( $http_response, 'git-receive-pack' );
				$http_response->send_header( 'Content-Type', 'application/x-git-receive-pack-result' );
				$http_response->send_header( 'Cache-Control', 'no-cache' );
				$result = $this->handle_push_request( $request_bytes, $git_response );
				$git_response->close_writing();
				break;
			default:
				throw new GitException( 'Unknown path: ' . $path );
		}
		$git_response->close_writing();

		// @TODO: Simplify this with a method such as pipe_to() or
		// a pulling class such as GitHttpResponse.
		while ( true ) {
			$available = $git_response->pull( 65536 );
			if ( 0 === $available && $git_response->reached_end_of_data() ) {
				break;
			}
			$http_response->append_bytes( $git_response->consume( $available ) );
		}
		$http_response->close_writing();

		return $result;
	}

	private function send_head_ref( ResponseWriteStream $response ) {
		$head = $this->repository->get_branch_tip( 'HEAD', array( 'follow_symrefs' => false ) );
		$body = rtrim( $head, "\r\n" ) . "\n";
		if ( '' === trim( $body ) ) {
			$body = "ref: refs/heads/trunk\n";
		}

		$response->send_http_code( 200 );
		$response->send_header( 'Content-Type', 'text/plain; charset=utf-8' );
		$response->send_header( 'Cache-Control', 'no-cache' );
		$response->send_header( 'Content-Length', strlen( $body ) );
		$response->append_bytes( $body );
		$response->close_writing();
	}

	private function send_dumb_info_refs( ResponseWriteStream $response ) {
		$refs = array();
		foreach ( $this->repository->list_refs() as $ref_name => $ref_hash ) {
			$logical_ref_name = $this->logical_ref_name( $ref_name );
			if ( null === $logical_ref_name || 'HEAD' === $logical_ref_name ) {
				continue;
			}
			$refs[ $logical_ref_name ] = $ref_hash;
		}
		ksort( $refs, SORT_STRING );

		$body = '';
		foreach ( $refs as $ref_name => $ref_hash ) {
			$body .= $ref_hash . "\t" . $ref_name . "\n";
		}

		$response->send_http_code( 200 );
		$response->send_header( 'Content-Type', 'text/plain; charset=utf-8' );
		$response->send_header( 'Cache-Control', 'no-cache' );
		$response->append_bytes( $body );
		$response->close_writing();
	}

	private function send_forbidden_service( ResponseWriteStream $response ) {
		$response->send_http_code( 403 );
		$response->send_header( 'Content-Type', 'text/plain; charset=utf-8' );
		$response->send_header( 'Cache-Control', 'no-cache' );
		$response->append_bytes( "forbidden service\n" );
		$response->close_writing();
	}

	private function send_protocol_v2_headers( ResponseWriteStream $response, $service ) {
		$response->send_header( 'Content-Type', 'application/x-' . $service . '-advertisement' );
		$response->send_header( 'Cache-Control', 'no-cache' );
		$response->send_header( 'Git-Protocol', 'version=2' );
	}

	/**
	 * Handle Git protocol v2 ls-refs command
	 *
	 * `ls-refs` is the command used to request a reference advertisement in v2.
	 * Unlike the current reference advertisement, ls-refs takes in arguments
	 * which can be used to limit the refs sent from the server.
	 *
	 * Additional features not supported in the base command will be advertised as
	 * the value of the command in the capability advertisement in the form of a space
	 * separated list of features: "<command>=<feature 1> <feature 2>"
	 *
	 * ls-refs takes in the following arguments:
	 *
	 * symrefs
	 * In addition to the object pointed by it, show the underlying ref
	 * pointed by it when showing a symbolic ref.
	 *
	 * peel
	 * Show peeled tags.
	 *
	 * ref-prefix <prefix>
	 * When specified, only references having a prefix matching one of
	 * the provided prefixes are displayed. Multiple instances may be
	 * given, in which case references matching any prefix will be
	 * shown. Note that this is purely for optimization; a server MAY
	 * show refs not matching the prefix if it chooses, and clients
	 * should filter the result themselves.
	 *
	 * unborn
	 * The server will send information about HEAD even if it is a symref
	 * pointing to an unborn branch in the form "unborn HEAD symref-target:<target>".
	 *
	 * @see https://git-scm.com/docs/protocol-v2#_ls_refs
	 *
	 * @param  array                  $request_bytes  The parsed request data
	 * @param  GitProtocolEncoderPipe $git_response   The response encoder
	 */
	public function handle_ls_refs_request( $request_bytes, GitProtocolEncoderPipe $git_response ) {
		$parsed = $this->parse_message( $request_bytes );
		if ( ! $parsed ) {
			// return false;.
		}

		$this->respond_with_ls_refs(
			$git_response,
			array(
				'ref-prefix'   => $parsed['arguments']['ref-prefix'] ?? array( '' ),
				'capabilities' => 'multi_ack thin-pack side-band side-band-64k ofs-delta shallow deepen-since deepen-not deepen-relative no-progress include-tag multi_ack_detailed allow-tip-sha1-in-want allow-reachable-sha1-in-want no-done symref=HEAD:refs/heads/trunk filter object-format=sha1 agent=git/github-395dce4f6ecf',
			)
		);
	}

	private function respond_with_ls_refs( GitProtocolEncoderPipe $git_response, $options ) {
		$ref_prefixes              = $options['ref-prefix'] ?? array( '' );
		$capabilities_to_advertise = $options['capabilities'];

		$refs = $this->repository->list_refs( $this->storage_ref_prefixes( $ref_prefixes ) );
		if ( empty( $refs ) && ! empty( $options['advertise-empty-capabilities'] ) ) {
			$git_response->append_packet_line( Commit::NULL_HASH . " capabilities^{}\0$capabilities_to_advertise\n" );
			$git_response->append_packet_line( '0000' );
			return;
		}
		reset( $refs );
		$first_ref = key( $refs );
		foreach ( $refs as $ref_name => $ref_hash ) {
			$logical_ref_name = $this->logical_ref_name( $ref_name );
			if ( null === $logical_ref_name ) {
				continue;
			}
			$line = $ref_hash . ' ' . $logical_ref_name;
			if ( $ref_name === $first_ref ) {
				$line .= "\0$capabilities_to_advertise";
			}
			// Format: <hash> <refname>\n.
			$git_response->append_packet_line(
				$line . "\n"
			);
		}
		// End the response with 0000.
		$git_response->append_packet_line( '0000' );
	}

	/**
	 * Capability Advertisement
	 *
	 * A server which decides to communicate (based on a request from a client) using
	 * protocol version 2, notifies the client by sending a version string in its initial
	 * response followed by an advertisement of its capabilities. Each capability is a key
	 * with an optional value. Clients must ignore all unknown keys. Semantics of unknown
	 * values are left to the definition of each key. Some capabilities will describe
	 * command which can be requested to be executed by the client.
	 *
	 * capability-advertisement = protocol-version
	 *      capability-list
	 *      flush-pkt
	 *
	 * protocol-version = PKT-LINE("version 2" LF)
	 * capability-list = *capability
	 * capability = PKT-LINE(key[=value] LF)
	 *
	 * key = 1*(ALPHA | DIGIT | "-_")
	 * value = 1*(ALPHA | DIGIT | " -_.,?\/{}[]()<>!@#$%^&*+=:;")
	 * flush-pkt = PKT-LINE("0000" LF)
	 *
	 * @see https://git-scm.com/docs/protocol-v2#_capability_advertisement
	 * @return string The capability advertisement in Git protocol v2 format
	 */
	public function capability_advertise() {
		return "version 2\n" .
				"agent=git/2.37.3\n" .
				'0000';
	}

	public function parse_message( $request_bytes_bytes ) {
		$packet_parser = new PacketParser();
		$packet_parser->append_bytes( $request_bytes_bytes );
		$modes = array( 'capabilities', 'arguments', 'done' );
		$mode  = array_shift( $modes );

		$capabilities = array();
		$arguments    = array();
		// @TODO: Fix PacketParser to avoid emiting duplicate packets.
		while ( $packet_parser->next_token() ) {
			if ( '#packet' !== $packet_parser->get_packet_type() ) {
				$mode = array_shift( $modes );
				continue;
			}
			if ( '#packet-body' !== $packet_parser->get_token_type() ) {
				continue;
			}
			$packet = $packet_parser->get_body_chunk();
			switch ( $mode ) {
				case 'capabilities':
					if ( false !== strpos( $packet, '=' ) ) {
						list( $key, $value )  = explode( '=', $packet );
						$capabilities[ $key ] = $value;
					} else {
						$capabilities[ $packet ] = true;
					}
					break;
				case 'arguments':
					$space_at = strpos( $packet, ' ' );
					if ( false === $space_at ) {
						$key   = $packet;
						$value = true;
					} else {
						$key   = substr( $packet, 0, $space_at );
						$value = substr( $packet, $space_at + 1 );
					}

					if ( ! array_key_exists( $key, $arguments ) ) {
						$arguments[ $key ] = array();
					}
					$arguments[ $key ][] = $value;
					break;
				case 'done':
					break 2;
			}
		}

		return array(
			'capabilities' => $capabilities,
			'arguments'    => $arguments,
		);
	}

	/**
	 * Handle Git protocol v2 fetch command with "want" packets
	 *
	 * @param  array $request_bytes  The parsed request data
	 *
	 * @return string The response in Git protocol v2 format containing the pack data
	 */
	public function handle_fetch_request( $request_bytes, GitProtocolEncoderPipe $git_response ) {
		$parsed = $this->parse_message( $request_bytes );
		if ( ! $parsed || empty( $parsed['arguments']['want'] ) ) {
			return false;
		}

		$filter_raw = $parsed['arguments']['filter'][0] ?? null;
		$filter     = $this->parse_filter( $filter_raw );
		if ( false === $filter ) {
			throw new GitException( 'Invalid filter: ' . $filter_raw );
		}

		$have_oids = array(
			Commit::NULL_HASH => true,
		);
		if ( isset( $parsed['arguments']['have'] ) ) {
			foreach ( $parsed['arguments']['have'] as $have_hash ) {
				$have_oids[ $have_hash ] = true;
			}
		}

		$depth           = $this->fetch_depth( $parsed );
		$objects_to_send = array();
		$acks            = array();
		$shallow_oids    = array();
		foreach ( $parsed['arguments']['want'] as $want_hash ) {
			// For all the requested non-shallow commits, find
			// most recent parent commit the client we have in
			// common with the client.
			$common_parent_hash = Commit::NULL_HASH;
			$commit_hash        = $want_hash;
			$commit_depth       = 0;
			while ( true ) {
				$reader            = $this->repository->read_object( $commit_hash );
				$objects_to_send[] = $commit_hash;
				if ( 'commit' !== $reader->get_object_type_name() ) {
					// Just send non-commit objects as they are. It would be lovely to
					// delta-compress them in the future.
					continue 2;
				}

				$parsed_commit = $reader->as_commit();
				if ( empty( $parsed_commit->parents ) ) {
					$common_parent_hash = Commit::NULL_HASH;
					break;
				}

				++$commit_depth;
				if ( null !== $depth && $commit_depth >= $depth ) {
					$shallow_oids[ $commit_hash ] = true;
					$common_parent_hash           = $parsed_commit->get_first_parent_hash();
					break;
				}

				// @TODO: Support multiple parents.
				$commit_hash = $parsed_commit->get_first_parent_hash();
				if ( isset( $have_oids[ $commit_hash ] ) ) {
					$common_parent_hash = $commit_hash;
					break;
				}
			}

			// For each wanted commit, find objects not present in any of the have commits.
			$new_objects = $this->repository->find_objects_added_since(
				$want_hash,
				$common_parent_hash
			);
			if ( false !== $new_objects ) {
				$objects_to_send = array_merge(
					$objects_to_send,
					$new_objects
				);
			}
			if ( isset( $shallow_oids[ $commit_hash ] ) ) {
				$boundary_commit = $this->repository->read_object( $commit_hash )->as_commit();
				$objects_to_send[] = $boundary_commit->tree;
				$objects_to_send = array_merge(
					$objects_to_send,
					get_all_descendant_oids_in_tree( $this->repository, $boundary_commit->tree )
				);
			}
			if ( ! Commit::is_null_hash( $common_parent_hash ) ) {
				$acks[] = $common_parent_hash;
			}
		}
		$acks = array_unique( $acks );
		if ( isset( $parsed['arguments']['have'] ) && count( $parsed['arguments']['have'] ) > 0 ) {
			$git_response->append_packet_line( "acknowledgments\n" );
			if ( count( $acks ) > 0 ) {
				foreach ( $acks as $ack ) {
					$git_response->append_packet_line( "ACK $ack\n" );
				}
			} else {
				$git_response->append_packet_line( "NAK\n" );
			}
			$git_response->append_packet_line( "ready\n" );
			$git_response->append_packet_line( '0001' );
		}

		// Pack the objects.
		$objects_to_send = array_unique( $objects_to_send );
		$pack_objects    = array();
		foreach ( $objects_to_send as $oid ) {
			$reader = $this->repository->read_object( $oid );

			// Apply blob filters if specified.
			if ( 'blob' === $reader->get_object_type_name() ) {
				if ( 'blob' === $filter['type'] ) {
					if ( 'none' === $filter['filter'] ) {
						continue; // Skip all blobs.
					} elseif ( 'limit' === $filter['filter'] ) {
						$size = $reader->get_uncompressed_size();
						if ( $size > $filter['size'] ) {
							continue; // Skip large blobs.
						}
					}
				}
			}

			$pack_objects[] = $oid;
		}

		if ( ! empty( $shallow_oids ) ) {
			$git_response->append_packet_line( "shallow-info\n" );
			foreach ( array_keys( $shallow_oids ) as $shallow_oid ) {
				$git_response->append_packet_line( "shallow $shallow_oid\n" );
			}
			$git_response->append_packet_line( '0001' );
		}

		$git_response->append_packet_line( "packfile\n" );
		$git_response->append_packfile( $this->repository, $pack_objects, $multiplex = true );
		$git_response->append_packet_line( '0000' );

		return true;
	}

	private function fetch_depth( $parsed ) {
		if ( ! isset( $parsed['arguments']['deepen'] ) ) {
			return null;
		}
		$depth = (int) ( $parsed['arguments']['deepen'][0] ?? 0 );
		if ( $depth < 1 ) {
			throw new GitException( 'Invalid deepen value' );
		}

		return $depth;
	}

	/**
	 * Handle Git protocol v2 push command
	 *
	 * @param  string                 $request_bytes  The request data
	 * @param  GitProtocolEncoderPipe $git_response   The response encoder
	 *
	 * @return bool Success status
	 */
	public function handle_push_request( $request_bytes, GitProtocolEncoderPipe $git_response ) {
		$protocol_reader = new GitProtocolDecoder(
			new MemoryPipe( $request_bytes ),
			array( 'write_to_repository' => $this->repository )
		);
		$commands        = $this->parse_push_commands( $protocol_reader );
		if ( empty( $commands ) ) {
			$git_response->append_error_packet_line( "error header is empty\n" );
			$git_response->append_error_packet_line( '0000' );

			return false;
		}
		if ( in_array( 'push-options', $commands[0]['capabilities'], true ) ) {
			$this->consume_push_options( $protocol_reader );
		}

		$validation_error = $this->validate_push_commands( $commands );
		if ( $validation_error ) {
			$git_response->append_error_packet_line( $validation_error );
			$git_response->append_error_packet_line( '0000' );
			return false;
		}

		if ( $this->push_commands_include_pack( $commands ) ) {
			try {
				while ( $protocol_reader->next_token() ) {
				}
			} catch ( GitException $e ) {
				$git_response->append_error_packet_line( "error unpack failed\n" );
				$git_response->append_error_packet_line( '0000' );

				return false;
			}

			$validation_error = $this->validate_push_commands( $commands );
			if ( $validation_error ) {
				$git_response->append_error_packet_line( $validation_error );
				$git_response->append_error_packet_line( '0000' );
				return false;
			}
		}

		$git_response->append_sideband_packet_line( "unpack ok\n" );

		$updates = array();
		try {
			foreach ( $commands as $command ) {
				$old_oid = $command['old_oid'];
				$new_oid = $command['new_oid'];
				$ref_name = $command['ref_name'];
				$storage_ref_name = $this->storage_ref_name( $ref_name );
				if ( Commit::is_null_hash( $new_oid ) ) {
					if ( ! $this->repository->delete_branch( $storage_ref_name ) ) {
						$git_response->append_error_packet_line( "error $ref_name delete failed\n" );
						$git_response->append_error_packet_line( '0000' );

						return false;
					}
				} else {
					$this->repository->read_object( $new_oid );
					$this->repository->set_branch_tip( $storage_ref_name, $new_oid );
				}
				$updates[] = array(
					'ref'    => $ref_name,
					'before' => $old_oid,
					'after'  => $new_oid,
				);
				$git_response->append_sideband_packet_line( "ok $ref_name\n" );
			}
		} catch ( GitException $e ) {
			$git_response->append_error_packet_line( "error processing pack\n" );
			$git_response->append_error_packet_line( '0000' );

			return false;
		}

		$git_response->append_sideband_packet_line( '0000' );
		$git_response->append_packet_line( '0000' );

		return array_merge(
			$updates[0],
			array(
				'updates' => $updates,
			)
		);
	}

	private function validate_push_commands( $commands ) {
		foreach ( $commands as $command ) {
			$old_oid = $command['old_oid'];
			$new_oid = $command['new_oid'];
			$ref_name = $command['ref_name'];
			$storage_ref_name = $this->storage_ref_name( $ref_name );
			if ( ! preg_match( '|^refs/|', $ref_name ) ) {
				return "error invalid ref name: $ref_name\n";
			}
			$expected_old_oid_error = $this->validate_expected_old_oid( $storage_ref_name, $old_oid );
			if ( $expected_old_oid_error ) {
				return "error $ref_name $expected_old_oid_error\n";
			}
			$policy_error = $this->validate_ref_update( $ref_name, $old_oid, $new_oid );
			if ( $policy_error ) {
				return "error $ref_name $policy_error\n";
			}
		}

		return null;
	}

	private function push_commands_include_pack( $commands ) {
		foreach ( $commands as $command ) {
			if ( ! Commit::is_null_hash( $command['new_oid'] ) ) {
				return true;
			}
		}

		return false;
	}

	private function validate_expected_old_oid( $storage_ref_name, $old_oid ) {
		$current_oid = Commit::NULL_HASH;
		if ( $this->repository->branch_exists( $storage_ref_name ) ) {
			$current_oid = $this->repository->get_branch_tip( $storage_ref_name );
		}
		if ( $current_oid !== $old_oid ) {
			return 'stale info';
		}

		return null;
	}

	private function validate_ref_update( $ref_name, $old_oid, $new_oid ) {
		if ( ! isset( $this->options['ref_update_validator'] ) || ! is_callable( $this->options['ref_update_validator'] ) ) {
			return null;
		}

		return call_user_func( $this->options['ref_update_validator'], $ref_name, $old_oid, $new_oid, $this->repository );
	}

	private function storage_ref_prefixes( $ref_prefixes ) {
		if ( empty( $this->options['ref_namespace_prefix'] ) ) {
			return $ref_prefixes;
		}
		$storage_prefixes = array();
		foreach ( $ref_prefixes as $prefix ) {
			if ( '' === $prefix || 0 === strpos( 'refs/heads/', $prefix ) ) {
				$storage_prefixes[] = rtrim( $this->options['ref_namespace_prefix'], '/' ) . '/';
				continue;
			}
			if ( 0 === strpos( $prefix, 'refs/heads/' ) ) {
				$storage_prefixes[] = rtrim( $this->options['ref_namespace_prefix'], '/' ) . '/' . substr( $prefix, strlen( 'refs/heads/' ) );
				continue;
			}
			$storage_prefixes[] = $prefix;
		}

		return array_values( array_unique( $storage_prefixes ) );
	}

	private function storage_ref_name( $ref_name ) {
		if ( empty( $this->options['ref_namespace_prefix'] ) || 0 !== strpos( $ref_name, 'refs/heads/' ) ) {
			return $ref_name;
		}

		return rtrim( $this->options['ref_namespace_prefix'], '/' ) . '/' . substr( $ref_name, strlen( 'refs/heads/' ) );
	}

	private function logical_ref_name( $ref_name ) {
		if ( empty( $this->options['ref_namespace_prefix'] ) ) {
			return $ref_name;
		}
		$prefix = rtrim( $this->options['ref_namespace_prefix'], '/' ) . '/';
		if ( 0 !== strpos( $ref_name, $prefix ) ) {
			return null;
		}

		return 'refs/heads/' . substr( $ref_name, strlen( $prefix ) );
	}

	/**
	 * Parse a push request according to Git protocol v2
	 *
	 * @param  GitProtocolDecoder $protocol_reader  The protocol decoder
	 *
	 * @return array|false Parsed request data or false on error
	 */
	private function parse_push_commands( GitProtocolDecoder $protocol_reader ) {
		$commands = array();
		while ( $protocol_reader->next_token() ) {
			$token_type = $protocol_reader->get_token_type();
			switch ( $token_type ) {
				case '#flush':
					return $commands;
				case '#packet-footer':
					$line = $protocol_reader->get_packet_body();
					if ( ! preg_match( '/^([0-9a-f]{40}) ([0-9a-f]{40}) (.+?)(?:\0(.*?))?$/', $line, $matches ) ) {
						throw new GitException( 'Invalid push request' );
					}

					$commands[] = array(
						'old_oid'      => $matches[1],
						'new_oid'      => $matches[2],
						'ref_name'     => $matches[3],
						'capabilities' => array_values( array_filter( explode( ' ', trim( $matches[4] ?? '' ) ) ) ),
					);
					break;
			}
		}

		return $commands;
	}

	private function consume_push_options( GitProtocolDecoder $protocol_reader ) {
		while ( $protocol_reader->next_token() ) {
			if ( '#flush' === $protocol_reader->get_token_type() ) {
				return;
			}
		}
	}

	private function parse_filter( $filter ) {
		if ( null === $filter ) {
			return array( 'type' => 'none' );
		} elseif ( 'blob:none' === $filter ) {
			return array(
				'type'   => 'blob',
				'filter' => 'none',
			);
		} elseif ( 0 === strncmp( $filter, 'blob:limit=', strlen( 'blob:limit=' ) ) ) {
			$limit = substr( $filter, strlen( 'blob:limit=' ) );

			return array(
				'type'   => 'blob',
				'filter' => 'limit',
				'size'   => intval( $limit ),
			);
		}

		return false;
	}

	public static function decode_next_packet_line( $pack_bytes, &$offset ) {
		$packet_length_bytes = substr( $pack_bytes, $offset, 4 );
		$offset             += 4;
		if (
			4 !== strlen( $packet_length_bytes ) ||
			! preg_match( '/^[0-9a-f]{4}$/', $packet_length_bytes )
		) {
			return false;
		}
		switch ( $packet_length_bytes ) {
			case '0000':
				return array( 'type' => '#flush' );
			case '0001':
				return array( 'type' => '#delimiter' );
			case '0002':
				return array( 'type' => '#response-end' );
			default:
				$length  = intval( $packet_length_bytes, 16 ) - 4;
				$payload = substr( $pack_bytes, $offset, $length );
				if ( 0 === substr_compare( $payload, "\n", - strlen( "\n" ) ) ) {
					$payload = substr( $payload, 0, - 1 );
				}
				$offset += $length;

				return array(
					'type'    => '#packet',
					'payload' => $payload,
				);
		}
	}
}
