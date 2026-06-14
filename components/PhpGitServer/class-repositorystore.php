<?php

namespace WordPress\PhpGitServer;

use WordPress\Filesystem\LocalFilesystem;
use WordPress\Git\GitException;
use WordPress\Git\GitPathDoesNotExistException;
use WordPress\Git\GitRepository;
use WordPress\Git\Model\Commit;
use WordPress\Git\Model\TreeEntry;

class RepositoryStore {
	private $root;

	public function __construct( $root ) {
		$this->root = rtrim( $root, '/\\' );
		$this->ensure_dir( $this->root );
		$this->ensure_dir( $this->root . '/repos' );
		$this->ensure_dir( $this->root . '/lfs' );
	}

	public function create_repo( $id, $options = array() ) {
		$repo_path = $this->repo_path( $id );
		if ( is_dir( $repo_path ) && file_exists( $repo_path . '/metadata.json' ) ) {
			throw new ApiError( 'repository already exists', 409 );
		}
		$this->ensure_dir( $repo_path );
		$base_repo      = $options['base_repo'] ?? $options['baseRepo'] ?? null;
		$default_branch = $options['default_branch'] ?? $options['defaultBranch'] ?? $this->default_branch_for_new_repo( $base_repo );
		$webhooks       = $options['webhooks'] ?? array();
		$repo           = new GitRepository(
			LocalFilesystem::create( $repo_path . '/git' ),
			array( 'default_branch' => $default_branch )
		);
		$repo->set_branch_tip( 'HEAD', 'ref: refs/heads/' . $default_branch );
		if ( is_array( $base_repo ) && $this->is_internal_fork( $base_repo ) ) {
			$this->fork_internal_repo( $id, $repo, $base_repo, $default_branch );
		}
		$this->write_metadata(
			$id,
			array(
				'id'             => $id,
				'default_branch' => $default_branch,
				'created_at'     => gmdate( 'c' ),
				'updated_at'     => gmdate( 'c' ),
				'base_repo'      => $base_repo,
				'webhooks'       => is_array( $webhooks ) ? array_values( $webhooks ) : array(),
				'webhook_deliveries' => array(),
				'webhook_retries' => array(),
				'import_archival' => null,
				'sync_run_count' => 0,
				'credentials'    => array(),
				'notes'          => array(),
				'deleted'        => false,
			)
		);

		return $this->repo_record( $id );
	}

	public function get_repo( $id ) {
		$this->read_metadata( $id );

		return new GitRepository( LocalFilesystem::create( $this->repo_path( $id ) . '/git' ) );
	}

	public function repo_record( $id ) {
		$metadata = $this->read_metadata( $id );
		$record   = array(
			'repo_id'        => $metadata['id'],
			'url'            => $metadata['id'],
			'default_branch' => $metadata['default_branch'],
			'created_at'     => $metadata['created_at'] ?? '',
		);
		$base_repo = $this->public_base_repo( $metadata['base_repo'] ?? null );
		if ( is_array( $base_repo ) && ! empty( $base_repo ) ) {
			$record['base_repo'] = $base_repo;
		}

		return $record;
	}

	public function update_repo( $id, $updates ) {
		$metadata = $this->read_metadata( $id );
		if ( isset( $updates['defaultBranch'] ) ) {
			$metadata['default_branch'] = $updates['defaultBranch'];
		}
		if ( isset( $updates['default_branch'] ) ) {
			$metadata['default_branch'] = $updates['default_branch'];
		}
		if ( array_key_exists( 'baseRepo', $updates ) ) {
			$metadata['base_repo'] = $updates['baseRepo'];
		}
		if ( array_key_exists( 'base_repo', $updates ) ) {
			$metadata['base_repo'] = $updates['base_repo'];
		}
		if ( array_key_exists( 'webhooks', $updates ) ) {
			$metadata['webhooks'] = is_array( $updates['webhooks'] ) ? array_values( $updates['webhooks'] ) : array();
		}
		$metadata['updated_at'] = gmdate( 'c' );
		$this->write_metadata( $id, $metadata );

		return array(
			'id'             => $metadata['id'],
			'url'            => $metadata['id'],
			'default_branch' => $metadata['default_branch'],
		);
	}

	public function unset_base_repo( $id ) {
		return $this->update_repo( $id, array( 'baseRepo' => null ) );
	}

	public function delete_repo( $id ) {
		$metadata = $this->read_metadata( $id, true );
		if ( $metadata['deleted'] ?? false ) {
			throw new ApiError( 'repository already deleted', 409 );
		}
		$metadata['deleted'] = true;
		$metadata['updated_at'] = gmdate( 'c' );
		$this->write_metadata( $id, $metadata );

		return array(
			'repo_id' => $id,
			'message' => 'Repository ' . $id . ' deletion initiated. Physical storage cleanup will complete asynchronously.',
		);
	}

	public function list_repos( $options = array() ) {
		$q      = strtolower( trim( (string) ( $options['q'] ?? '' ) ) );
		$this->assert_limit_bounds( $options, 1, 100 );
		$limit  = min( 100, max( 1, (int) ( $options['limit'] ?? 20 ) ) );
		$cursor = $this->repo_cursor_offset( $options['cursor'] ?? '' );
		$ids    = array();
		foreach ( scandir( $this->root . '/repos' ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$metadata_path = $this->root . '/repos/' . $entry . '/metadata.json';
			if ( ! file_exists( $metadata_path ) ) {
				continue;
			}
			$metadata = json_decode( file_get_contents( $metadata_path ), true );
			if ( $metadata['deleted'] ?? false ) {
				continue;
			}
			if ( $q && false === strpos( strtolower( $metadata['id'] ), $q ) ) {
				continue;
			}
			$ids[] = $metadata['id'];
		}
		sort( $ids );
		$page = array_slice( $ids, $cursor, $limit );
		$repos = array_map(
			function ( $id ) {
				return $this->repo_record( $id );
			},
			$page
		);
		$next = $cursor + count( $repos );

		$has_more = $next < count( $ids );
		$result = array(
			'repos'       => $repos,
			'has_more'    => $has_more,
		);
		if ( $has_more ) {
			$result['next_cursor'] = $this->repo_next_cursor( $next, $page );
		}

		return $result;
	}

	private function repo_cursor_offset( $cursor ) {
		$cursor = trim( (string) $cursor );
		if ( '' === $cursor ) {
			return 0;
		}
		if ( ctype_digit( $cursor ) ) {
			return (int) $cursor;
		}

		$padded = strtr( $cursor, '-_', '+/' );
		$padding = strlen( $padded ) % 4;
		if ( $padding ) {
			$padded .= str_repeat( '=', 4 - $padding );
		}
		$decoded = base64_decode( $padded, true );
		if ( false !== $decoded && preg_match( '/^([0-9]+)(?:\\|.*)?$/', $decoded, $matches ) ) {
			return (int) $matches[1];
		}

		throw new ApiError( 'invalid cursor', 400 );
	}

	private function repo_next_cursor( $offset, $page ) {
		$last = end( $page );
		$payload = (string) $offset;
		if ( is_string( $last ) && '' !== $last ) {
			$payload .= '|' . $last;
		}

		return rtrim( strtr( base64_encode( $payload ), '+/', '-_' ), '=' );
	}

	public function list_branches( $id, $options = array() ) {
		$metadata = $this->read_metadata( $id );
		$repo     = $this->get_repo( $id );
		$ephemeral = $this->bool_option( $options, 'ephemeral' ) || $this->bool_option( $options, 'target_is_ephemeral' ) || $this->bool_option( $options, 'targetIsEphemeral' );
		$prefix   = $ephemeral ? 'refs/ephemeral/heads/' : 'refs/heads/';
		$refs     = $repo->list_refs( array( $prefix ) );
		$branches = array();
		foreach ( $refs as $ref => $sha ) {
			if ( 0 !== strpos( $ref, $prefix ) ) {
				continue;
			}
			$name       = substr( $ref, strlen( $prefix ) );
			$branches[] = array(
				'name'       => $name,
				'head_sha'   => $sha,
				'cursor'     => 'b_' . substr( sha1( $name . "\n" . $sha ), 0, 12 ),
				'created_at' => $metadata['created_at'] ?? null,
			);
		}
		usort(
			$branches,
			static function ( $a, $b ) {
				return strcmp( $a['name'], $b['name'] );
			}
		);

		return $this->strict_paginate( 'branches', $branches, $options );
	}

	public function create_branch( $id, $name, $from = null, $options = array() ) {
		if ( ! $name ) {
			throw new ApiError( 'branch name is required', 422 );
		}
		$repo             = $this->get_repo( $id );
		$target_ephemeral = $this->bool_option( $options, 'target_is_ephemeral' ) || $this->bool_option( $options, 'targetIsEphemeral' ) || $this->bool_option( $options, 'ephemeral' );
		$base_ephemeral   = $this->bool_option( $options, 'base_is_ephemeral' ) || $this->bool_option( $options, 'baseIsEphemeral' ) || $this->bool_option( $options, 'ephemeral_base' ) || $this->bool_option( $options, 'ephemeralBase' );
		$base_ref         = $from ?? $options['base_ref'] ?? $options['baseRef'] ?? $options['base_branch'] ?? $options['baseBranch'] ?? $options['preferred_base'] ?? $options['preferredBase'] ?? null;
		$sha              = $base_ref ? $this->resolve_ref( $repo, $base_ref, array( 'ephemeral' => $base_ephemeral ) ) : $repo->get_branch_tip( 'HEAD' );
		$target_ref       = $this->branch_ref( $name, $target_ephemeral );
		if ( $repo->branch_exists( $target_ref ) ) {
			if ( ! $this->bool_option( $options, 'force' ) ) {
				throw new ApiError( 'branch already exists', 409 );
			}
			$repo->set_branch_tip( $target_ref, $sha );
		} else {
			$repo->create_branch( $target_ref, $sha );
		}

		return array(
			'commit_sha'          => $sha,
			'message'             => 'branch created',
			'target_branch'       => $name,
			'target_is_ephemeral' => $target_ephemeral,
		);
	}

	public function delete_branch( $id, $name, $options = array() ) {
		$metadata = $this->read_metadata( $id );
		$ephemeral = $this->bool_option( $options, 'ephemeral' ) || $this->bool_option( $options, 'target_is_ephemeral' ) || $this->bool_option( $options, 'targetIsEphemeral' );
		if ( ! $ephemeral && $name === $metadata['default_branch'] ) {
			throw new ApiError( 'default branch cannot be deleted', 422 );
		}
		$this->get_repo( $id )->delete_branch( $this->branch_ref( $name, $ephemeral ) );

		return array(
			'name'      => $name,
			'ephemeral' => $ephemeral,
			'message'   => 'branch deleted',
		);
	}

	public function create_commit_from_files( $id, $options ) {
		$repo          = $this->get_repo( $id );
		$target_branch = $options['targetBranch'] ?? $options['target_branch'] ?? $this->read_metadata( $id )['default_branch'];
		$target_ephemeral = $this->bool_option( $options, 'target_is_ephemeral' ) || $this->bool_option( $options, 'targetIsEphemeral' ) || $this->bool_option( $options, 'ephemeral' );
		$base_ephemeral   = $this->bool_option( $options, 'base_is_ephemeral' ) || $this->bool_option( $options, 'baseIsEphemeral' ) || $this->bool_option( $options, 'ephemeral_base' ) || $this->bool_option( $options, 'ephemeralBase' );
		$target_ref       = $this->branch_ref( $target_branch, $target_ephemeral );
		if ( ! $repo->branch_exists( $target_ref ) ) {
			$base_ref = $options['baseBranch'] ?? $options['base_branch'] ?? $this->read_metadata( $id )['default_branch'];
			$repo->set_branch_tip( $target_ref, $this->resolve_ref( $repo, $base_ref, array( 'ephemeral' => $base_ephemeral ) ) );
		}
		$parent = $repo->get_branch_tip( $target_ref );
		$previous_head = $repo->get_branch_tip( 'HEAD', array( 'follow_symrefs' => false ) );
		$repo->checkout( $target_ref );
		$updates = array();
		$deletes = array();
		foreach ( $options['files'] ?? array() as $file ) {
			$path = $file['path'] ?? null;
			if ( ! $path ) {
				continue;
			}
			if ( ( $file['operation'] ?? 'write' ) === 'delete' ) {
				$deletes[] = $path;
			} else {
				$updates[ $path ] = $file['content'] ?? '';
			}
		}
		foreach ( $options['deletes'] ?? array() as $path ) {
			$deletes[] = $path;
		}
		$author = $this->format_signature( $options['author'] ?? array() );
		$commit_sha = $repo->commit(
			array(
				'updates' => $updates,
				'deletes' => $deletes,
				'commit'  => array(
					'message'   => $options['commitMessage'] ?? $options['commit_message'] ?? 'Changes',
					'author'    => $author,
					'committer' => $this->format_signature( $options['committer'] ?? $options['author'] ?? array() ),
				),
			)
		);
		$repo->checkout( $previous_head );
		$this->dispatch_push_webhooks( $id, $target_ref, $parent, $commit_sha );
		$upstream_push = null;
		if ( ! $target_ephemeral ) {
			$upstream_push = $this->push_upstream( $id, $target_ref, array( 'throw_on_failure' => true ) );
		}

		return array(
			'commitSha'     => $commit_sha,
			'commit_sha'    => $commit_sha,
			'targetBranch'  => $target_branch,
			'target_branch' => $target_branch,
			'target_is_ephemeral' => $target_ephemeral,
			'upstreamPush'  => $upstream_push,
		);
	}

	public function create_commit_from_pack( $id, $body ) {
		$metadata = $body['metadata'] ?? $body;
		$lines    = $body['_ndjson'] ?? array();
		if ( ! empty( $lines ) ) {
			$metadata = $lines[0]['metadata'] ?? $lines[0];
		}

		$contents = array();
		$pack_bytes = 0;
		foreach ( $lines as $line ) {
			if ( ! isset( $line['blob_chunk'] ) ) {
				continue;
			}
			$chunk = $line['blob_chunk'];
			$id_key = $chunk['content_id'] ?? $chunk['contentId'] ?? null;
			if ( ! $id_key ) {
				continue;
			}
			$decoded = base64_decode( $chunk['data'] ?? '' );
			$pack_bytes += strlen( $decoded );
			$contents[ $id_key ] = ( $contents[ $id_key ] ?? '' ) . $decoded;
		}

		$files = array();
		foreach ( $metadata['files'] ?? $body['files'] ?? array() as $file ) {
			$operation = $file['operation'] ?? 'upsert';
			if ( 'delete' === $operation ) {
				$files[] = array(
					'path'      => $file['path'] ?? null,
					'operation' => 'delete',
				);
				continue;
			}
			$content_id = $file['content_id'] ?? $file['contentId'] ?? null;
			$files[] = array(
				'path'    => $file['path'] ?? null,
				'content' => null !== $content_id ? ( $contents[ $content_id ] ?? '' ) : ( $file['content'] ?? '' ),
			);
		}

		$target_branch    = $metadata['target_branch'] ?? $metadata['targetBranch'] ?? $this->read_metadata( $id )['default_branch'];
		$target_ephemeral = $this->bool_option( $metadata, 'target_is_ephemeral' ) || $this->bool_option( $metadata, 'targetIsEphemeral' ) || $this->bool_option( $metadata, 'ephemeral' );
		$repo             = $this->get_repo( $id );
		$old_sha          = $this->branch_tip_or_null( $repo, $this->branch_ref( $target_branch, $target_ephemeral ) );
		$result           = $this->create_commit_from_files(
			$id,
			array(
				'targetBranch'  => $target_branch,
				'commitMessage' => $metadata['commit_message'] ?? $metadata['commitMessage'] ?? 'Changes',
				'author'        => $metadata['author'] ?? array(),
				'committer'     => $metadata['committer'] ?? $metadata['author'] ?? array(),
				'files'         => $files,
				'target_is_ephemeral' => $target_ephemeral,
				'base_is_ephemeral'   => $metadata['base_is_ephemeral'] ?? $metadata['baseIsEphemeral'] ?? $metadata['ephemeral_base'] ?? $metadata['ephemeralBase'] ?? false,
				'baseBranch'          => $metadata['base_branch'] ?? $metadata['baseBranch'] ?? null,
			)
		);

		return $this->structured_commit_write_response( $repo, $target_branch, $old_sha, $result['commit_sha'], $pack_bytes, count( $contents ) );
	}

	public function create_commit_from_diff( $id, $body ) {
		$metadata = $body['metadata'] ?? $body;
		$diff     = $body['diff'] ?? $body['patch'] ?? '';
		foreach ( $body['_ndjson'] ?? array() as $index => $line ) {
			if ( 0 === $index && isset( $line['metadata'] ) ) {
				$metadata = $line['metadata'];
				continue;
			}
			if ( isset( $line['diff_chunk'] ) ) {
				$diff .= base64_decode( $line['diff_chunk']['data'] ?? '' );
			}
		}
		if ( '' === $diff ) {
			throw new ApiError( 'diff payload is required', 422 );
		}

		$target_branch = $metadata['target_branch'] ?? $metadata['targetBranch'] ?? $this->read_metadata( $id )['default_branch'];
		$base_ref      = $metadata['base_branch'] ?? $metadata['baseBranch'] ?? $target_branch;
		$changes       = $this->apply_unified_diff_to_tree( $id, $base_ref, $diff, array( 'ephemeral' => $this->bool_option( $metadata, 'base_is_ephemeral' ) || $this->bool_option( $metadata, 'baseIsEphemeral' ) || $this->bool_option( $metadata, 'ephemeral_base' ) || $this->bool_option( $metadata, 'ephemeralBase' ) ) );
		$target_ephemeral = $this->bool_option( $metadata, 'target_is_ephemeral' ) || $this->bool_option( $metadata, 'targetIsEphemeral' ) || $this->bool_option( $metadata, 'ephemeral' );
		$repo             = $this->get_repo( $id );
		$old_sha          = $this->branch_tip_or_null( $repo, $this->branch_ref( $target_branch, $target_ephemeral ) );

		$result = $this->create_commit_from_files(
			$id,
			array(
				'targetBranch'  => $target_branch,
				'commitMessage' => $metadata['commit_message'] ?? $metadata['commitMessage'] ?? 'Apply patch',
				'author'        => $metadata['author'] ?? array(),
				'committer'     => $metadata['committer'] ?? $metadata['author'] ?? array(),
				'files'         => $changes['files'],
				'deletes'       => $changes['deletes'],
				'target_is_ephemeral' => $target_ephemeral,
				'base_is_ephemeral'   => $metadata['base_is_ephemeral'] ?? $metadata['baseIsEphemeral'] ?? $metadata['ephemeral_base'] ?? $metadata['ephemeralBase'] ?? false,
			)
		);

		return $this->structured_commit_write_response( $repo, $target_branch, $old_sha, $result['commit_sha'], strlen( $diff ), count( $changes['files'] ) );
	}

	public function list_commits( $id, $options = array() ) {
		$repo   = $this->get_repo( $id );
		$branch = $options['branch'] ?? $options['ref'] ?? $this->read_metadata( $id )['default_branch'];
		$head   = $this->resolve_ref( $repo, $branch, $options );
		$shas   = Commit::is_null_hash( $head ) ? array() : array_merge( array( $head ), $repo->get_ancestors_hashes( array( 'commit_hash' => $head, 'on_missing' => 'return-early' ) ) );
		$path   = $this->commit_history_path_filter( $options );
		$commits = array();
		foreach ( array_unique( $shas ) as $sha ) {
			if ( Commit::is_null_hash( $sha ) || ! $repo->has_object( $sha ) ) {
				continue;
			}
			if ( null !== $path && ! $this->commit_touches_path( $repo, $sha, $path ) ) {
				continue;
			}
			$commits[] = $this->commit_record( $repo, $sha, false );
		}

		return $this->strict_paginate( 'commits', $commits, $options );
	}

	public function get_commit( $id, $ref, $options = array() ) {
		$repo = $this->get_repo( $id );

		return $this->commit_record( $repo, $this->resolve_ref( $repo, $ref, $options ) );
	}

	public function list_files( $id, $options = array() ) {
		$this->assert_limit_bounds( $options, 0, 5000 );
		$repo = $this->get_repo( $id );
		$ref  = $options['ref'] ?? $this->read_metadata( $id )['default_branch'];
		$path = trim( $options['path'] ?? '', '/' );
		$commit_sha = $this->resolve_ref( $repo, $ref, $options );
		if ( Commit::is_null_hash( $commit_sha ) ) {
			return array( 'entries' => array(), 'paths' => array(), 'ref' => $ref, 'has_more' => false );
		}
		if ( $this->bool_option( $options, 'recursive' ) ) {
			return $this->files_response( $this->list_files_recursive( $id, array_merge( $options, array( 'recursive' => false ) ) ), $ref, $options );
		}
		$oid    = '' === $path ? $repo->read_object( $commit_sha )->as_commit()->tree : $repo->find_hash_by_path( $path, $commit_sha );
		$object = $repo->read_object( $oid );
		if ( 'tree' !== $object->get_object_type_name() ) {
			return $this->files_response(
				array(
					array(
						'path' => $path,
						'mode' => '100644',
						'sha'  => $oid,
						'type' => 'blob',
					),
				),
				$ref,
				$options
			);
		}
		$tree  = $object->as_tree();
		$files = array();
		foreach ( $tree->entries as $name => $entry ) {
			$full_path = '' === $path ? $name : $path . '/' . $name;
			$files[] = array(
				'path' => $full_path,
				'mode' => $entry->mode,
				'sha'  => $entry->hash,
				'type' => $this->entry_type( $entry ),
			);
		}

		return $this->files_response( $files, $ref, $options );
	}

	public function get_file( $id, $path, $options = array() ) {
		$repo       = $this->get_repo( $id );
		$commit_sha = $this->resolve_ref( $repo, $options['ref'] ?? $this->read_metadata( $id )['default_branch'], $options );
		try {
			$oid = $repo->find_hash_by_path( $path, $commit_sha );
		} catch ( GitPathDoesNotExistException $e ) {
			unset( $e );
			throw new ApiError( 'file not found', 404 );
		}
		$object     = $repo->read_object( $oid );
		$content    = $object->consume_all();
		$last_commits = $this->last_touch_commits_for_files(
			$repo,
			$commit_sha,
			array(
				array(
					'path' => $path,
					'sha'  => $oid,
					'type' => 'blob',
				),
			)
		);
		$last_commit_sha = $last_commits[ $path ] ?? $commit_sha;
		$last_commit     = $repo->read_object( $last_commit_sha )->as_commit();

		return array(
			'path'            => $path,
			'sha'             => $oid,
			'blob_sha'        => $oid,
			'last_commit_sha' => $last_commit_sha,
			'commit_sha'      => $commit_sha,
			'content'         => $content,
			'encoding'        => 'utf-8',
			'size'            => strlen( $content ),
			'etag'            => '"' . $oid . '"',
			'lastModified'    => $this->http_date_for_git_time( $last_commit->committer_date ),
			'contentType'     => $this->content_type_for_path( $path ),
		);
	}

	public function is_tree_path( $id, $path, $options = array() ) {
		$repo       = $this->get_repo( $id );
		$commit_sha = $this->resolve_ref( $repo, $options['ref'] ?? $this->read_metadata( $id )['default_branch'], $options );
		$path       = trim( $path, '/' );
		$oid        = '' === $path ? $repo->read_object( $commit_sha )->as_commit()->tree : $repo->find_hash_by_path( $path, $commit_sha );

		return 'tree' === $repo->read_object( $oid )->get_object_type_name();
	}

	public function head_file( $id, $path, $options = array() ) {
		$file = $this->get_file( $id, $path, $options );
		unset( $file['content'] );

		return $file;
	}

	public function list_files_metadata( $id, $options = array() ) {
		$this->assert_limit_bounds( $options, 0, 1000 );
		$repo       = $this->get_repo( $id );
		$files      = $this->list_files_recursive( $id, $options );
		$ref        = $options['ref'] ?? $this->read_metadata( $id )['default_branch'];
		$commit_sha = $this->resolve_ref( $repo, $ref, $options );
		$last_commits = $this->last_touch_commits_for_files( $repo, $commit_sha, $files );
		foreach ( $files as &$file ) {
			$last_commit_sha         = $last_commits[ $file['path'] ] ?? $commit_sha;
			$file['last_commit_sha'] = $last_commit_sha;
			if ( 'blob' === ( $file['type'] ?? null ) ) {
				$file['size'] = $this->get_file( $id, $file['path'], $options )['size'];
			} else {
				$file['size'] = 0;
			}
		}
		unset( $file );

		$response            = $this->strict_paginate(
			'files',
			$files,
			array_merge( array( 'limit' => 200 ), $options ),
			array(
				'default' => 200,
				'max'     => 1000,
				'min'     => 0,
				'enforce' => true,
			)
		);
		$response['files']   = array_map(
			static function ( $file ) {
				return array(
					'path'            => $file['path'],
					'mode'            => $file['mode'],
					'type'            => $file['type'],
					'size'            => $file['size'],
					'last_commit_sha' => $file['last_commit_sha'],
				);
			},
			$response['files']
		);
		$response['ref']     = $ref;
		$response['commits'] = array();
		foreach ( $response['files'] as $file ) {
			$last_commit_sha = $file['last_commit_sha'];
			if ( ! isset( $response['commits'][ $last_commit_sha ] ) ) {
				$response['commits'][ $last_commit_sha ] = $this->commit_metadata_summary( $repo, $last_commit_sha );
			}
		}
		if ( array() === $response['commits'] ) {
			$response['commits'] = (object) array();
		}

		return $response;
	}

	public function archive( $id, $options = array() ) {
		$tmp = tempnam( sys_get_temp_dir(), 'php-git-server-archive-' );
		if ( false === $tmp ) {
			throw new ApiError( 'archive temp file could not be created', 500 );
		}
		unlink( $tmp );
		$tar = $tmp . '.tar';
		$gz  = $tmp . '.tar.gz';
		$phar = new \PharData( $tar );
		$prefix = $options['archive']['prefix'] ?? $options['prefix'] ?? '';
		$max_blob_size = array_key_exists( 'max_blob_size', $options ) ? max( 0, (int) $options['max_blob_size'] ) : null;
		foreach ( $this->list_files_recursive( $id, array_merge( $options, array( 'ref' => $options['ref'] ?? $this->read_metadata( $id )['default_branch'] ) ) ) as $entry ) {
			if ( 'blob' !== $entry['type'] ) {
				continue;
			}
			$path = $entry['path'];
			if ( ! $this->path_allowed_by_globs( $path, $options['include_globs'] ?? array(), $options['exclude_globs'] ?? array() ) ) {
				continue;
			}
			$file = $this->get_file( $id, $path, $options );
			if ( null !== $max_blob_size && strlen( $file['content'] ) > $max_blob_size ) {
				continue;
			}
			$phar->addFromString( $prefix . $path, $file['content'] );
		}
		$phar->compress( \Phar::GZ );
		unset( $phar );
		$bytes = file_get_contents( $gz );
		@unlink( $tar );
		@unlink( $gz );

		return false === $bytes ? '' : $bytes;
	}

	public function blame( $id, $path, $options = array() ) {
		if ( false !== strpos( $path, "\0" ) ) {
			throw new ApiError( 'path may not contain NUL bytes', 400 );
		}
		$repo       = $this->get_repo( $id );
		$ref        = $options['ref'] ?? $this->read_metadata( $id )['default_branch'];
		$commit_sha = $this->resolve_ref( $repo, $ref, $options );
		$history    = $this->first_parent_history( $repo, $commit_sha );
		$lines      = array();
		$blame      = array();

		foreach ( $history as $sha ) {
			$current_lines = $this->file_lines_at_commit( $repo, $path, $sha );
			if ( null === $current_lines ) {
				$lines = array();
				$blame = array();
				continue;
			}
			if ( empty( $lines ) ) {
				$blame = array();
				foreach ( $current_lines as $index => $line ) {
					unset( $line );
					$blame[] = $this->blame_entry_for_commit( $repo, $sha, $index + 1, $path );
				}
			} else {
				$blame = $this->map_blame_to_new_lines( $repo, $path, $lines, $blame, $current_lines, $sha );
			}
			$lines = $current_lines;
		}

		$wanted = $this->resolve_blame_ranges( $lines, $options );
		$output = array();
		foreach ( $blame as $index => $entry ) {
			if ( ! isset( $wanted[ $index + 1 ] ) ) {
				continue;
			}
			$entry['line_number'] = $index + 1;
			$output[] = $entry;
		}

		return array(
			'ref'        => $ref,
			'path'       => $path,
			'commit_sha' => $commit_sha,
			'lines'      => $output,
		);
	}

	public function get_commit_diff( $id, $head, $base = null, $options = array() ) {
		if ( ! $head ) {
			throw new ApiError( 'head ref is required', 422 );
		}
		$repo     = $this->get_repo( $id );
		$paths    = $this->diff_paths_from_options( $options );
		$head_sha = $this->resolve_ref( $repo, $head, array( 'ephemeral' => $this->bool_option( $options, 'head_is_ephemeral' ) || $this->bool_option( $options, 'headIsEphemeral' ) || $this->bool_option( $options, 'ephemeral' ) ) );
		if ( null === $base ) {
			$commit = $repo->read_object( $head_sha )->as_commit();
			$base_sha = $commit->parents[0] ?? Commit::NULL_HASH;
		} else {
			$base_sha = $this->resolve_ref( $repo, $base, array( 'ephemeral' => $this->bool_option( $options, 'base_is_ephemeral' ) || $this->bool_option( $options, 'baseIsEphemeral' ) || $this->bool_option( $options, 'ephemeral_base' ) || $this->bool_option( $options, 'ephemeralBase' ) ) );
		}
		if ( Commit::is_null_hash( $base_sha ) ) {
			$files = $this->list_files_recursive( $id, array_merge( $options, array( 'ref' => $head_sha, 'path' => '' ) ) );
			if ( $this->has_path_filters( $paths ) ) {
				$files = array_values(
					array_filter(
						$files,
						function ( $entry ) use ( $paths ) {
							return $this->path_matches_filters( $entry['path'] ?? '', $paths );
						}
					)
				);
			}

			$response = array(
				'base'  => $base_sha,
				'head'  => $head_sha,
				'files' => $files,
			);
			return $this->diff_response_from_entries( $repo, $head, $head_sha, $base, $base_sha, $files, $response, $options );
		}
		$diff = $repo->diff_commits( $head_sha, $base_sha, '/' );
		if ( $this->has_path_filters( $paths ) ) {
			$diff = $this->filter_diff_tree_by_paths( $diff, $paths );
		}

		$response = array(
			'base'  => $base_sha,
			'head'  => $head_sha,
			'diff'  => $this->serialize_diff_tree( $diff ),
			'files' => $this->flatten_diff_tree( $diff ),
		);
		return $this->diff_response_from_entries( $repo, $head, $head_sha, $base, $base_sha, $response['files'], $response, $options );
	}

	private function first_parent_history( GitRepository $repo, $commit_sha ) {
		$history = array();
		while ( ! Commit::is_null_hash( $commit_sha ) && $repo->has_object( $commit_sha ) ) {
			$history[] = $commit_sha;
			$commit    = $repo->read_object( $commit_sha )->as_commit();
			$commit_sha = $commit->parents[0] ?? Commit::NULL_HASH;
		}

		return array_reverse( $history );
	}

	private function diff_response_from_entries( GitRepository $repo, $head_ref, $head_sha, $base_ref, $base_sha, $entries, $response, $options ) {
		$files = array();
		$stats = array(
			'files'     => 0,
			'additions' => 0,
			'deletions' => 0,
			'changes'   => 0,
		);
		foreach ( $entries as $entry ) {
			$path = $entry['path'] ?? null;
			if ( ! $path || 'tree' === ( $entry['type'] ?? null ) ) {
				continue;
			}
			$file = $this->diff_file_response( $repo, $path, $head_sha, $base_sha, $entry );
			$files[] = $file;
			++$stats['files'];
			$stats['additions'] += $file['additions'];
			$stats['deletions'] += $file['deletions'];
		}
		$stats['changes'] = $stats['additions'] + $stats['deletions'];

		unset( $response['head'], $response['diff'], $response['base_sha'], $response['baseSha'], $response['filteredFiles'] );

		$shape = $options['response_shape'] ?? 'commit_diff';
		if ( 'branch_diff' === $shape ) {
			return array(
				'branch'         => $options['branch'] ?? $options['head'] ?? $head_ref,
				'base'           => $base_ref ?? $base_sha,
				'stats'          => $stats,
				'files'          => $files,
				'filtered_files' => array(),
			);
		}

		return array(
			'sha'            => $head_sha,
			'stats'          => $stats,
			'files'          => $files,
			'filtered_files' => array(),
		);
	}

	private function diff_file_response( GitRepository $repo, $path, $head_sha, $base_sha, $entry ) {
		$current = $this->blob_contents_at_commit( $repo, $path, $head_sha );
		$previous = Commit::is_null_hash( $base_sha ) ? null : $this->blob_contents_at_commit( $repo, $path, $base_sha );
		if ( null === $previous ) {
			$state = 'A';
		} elseif ( null === $current ) {
			$state = 'D';
		} else {
			$state = 'M';
		}
		$additions = null === $current ? 0 : $this->diff_line_count( $current );
		$deletions = null === $previous ? 0 : $this->diff_line_count( $previous );
		if ( 'M' === $state && isset( $entry['status'] ) && 'modified' !== $entry['status'] ) {
			$state = strtoupper( substr( $entry['status'], 0, 1 ) );
		}
		$content = $current ?? $previous ?? '';

		return array(
			'path'      => $path,
			'state'     => $state,
			'raw'       => $this->raw_unified_diff_for_file( $path, $previous, $current, $state ),
			'bytes'     => strlen( $content ),
			'is_eof'    => '' === $content || "\n" === substr( $content, -1 ),
			'additions' => $additions,
			'deletions' => $deletions,
		);
	}

	private function blob_contents_at_commit( GitRepository $repo, $path, $sha ) {
		try {
			if ( Commit::is_null_hash( $sha ) || ! $repo->has_object( $sha ) ) {
				return null;
			}
			$oid = $repo->find_hash_by_path( $path, $sha );
			$object = $repo->read_object( $oid );
			if ( 'blob' !== $object->get_object_type_name() ) {
				return null;
			}

			return $object->consume_all();
		} catch ( GitException $e ) {
			unset( $e );

			return null;
		}
	}

	private function diff_line_count( $content ) {
		if ( '' === $content ) {
			return 0;
		}
		$lines = preg_split( "/\r\n|\n|\r/", $content );
		if ( '' === end( $lines ) ) {
			array_pop( $lines );
		}

		return count( $lines );
	}

	private function raw_unified_diff_for_file( $path, $previous, $current, $state ) {
		$old_lines = $this->diff_lines( $previous ?? '' );
		$new_lines = $this->diff_lines( $current ?? '' );
		$old_path = 'A' === $state ? '/dev/null' : 'a/' . $path;
		$new_path = 'D' === $state ? '/dev/null' : 'b/' . $path;
		$raw = "diff --git a/" . $path . " b/" . $path . "\n";
		if ( 'A' === $state ) {
			$raw .= "new file mode 100644\n";
		} elseif ( 'D' === $state ) {
			$raw .= "deleted file mode 100644\n";
		}
		$raw .= "--- " . $old_path . "\n";
		$raw .= "+++ " . $new_path . "\n";
		$raw .= '@@ -1,' . count( $old_lines ) . ' +1,' . count( $new_lines ) . " @@\n";
		foreach ( $old_lines as $line ) {
			$raw .= '-' . $line . "\n";
		}
		foreach ( $new_lines as $line ) {
			$raw .= '+' . $line . "\n";
		}

		return $raw;
	}

	private function diff_lines( $content ) {
		if ( '' === $content ) {
			return array();
		}
		$lines = preg_split( "/\r\n|\n|\r/", $content );
		if ( '' === end( $lines ) ) {
			array_pop( $lines );
		}

		return $lines;
	}

	private function file_lines_at_commit( GitRepository $repo, $path, $commit_sha ) {
		try {
			$oid    = $repo->find_hash_by_path( $path, $commit_sha );
			$object = $repo->read_object( $oid );
			if ( 'tree' === $object->get_object_type_name() ) {
				return null;
			}
			$lines = preg_split( "/\r\n|\n|\r/", $object->consume_all() );
			if ( array( '' ) === $lines ) {
				return array();
			}

			return $lines;
		} catch ( GitException $e ) {
			return null;
		}
	}

	private function map_blame_to_new_lines( GitRepository $repo, $path, $old_lines, $old_blame, $new_lines, $commit_sha ) {
		$lcs = $this->line_lcs_matrix( $old_lines, $new_lines );
		$old_index = 0;
		$new_index = 0;
		$next_blame = array();
		while ( $old_index < count( $old_lines ) || $new_index < count( $new_lines ) ) {
			if (
				$old_index < count( $old_lines ) &&
				$new_index < count( $new_lines ) &&
				$old_lines[ $old_index ] === $new_lines[ $new_index ]
			) {
				$next_blame[] = $old_blame[ $old_index ];
				++$old_index;
				++$new_index;
				continue;
			}
			if (
				$new_index < count( $new_lines ) &&
				(
					$old_index >= count( $old_lines ) ||
					$lcs[ $old_index ][ $new_index + 1 ] >= $lcs[ $old_index + 1 ][ $new_index ]
				)
			) {
				$next_blame[] = $this->blame_entry_for_commit( $repo, $commit_sha, $new_index + 1, $path );
				++$new_index;
				continue;
			}
			++$old_index;
		}

		return $next_blame;
	}

	private function line_lcs_matrix( $old_lines, $new_lines ) {
		$old_count = count( $old_lines );
		$new_count = count( $new_lines );
		$matrix    = array_fill( 0, $old_count + 1, array_fill( 0, $new_count + 1, 0 ) );
		for ( $i = $old_count - 1; $i >= 0; --$i ) {
			for ( $j = $new_count - 1; $j >= 0; --$j ) {
				if ( $old_lines[ $i ] === $new_lines[ $j ] ) {
					$matrix[ $i ][ $j ] = $matrix[ $i + 1 ][ $j + 1 ] + 1;
				} else {
					$matrix[ $i ][ $j ] = max( $matrix[ $i + 1 ][ $j ], $matrix[ $i ][ $j + 1 ] );
				}
			}
		}

		return $matrix;
	}

	private function blame_entry_for_commit( GitRepository $repo, $commit_sha, $line_number, $path ) {
		$commit    = $repo->read_object( $commit_sha )->as_commit();
		$author    = $this->parse_signature_identity( $commit->author );
		$committer = $this->parse_signature_identity( $commit->committer );
		$author_time = $this->format_git_time( $commit->author_date );
		$committer_time = $this->format_git_time( $commit->committer_date );
		$summary = strtok( $commit->message, "\r\n" );
		if ( false === $summary ) {
			$summary = '';
		}
		$previous = $commit->parents[0] ?? null;

		$entry = array(
			'commit_sha'           => $commit_sha,
			'original_line_number' => $line_number,
			'original_path'        => $path,
			'author_name'          => $author['name'],
			'author_email'         => $author['email'],
			'author_time'          => $author_time,
			'committer_name'       => $committer['name'],
			'committer_email'      => $committer['email'],
			'committer_time'       => $committer_time,
			'summary'              => $summary,
		);
		if ( null !== $previous ) {
			$entry['previous_commit_sha'] = $previous;
		}

		return $entry;
	}

	private function resolve_blame_ranges( $lines, $options ) {
		$count = count( $lines );
		$ranges = $options['range'] ?? $options['ranges'] ?? array();
		if ( is_string( $ranges ) ) {
			$ranges = array( $ranges );
		}
		if ( empty( $ranges ) ) {
			return $this->line_number_set( 1, $count );
		}
		if ( count( $ranges ) > 16 ) {
			throw new ApiError( 'at most 16 blame ranges are supported', 400 );
		}
		$wanted = array();
		foreach ( $ranges as $range ) {
			$range = (string) $range;
			if ( strlen( $range ) > 256 ) {
				throw new ApiError( 'blame range is too long', 400 );
			}
			list( $start, $end ) = $this->resolve_blame_range( $lines, $range );
			foreach ( $this->line_number_set( $start, $end ) as $line => $enabled ) {
				$wanted[ $line ] = $enabled;
			}
		}

		return $wanted;
	}

	private function resolve_blame_range( $lines, $range ) {
		$count = count( $lines );
		if ( preg_match( '/^(\d+)$/', $range, $matches ) ) {
			return $this->validate_blame_range( (int) $matches[1], (int) $matches[1], $count );
		}
		if ( preg_match( '/^(\d*),(\d*)$/', $range, $matches ) ) {
			$start = '' === $matches[1] ? 1 : (int) $matches[1];
			$end   = '' === $matches[2] ? $count : (int) $matches[2];
			return $this->validate_blame_range( $start, $end, $count );
		}
		if ( preg_match( '/^(\d+),([+-]\d+)$/', $range, $matches ) ) {
			$start = (int) $matches[1];
			$delta = (int) $matches[2];
			$end   = 0 <= $delta ? $start + $delta - 1 : $start + $delta + 1;
			return $this->validate_blame_range( min( $start, $end ), max( $start, $end ), $count );
		}
		if ( preg_match( '#^/(.*?)/(?:,/(.*)/|,([+-]\d+))?$#', $range, $matches ) ) {
			$start = $this->find_blame_regex_line( $lines, $matches[1], 1 );
			if ( isset( $matches[2] ) && '' !== $matches[2] ) {
				$end = $this->find_blame_regex_line( $lines, $matches[2], $start );
			} elseif ( isset( $matches[3] ) && '' !== $matches[3] ) {
				$end = $start + (int) $matches[3] - ( 0 < (int) $matches[3] ? 1 : -1 );
			} else {
				$end = $start;
			}
			return $this->validate_blame_range( min( $start, $end ), max( $start, $end ), $count );
		}

		throw new ApiError( 'unsupported blame range: ' . $range, 400 );
	}

	private function validate_blame_range( $start, $end, $count ) {
		if ( $start < 1 || $end < 1 || $start > $count || $end > $count || $start > $end ) {
			throw new ApiError( 'blame range is outside the file', 400 );
		}

		return array( $start, $end );
	}

	private function find_blame_regex_line( $lines, $pattern, $start_line ) {
		if ( strlen( $pattern ) > 200 ) {
			throw new ApiError( 'blame range regex is too long', 400 );
		}
		$regex = '/' . str_replace( '/', '\\/', $pattern ) . '/';
		for ( $index = $start_line - 1; $index < count( $lines ); ++$index ) {
			if ( @preg_match( $regex, $lines[ $index ] ) ) {
				return $index + 1;
			}
		}

		throw new ApiError( 'blame range regex did not match', 400 );
	}

	private function line_number_set( $start, $end ) {
		$set = array();
		for ( $line = $start; $line <= $end; ++$line ) {
			$set[ $line ] = true;
		}

		return $set;
	}

	public function restore_commit( $id, $sha, $branch = null, $options = array() ) {
		if ( ! $sha ) {
			throw new ApiError( 'commit sha is required', 422 );
		}
		$repo   = $this->get_repo( $id );
		$branch = $branch ?: $this->read_metadata( $id )['default_branch'];
		$target_ephemeral = $this->bool_option( $options, 'target_is_ephemeral' ) || $this->bool_option( $options, 'targetIsEphemeral' ) || $this->bool_option( $options, 'ephemeral' );
		$target_ref = $this->branch_ref( $branch, $target_ephemeral );
		$target_sha = $this->resolve_ref( $repo, $sha, array( 'ephemeral' => $this->bool_option( $options, 'source_is_ephemeral' ) || $this->bool_option( $options, 'sourceIsEphemeral' ) ) );
		$target = $repo->read_object( $target_sha )->as_commit();
		$current = $this->branch_tip_or_null( $repo, $target_ref );
		$commit = new Commit(
			array(
				'tree'      => $target->tree,
				'parents'   => Commit::is_null_hash( $current ) ? array() : array( $current ),
				'message'   => $options['commitMessage'] ?? $options['commit_message'] ?? 'Restore commit ' . $target_sha,
				'author'    => $this->format_signature( $options['author'] ?? array() ),
				'committer' => $this->format_signature( $options['committer'] ?? $options['author'] ?? array() ),
			)
		);
		$new_sha = $repo->add_object( 'commit', $commit->get_commit_string() );
		$repo->set_branch_tip( $target_ref, $new_sha );

		return $this->structured_commit_write_response( $repo, $branch, $current, $new_sha, 0, null );
	}

	public function reset_commits( $id, $sha, $branch = null, $options = array() ) {
		if ( ! $sha ) {
			throw new ApiError( 'commit sha is required', 422 );
		}
		$repo   = $this->get_repo( $id );
		$branch = $branch ?: $this->read_metadata( $id )['default_branch'];
		$target_ephemeral = $this->bool_option( $options, 'target_is_ephemeral' ) || $this->bool_option( $options, 'targetIsEphemeral' ) || $this->bool_option( $options, 'ephemeral' );
		$sha    = $this->resolve_ref( $repo, $sha, array( 'ephemeral' => $this->bool_option( $options, 'source_is_ephemeral' ) || $this->bool_option( $options, 'sourceIsEphemeral' ) ) );
		$target_ref = $this->branch_ref( $branch, $target_ephemeral );
		$old_sha    = $this->branch_tip_or_null( $repo, $target_ref );
		$repo->set_branch_tip( $target_ref, $sha );

		return $this->structured_commit_write_response( $repo, $branch, $old_sha, $sha, 0, null );
	}

	public function verify_introduced_commit_signatures( $id, $old_oid, $new_oid, $signing_keys ) {
		if ( Commit::is_null_hash( $new_oid ) ) {
			return array(
				'ok'      => true,
				'checked' => 0,
			);
		}
		if ( ! is_array( $signing_keys ) || empty( $signing_keys ) ) {
			return array(
				'ok'     => false,
				'reason' => 'no registered signing keys',
			);
		}
		$repo = $this->get_repo( $id );
		$commits = $this->introduced_commits( $repo, $old_oid, $new_oid );
		if ( empty( $commits ) ) {
			return array(
				'ok'      => true,
				'checked' => 0,
			);
		}
		$workspace = $this->temporary_directory( 'pgs-signatures-' );
		try {
			$context = $this->signature_verification_context( $workspace, $signing_keys );
			foreach ( $commits as $commit ) {
				$result = $this->run_process(
					array_merge(
						array( 'git' ),
						$context['git_args'],
						array( '--git-dir', $this->repo_path( $id ) . '/git', 'verify-commit', '--raw', $commit )
					),
					$workspace,
					$context['env']
				);
				if ( 0 !== $result['exit_code'] ) {
					return array(
						'ok'     => false,
						'reason' => 'verify-sig denied at ' . $commit,
						'stderr' => $result['stderr'],
					);
				}
			}

			return array(
				'ok'      => true,
				'checked' => count( $commits ),
			);
		} finally {
			$this->remove_directory( $workspace );
		}
	}

	private function branch_tip_or_null( GitRepository $repo, $ref ) {
		try {
			return $repo->get_branch_tip( $ref );
		} catch ( GitException $e ) {
			unset( $e );

			return Commit::NULL_HASH;
		}
	}

	private function introduced_commits( GitRepository $repo, $old_oid, $new_oid ) {
		$protected = array();
		if ( ! Commit::is_null_hash( $old_oid ) && $repo->has_object( $old_oid ) ) {
			$protected[ $old_oid ] = true;
			foreach ( $repo->get_ancestors_hashes( array( 'commit_hash' => $old_oid, 'on_missing' => 'return-early' ) ) as $ancestor ) {
				$protected[ $ancestor ] = true;
			}
		}

		$introduced = array();
		$visited    = array();
		$queue      = array( $new_oid );
		while ( ! empty( $queue ) ) {
			$sha = array_pop( $queue );
			if ( isset( $visited[ $sha ] ) || isset( $protected[ $sha ] ) || Commit::is_null_hash( $sha ) ) {
				continue;
			}
			$visited[ $sha ] = true;
			if ( ! $repo->has_object( $sha ) ) {
				continue;
			}
			$commit = $repo->read_object( $sha )->as_commit();
			$introduced[] = $sha;
			foreach ( $commit->parents as $parent ) {
				$queue[] = $parent;
			}
		}

		return $introduced;
	}

	private function signature_verification_context( $workspace, $signing_keys ) {
		$git_args = array();
		$env      = array();
		$openpgp_keys = array();
		$ssh_keys = array();
		foreach ( $signing_keys as $key ) {
			$type = is_array( $key ) ? ( $key['type'] ?? $key['key_type'] ?? '' ) : '';
			$value = is_array( $key ) ? trim( (string) ( $key['public_key'] ?? $key['key'] ?? '' ) ) : trim( (string) $key );
			if ( '' === $value ) {
				continue;
			}
			if ( 'ssh' === $type || preg_match( '/^(ssh-ed25519|ssh-rsa|ecdsa-sha2-|sk-ssh-|sk-ecdsa-)/', $value ) ) {
				$ssh_keys[] = $value;
			} else {
				$openpgp_keys[] = $value;
			}
		}
		if ( ! empty( $openpgp_keys ) ) {
			$gnupg_home = $workspace . '/gnupg';
			$this->ensure_dir( $gnupg_home );
			chmod( $gnupg_home, 0700 );
			$keyring_path = $workspace . '/openpgp-public-keys.asc';
			file_put_contents( $keyring_path, implode( "\n", $openpgp_keys ) . "\n" );
			$import = $this->run_process( array( 'gpg', '--batch', '--homedir', $gnupg_home, '--import', $keyring_path ), $workspace, array() );
			if ( 0 !== $import['exit_code'] ) {
				throw new ApiError( 'could not import signing keys', 500 );
			}
			$git_args[] = '-c';
			$git_args[] = 'gpg.program=gpg';
			$env['GNUPGHOME'] = $gnupg_home;
		}
		if ( ! empty( $ssh_keys ) ) {
			$allowed_signers = $workspace . '/allowed-signers';
			$lines = array();
			foreach ( $ssh_keys as $key ) {
				$lines[] = '* ' . $key;
			}
			file_put_contents( $allowed_signers, implode( "\n", $lines ) . "\n" );
			$git_args[] = '-c';
			$git_args[] = 'gpg.ssh.allowedSignersFile=' . $allowed_signers;
		}

		return array(
			'git_args' => $git_args,
			'env'      => $env,
		);
	}

	private function temporary_directory( $prefix ) {
		$base = rtrim( sys_get_temp_dir(), '/\\' );
		for ( $i = 0; $i < 20; ++$i ) {
			$path = $base . '/' . $prefix . bin2hex( random_bytes( 8 ) );
			if ( mkdir( $path, 0700 ) ) {
				return $path;
			}
		}

		throw new ApiError( 'could not create temporary directory', 500 );
	}

	private function run_process( $command, $cwd, $env ) {
		$descriptor_spec = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		$process_env = null;
		if ( is_array( $env ) && ! empty( $env ) ) {
			$process_env = $env;
			foreach ( array( 'PATH', 'HOME', 'LANG', 'LC_ALL' ) as $name ) {
				$value = getenv( $name );
				if ( false !== $value && ! array_key_exists( $name, $process_env ) ) {
					$process_env[ $name ] = $value;
				}
			}
		}
		$process = proc_open( $command, $descriptor_spec, $pipes, $cwd, $process_env );
		if ( ! is_resource( $process ) ) {
			throw new ApiError( 'could not start signature verification process', 500 );
		}
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[2] );

		return array(
			'exit_code' => proc_close( $process ),
			'stdout'    => is_string( $stdout ) ? $stdout : '',
			'stderr'    => is_string( $stderr ) ? $stderr : '',
		);
	}

	private function remove_directory( $path ) {
		if ( ! is_dir( $path ) ) {
			return;
		}
		$items = scandir( $path );
		if ( false === $items ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$child = $path . '/' . $item;
			if ( is_dir( $child ) && ! is_link( $child ) ) {
				$this->remove_directory( $child );
			} else {
				unlink( $child );
			}
		}
		rmdir( $path );
	}

	private function structured_commit_write_response( GitRepository $repo, $branch, $old_sha, $new_sha, $pack_bytes, $blob_count = null ) {
		$commit = $repo->read_object( $new_sha )->as_commit();
		$commit_data = array(
			'commit_sha'    => $new_sha,
			'tree_sha'      => $commit->tree,
			'target_branch' => $branch,
			'pack_bytes'    => max( 0, (int) $pack_bytes ),
		);
		if ( null !== $blob_count ) {
			$commit_data['blob_count'] = max( 0, (int) $blob_count );
		}

		return array(
			'commit' => $commit_data,
			'result' => array(
				'branch'  => $branch,
				'old_sha' => $old_sha,
				'new_sha' => $new_sha,
				'success' => true,
				'status'  => 'ok',
			),
		);
	}

	public function grep( $id, $pattern, $options = array() ) {
		$query          = is_array( $options['query'] ?? null ) ? $options['query'] : array();
		$pattern        = (string) ( $query['pattern'] ?? $pattern );
		$case_sensitive = array_key_exists( 'case_sensitive', $query ) ? $this->value_to_bool( $query['case_sensitive'] ) : true;
		$ref            = $options['ref'] ?? $options['rev'] ?? $this->read_metadata( $id )['default_branch'];
		$repo           = $this->get_repo( $id );
		$commit_sha     = $this->resolve_ref( $repo, $ref, $options );
		$context        = is_array( $options['context'] ?? null ) ? $options['context'] : array();
		$before         = max( 0, (int) ( $context['before'] ?? 0 ) );
		$after          = max( 0, (int) ( $context['after'] ?? 0 ) );
		$file_filters   = is_array( $options['file_filters'] ?? null ) ? $options['file_filters'] : array();
		$paths          = isset( $options['paths'] ) && is_array( $options['paths'] ) ? $options['paths'] : array();
		$limits         = is_array( $options['limits'] ?? null ) ? $options['limits'] : array();
		$max_lines      = min( 2000, max( 1, (int) ( $limits['max_lines'] ?? 2000 ) ) );
		$max_per_file   = max( 1, (int) ( $limits['max_matches_per_file'] ?? 200 ) );
		$regex          = $this->grep_regex( $pattern, $case_sensitive );
		$files          = $this->list_files_recursive( $id, array_merge( $options, array( 'ref' => $ref ) ) );
		$matches        = array();
		$total_lines    = 0;
		foreach ( $files as $file ) {
			if ( 'blob' !== $file['type'] ) {
				continue;
			}
			$path = $file['path'];
			if ( ! empty( $paths ) && ! $this->path_matches_filters( $path, $paths ) ) {
				continue;
			}
			if ( ! $this->path_allowed_by_globs( $path, $file_filters['include_globs'] ?? array(), $file_filters['exclude_globs'] ?? array() ) ) {
				continue;
			}
			if ( ! $this->path_allowed_by_extensions( $path, $file_filters['extension_filters'] ?? array() ) ) {
				continue;
			}
			$content = $this->get_file( $id, $path, array_merge( $options, array( 'ref' => $ref ) ) )['content'];
			$lines   = preg_split( "/\r\n|\n|\r/", $content );
			$file_lines = array();
			$seen       = array();
			$file_matches = 0;
			foreach ( $lines as $index => $line ) {
				if ( ! preg_match( $regex, $line ) ) {
					continue;
				}
				if ( $file_matches >= $max_per_file || $total_lines >= $max_lines ) {
					break;
				}
				++$file_matches;
				$start = max( 0, $index - $before );
				$end   = min( count( $lines ) - 1, $index + $after );
				for ( $line_index = $start; $line_index <= $end; ++$line_index ) {
					if ( isset( $seen[ $line_index ] ) || $total_lines >= $max_lines ) {
						continue;
					}
					$seen[ $line_index ] = true;
					++$total_lines;
					$file_lines[] = array(
						'line_number' => $line_index + 1,
						'text'        => $lines[ $line_index ],
						'type'        => $line_index === $index ? 'match' : 'context',
					);
				}
			}
			if ( ! empty( $file_lines ) ) {
				usort(
					$file_lines,
					static function ( $a, $b ) {
						return $a['line_number'] <=> $b['line_number'];
					}
				);
				$matches[] = array(
					'path'  => $path,
					'lines' => $file_lines,
				);
			}
			if ( $total_lines >= $max_lines ) {
				break;
			}
		}

		$pagination = is_array( $options['pagination'] ?? null ) ? $options['pagination'] : array();
		$page       = $this->strict_page( $matches, array_merge( $options, $pagination ) );

		return array(
			'query'       => array(
				'pattern'        => $pattern,
				'case_sensitive' => $case_sensitive,
			),
			'repo'        => array(
				'ref'    => $ref,
				'commit' => $commit_sha,
			),
			'matches'     => $page['items'],
			'next_cursor' => $page['next_cursor'],
			'has_more'    => $page['has_more'],
		);
	}

	public function merge_branch( $id, $source, $target, $options = array() ) {
		if ( ! $source ) {
			throw new ApiError( 'source branch is required', 422 );
		}
		if ( ! $target ) {
			throw new ApiError( 'target branch is required', 422 );
		}
		$repo          = $this->get_repo( $id );
		$previous_head = $repo->get_branch_tip( 'HEAD', array( 'follow_symrefs' => false ) );
		$source_ephemeral = $this->bool_option( $options, 'source_is_ephemeral' ) || $this->bool_option( $options, 'sourceIsEphemeral' );
		$target_ephemeral = $this->bool_option( $options, 'target_is_ephemeral' ) || $this->bool_option( $options, 'targetIsEphemeral' );
		$source_ref       = $this->branch_ref( $source, $source_ephemeral );
		$target_ref       = $this->branch_ref( $target, $target_ephemeral );
		$old_target       = $this->resolve_ref( $repo, $target, array( 'ephemeral' => $target_ephemeral ) );
		$source_sha       = $this->resolve_ref( $repo, $source, array( 'ephemeral' => $source_ephemeral ) );
		$expected_target  = $options['expected_target_sha'] ?? $options['expectedTargetSha'] ?? null;
		if ( null !== $expected_target && $expected_target !== $old_target ) {
			throw new ApiError( 'target branch has changed', 409 );
		}
		$strategy = $options['strategy'] ?? 'merge';
		if ( ! in_array( $strategy, array( 'merge', 'ff_only', 'ff_prefer' ), true ) ) {
			throw new ApiError( 'unsupported merge strategy', 400 );
		}
		if ( 'ff_only' === $strategy && $this->bool_option( $options, 'squash' ) ) {
			throw new ApiError( 'squash is incompatible with ff_only strategy', 400 );
		}
		$merge_base_sha   = $repo->find_first_common_ancestor( $old_target, $source_sha );
		$result_name      = 'merge_commit';
		$new_head         = $source_sha;

		if ( $source_sha === $old_target ) {
			$result_name = 'no_op';
			$new_head    = $old_target;
		} elseif ( $merge_base_sha === $old_target ) {
			$result_name = 'fast_forward';
			$repo->set_branch_tip( $target_ref, $source_sha );
		} elseif ( 'ff_only' === $strategy ) {
			throw new ApiError( 'merge is not a fast-forward', 409 );
		} else {
			try {
				$repo->checkout( $target_ref );
				$result   = $repo->merge( $source_ref, $options );
				$new_head = $result['new_head'];
				$repo->set_branch_tip( $target_ref, $new_head );
			} finally {
				$repo->checkout( $previous_head );
			}
		}
		$new_commit = $repo->read_object( $new_head )->as_commit();

		return array(
			'result'           => $result_name,
			'commit_sha'       => $new_head,
			'tree_sha'         => $new_commit->tree,
			'merge_base_sha'   => $merge_base_sha,
			'source'           => array(
				'branch'    => $source,
				'ephemeral' => $source_ephemeral,
				'sha'       => $source_sha,
			),
			'target'           => array(
				'branch'    => $target,
				'ephemeral' => $target_ephemeral,
				'old_sha'   => $old_target,
				'new_sha'   => $new_head,
			),
			'promoted_commits' => $this->count_commits_since_ancestor( $repo, $source_sha, $merge_base_sha ),
		);
	}

	private function count_commits_since_ancestor( GitRepository $repo, $head_sha, $ancestor_sha ) {
		if ( $head_sha === $ancestor_sha ) {
			return 0;
		}
		$count = 0;
		$seen  = array();
		$stack = array( $head_sha );
		while ( ! empty( $stack ) ) {
			$sha = array_pop( $stack );
			if ( $sha === $ancestor_sha || isset( $seen[ $sha ] ) || Commit::is_null_hash( $sha ) ) {
				continue;
			}
			$seen[ $sha ] = true;
			++$count;
			try {
				$commit = $repo->read_object( $sha )->as_commit();
			} catch ( GitException $e ) {
				unset( $e );
				continue;
			}
			foreach ( $commit->parents as $parent ) {
				$stack[] = $parent;
			}
		}

		return $count;
	}

	public function promote_ephemeral_branch( $id, $source, $target = null, $options = array() ) {
		if ( ! $source ) {
			throw new ApiError( 'source branch is required', 422 );
		}
		$repo       = $this->get_repo( $id );
		$target     = $target ?: $source;
		$source_ref = $this->branch_ref( $source, true );
		$target_ref = $this->branch_ref( $target, false );
		$sha        = $this->resolve_ref( $repo, $source_ref );
		$repo->set_branch_tip( $target_ref, $sha );
		if ( ! array_key_exists( 'delete_ephemeral', $options ) || $this->bool_option( $options, 'delete_ephemeral' ) ) {
			$repo->delete_branch( $source_ref );
		}

		return array(
			'commitSha'           => $sha,
			'commit_sha'          => $sha,
			'source_branch'       => $source,
			'source_is_ephemeral' => true,
			'target_branch'       => $target,
			'target_is_ephemeral' => false,
		);
	}

	public function create_tag( $id, $name, $sha, $options = array() ) {
		if ( ! $name ) {
			throw new ApiError( 'tag name is required', 422 );
		}
		$repo = $this->get_repo( $id );
		$sha  = $this->resolve_ref( $repo, $sha, array( 'ephemeral' => $this->bool_option( $options, 'source_is_ephemeral' ) || $this->bool_option( $options, 'sourceIsEphemeral' ) || $this->bool_option( $options, 'ephemeral' ) ) );
		$fs   = $repo->get_object_storage_filesystem();
		if ( ! $fs->is_dir( 'refs/tags' ) ) {
			$fs->mkdir( 'refs/tags', array( 'recursive' => true ) );
		}
		$fs->put_contents( 'refs/tags/' . $name, $sha );

		return array(
			'name'    => $name,
			'sha'     => $sha,
			'message' => 'tag created',
		);
	}

	public function list_tags( $id, $options = array() ) {
		$repo = $this->get_repo( $id );
		$fs   = $repo->get_object_storage_filesystem();
		$tags = array();
		if ( $fs->is_dir( 'refs/tags' ) ) {
			foreach ( $fs->ls( 'refs/tags' ) as $name ) {
				if ( $fs->is_file( 'refs/tags/' . $name ) ) {
					$sha    = trim( $fs->get_contents( 'refs/tags/' . $name ) );
					$tags[] = array(
						'name'   => $name,
						'sha'    => $sha,
						'cursor' => 't_' . substr( sha1( $name . "\n" . $sha ), 0, 12 ),
					);
				}
			}
		}
		usort(
			$tags,
			static function ( $a, $b ) {
				return strcmp( $a['name'], $b['name'] );
			}
		);

		return $this->strict_paginate( 'tags', $tags, $options );
	}

	public function delete_tag( $id, $name ) {
		$fs = $this->get_repo( $id )->get_object_storage_filesystem();
		$fs->rm( 'refs/tags/' . $name );

		return array(
			'name'    => $name,
			'message' => 'tag deleted',
		);
	}

	public function note( $id, $sha, $content = null, $append = false, $options = array() ) {
		$metadata = $this->read_metadata( $id );
		if ( ! $sha ) {
			throw new ApiError( 'note sha is required', 422 );
		}
		if ( null === $content ) {
			return array(
				'sha'     => $sha,
				'note'    => $metadata['notes'][ $sha ] ?? null,
				'ref_sha' => $this->notes_ref_sha( $metadata ),
			);
		}
		$base_ref = $this->notes_ref_sha( $metadata );
		$this->assert_expected_notes_ref( $options, $base_ref );
		$previous = $append ? ( $metadata['notes'][ $sha ] ?? '' ) : '';
		$metadata['notes'][ $sha ] = $previous . $content;
		$new_ref = $this->calculate_notes_ref_sha( $metadata['notes'] );
		$metadata['notes_ref_sha'] = $new_ref;
		$this->write_metadata( $id, $metadata );

		return $this->note_write_result( $sha, $base_ref, $new_ref );
	}

	public function delete_note( $id, $sha, $options = array() ) {
		$metadata = $this->read_metadata( $id );
		if ( ! $sha ) {
			throw new ApiError( 'note sha is required', 422 );
		}
		$base_ref = $this->notes_ref_sha( $metadata );
		$this->assert_expected_notes_ref( $options, $base_ref );
		unset( $metadata['notes'][ $sha ] );
		$new_ref = $this->calculate_notes_ref_sha( $metadata['notes'] );
		$metadata['notes_ref_sha'] = $new_ref;
		$this->write_metadata( $id, $metadata );

		return $this->note_write_result( $sha, $base_ref, $new_ref );
	}

	private function notes_ref_sha( $metadata ) {
		if ( ! empty( $metadata['notes_ref_sha'] ) ) {
			return $metadata['notes_ref_sha'];
		}

		return $this->calculate_notes_ref_sha( $metadata['notes'] ?? array() );
	}

	private function calculate_notes_ref_sha( $notes ) {
		if ( empty( $notes ) ) {
			return Commit::NULL_HASH;
		}
		ksort( $notes );

		return sha1( json_encode( $notes ) );
	}

	private function assert_expected_notes_ref( $options, $current_ref ) {
		$expected = $options['expected_ref_sha'] ?? $options['expectedRefSha'] ?? null;
		if ( null !== $expected && $expected !== $current_ref ) {
			throw new ApiError( 'notes ref precondition failed', 409 );
		}
	}

	private function note_write_result( $sha, $base_ref, $new_ref ) {
		return array(
			'sha'         => $sha,
			'target_ref'  => 'refs/notes/commits',
			'base_commit' => $base_ref,
			'new_ref_sha' => $new_ref,
			'result'      => array(
				'success' => true,
				'status'  => 'ok',
			),
		);
	}

	public function credential( $id, $name = null, $credential = null ) {
		$metadata = $this->read_metadata( $id );
		if ( null === $credential ) {
			unset( $metadata['credentials'][ $name ] );
			$this->write_metadata( $id, $metadata );
			return null;
		}
		if ( ! is_array( $credential ) ) {
			throw new ApiError( 'credential body is required', 400 );
		}
		if ( ! isset( $credential['username'] ) || ! is_string( $credential['username'] ) || '' === trim( $credential['username'] ) ) {
			throw new ApiError( 'credential username is required', 400 );
		}
		if ( ! isset( $credential['password'] ) || ! is_string( $credential['password'] ) || '' === $credential['password'] ) {
			throw new ApiError( 'credential password is required', 400 );
		}
		$name = $name ?: ( $credential['id'] ?? $this->new_git_credential_id() );
		$existing = $metadata['credentials'][ $name ] ?? array();
		if ( isset( $credential['password'] ) && ! isset( $credential['token'] ) ) {
			$credential['token'] = $credential['password'];
		}
		$credential['id']         = $name;
		$credential['created_at'] = $existing['created_at'] ?? gmdate( 'Y-m-d\TH:i:s\Z' );
		$metadata['credentials'][ $name ] = $credential;
		$this->write_metadata( $id, $metadata );

		return $this->public_credential( $credential );
	}

	public function pull_upstream( $id, $options = array() ) {
		$metadata = $this->read_metadata( $id );
		$base_repo = $metadata['base_repo'] ?? null;
		if ( ! is_array( $base_repo ) ) {
			throw new ApiError( 'repository does not have an upstream', 422 );
		}
		$started_at = gmdate( 'c' );
		$previous_runs = (int) ( $metadata['sync_run_count'] ?? 0 );
		$ref = $options['ref'] ?? $base_repo['ref'] ?? $base_repo['default_branch'] ?? $metadata['default_branch'];
		$this->dispatch_sync_webhooks( $id, 'repo.sync.started', $previous_runs, 0 === $previous_runs, $started_at, null, null );
		try {
			if ( $this->is_internal_fork( $base_repo ) ) {
				$result = $this->pull_internal_upstream( $id, $base_repo, $metadata, $options );
			} else {
				$url = $this->upstream_url( $base_repo, $metadata );
				if ( ! $url ) {
					throw new ApiError( 'upstream url could not be derived', 422 );
				}
				$repo = $this->get_repo( $id );
				$repo->add_remote( 'upstream', $url );
				$remote = $repo->get_remote_client( 'upstream' );
				$sha = $remote->pull( 'refs/heads/' . $ref, array( 'force' => true ) );
				$metadata = $this->read_metadata( $id );
				$metadata['updated_at'] = gmdate( 'c' );
				$this->write_metadata( $id, $metadata );
				$result = array(
					'status' => 'synced',
					'ref'    => $ref,
					'sha'    => $sha,
				);
			}
			$run_count = $this->finish_sync_run( $id );
			$this->dispatch_sync_webhooks( $id, 'repo.sync.succeeded', $run_count, 1 === $run_count, $started_at, gmdate( 'c' ), null );

			return $result;
		} catch ( \Exception $e ) {
			$run_count = $this->finish_sync_run( $id );
			$this->dispatch_sync_webhooks( $id, 'repo.sync.failed', $run_count, 1 === $run_count, $started_at, gmdate( 'c' ), $this->sync_error_message( $e ) );
			throw $e;
		}
	}

	public function push_upstream( $id, $ref = null, $options = array() ) {
		$metadata  = $this->read_metadata( $id );
		$base_repo = $metadata['base_repo'] ?? null;
		if ( ! is_array( $base_repo ) || $this->is_internal_fork( $base_repo ) || ! $this->should_push_upstream( $base_repo ) ) {
			return null;
		}

		$target_ref = null === $ref ? 'refs/heads/' . $metadata['default_branch'] : $ref;
		if ( 0 !== strpos( $target_ref, 'refs/heads/' ) ) {
			return null;
		}
		$branch     = substr( $target_ref, strlen( 'refs/heads/' ) );
		if ( '' === $branch ) {
			return null;
		}

		$started_at = gmdate( 'c' );
		try {
			$url = $this->upstream_url( $base_repo, $metadata );
			if ( ! $url ) {
				throw new ApiError( 'upstream url could not be derived', 422 );
			}
			$repo = $this->get_repo( $id );
			$repo->add_remote( 'upstream', $url );
			$remote      = $repo->get_remote_client( 'upstream' );
			$remote_refs = $remote->ls_refs( 'refs/heads/' . $branch );
			$sha         = $repo->get_branch_tip( $target_ref );
			if ( Commit::is_null_hash( $sha ) ) {
				return null;
			}
			$remote->push( $branch );
			$remote_sha = $remote_refs[ 'refs/heads/' . $branch ] ?? null;
			$status     = $sha === $remote_sha ? 'up_to_date' : 'pushed';
			$result = array(
				'status'     => $status,
				'ref'        => $target_ref,
				'branch'     => $branch,
				'sha'        => $sha,
				'startedAt'  => $started_at,
				'finishedAt' => gmdate( 'c' ),
			);
			$this->record_upstream_push( $id, $result );

			return $result;
		} catch ( \Exception $e ) {
			$result = array(
				'status'     => 'failed',
				'ref'        => $target_ref,
				'branch'     => $branch,
				'error'      => $this->sync_error_message( $e ),
				'startedAt'  => $started_at,
				'finishedAt' => gmdate( 'c' ),
			);
			$this->record_upstream_push( $id, $result );
			if ( $this->bool_option( $options, 'throw_on_failure' ) ) {
				$status_code = $e instanceof ApiError ? $e->status_code : 502;
				throw new ApiError( 'upstream push failed: ' . $result['error'], $status_code );
			}

			return $result;
		}
	}

	public function lfs_path( $id, $oid ) {
		return $this->root . '/lfs/' . $this->safe_id( $id ) . '/' . substr( $oid, 0, 2 ) . '/' . substr( $oid, 2 );
	}

	public function lfs_batch( $id, $operation, $objects, $base_href, $options = array() ) {
		if ( ! in_array( $operation, array( 'download', 'upload' ), true ) ) {
			throw new ApiError( 'invalid lfs operation', 422 );
		}
		$transfers = $options['transfers'] ?? array( 'basic' );
		if ( null === $transfers || array() === $transfers ) {
			$transfers = array( 'basic' );
		}
		if ( ! is_array( $transfers ) || ! in_array( 'basic', $transfers, true ) ) {
			throw new ApiError( 'unsupported lfs transfer adapter', 422 );
		}
		if ( ! is_array( $objects ) ) {
			throw new ApiError( 'lfs objects must be an array', 422 );
		}
		$hash_algo = $options['hash_algo'] ?? 'sha256';
		$result = array();
		foreach ( $objects as $object ) {
			if ( ! is_array( $object ) || ! isset( $object['oid'] ) || ! preg_match( '/^[0-9a-f]{64}$/', (string) $object['oid'] ) || ! isset( $object['size'] ) || (int) $object['size'] < 0 ) {
				throw new ApiError( 'invalid lfs object', 422 );
			}
			$oid  = (string) $object['oid'];
			$path = $this->lfs_path( $id, $oid );
			$exists = file_exists( $path );
			$actions = array();
			$entry = array(
				'oid'  => $oid,
				'size' => (int) $object['size'],
			);
			if ( 'sha256' !== $hash_algo ) {
				$entry['error'] = array(
					'code'    => 409,
					'message' => 'Hash algorithm must be sha256',
				);
				$result[] = $entry;
				continue;
			}
			if ( 'upload' === $operation && ! $exists ) {
				$actions['upload'] = array(
					'href'   => rtrim( $base_href, '/' ) . '/objects/' . rawurlencode( $oid ),
					'header' => array( 'Content-Type' => 'application/octet-stream' ),
				);
			}
			if ( 'download' === $operation && $exists ) {
				$actions['download'] = array( 'href' => rtrim( $base_href, '/' ) . '/objects/' . rawurlencode( $oid ) );
			}
			if ( 'download' === $operation && ! $exists ) {
				$entry['error'] = array(
					'code'    => 404,
					'message' => 'Object does not exist',
				);
			} elseif ( ! empty( $actions ) ) {
				$entry['actions'] = $actions;
			}
			$result[] = $entry;
		}

		return array( 'transfer' => 'basic', 'objects' => $result, 'hash_algo' => 'sha256' );
	}

	public function put_lfs_object( $id, $oid, $bytes ) {
		if ( hash( 'sha256', $bytes ) !== $oid ) {
			throw new ApiError( 'lfs object oid mismatch', 422 );
		}
		$path = $this->lfs_path( $id, $oid );
		$this->ensure_dir( dirname( $path ) );
		file_put_contents( $path, $bytes );

		return array( 'oid' => $oid, 'size' => strlen( $bytes ) );
	}

	public function get_lfs_object( $id, $oid ) {
		$path = $this->lfs_path( $id, $oid );
		if ( ! file_exists( $path ) ) {
			throw new ApiError( 'lfs object not found', 404 );
		}

		return file_get_contents( $path );
	}

	public function get_lfs_object_metadata( $id, $oid ) {
		$path = $this->lfs_path( $id, $oid );
		if ( ! file_exists( $path ) ) {
			throw new ApiError( 'lfs object not found', 404 );
		}

		return array(
			'oid'  => $oid,
			'size' => filesize( $path ),
		);
	}

	public function create_lfs_lock( $id, $body, $owner ) {
		$path = $this->normalize_lfs_lock_path( $body['path'] ?? null );
		$metadata = $this->read_metadata( $id );
		$locks = $this->lfs_locks_from_metadata( $metadata );
		foreach ( $locks as $lock ) {
			if ( ( $lock['path'] ?? null ) === $path ) {
				throw new ApiError( 'already created lock', 409, array( 'lock' => $lock ) );
			}
		}

		$lock = array(
			'id'        => $this->new_lfs_lock_id(),
			'path'      => $path,
			'locked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'owner'     => array( 'name' => $this->normalize_lfs_lock_owner( $owner ) ),
		);
		$metadata['lfs_locks'] = array_merge( $locks, array( $lock ) );
		$metadata['updated_at'] = gmdate( 'c' );
		$this->write_metadata( $id, $metadata );

		return array( 'lock' => $lock );
	}

	public function list_lfs_locks( $id, $options = array() ) {
		$metadata = $this->read_metadata( $id );
		$locks = $this->filter_lfs_locks( $this->lfs_locks_from_metadata( $metadata ), $options );

		return $this->paginate_lfs_locks( array( 'locks' => $locks ), $options );
	}

	public function verify_lfs_locks( $id, $owner, $options = array() ) {
		$metadata = $this->read_metadata( $id );
		$owner = $this->normalize_lfs_lock_owner( $owner );
		$locks = $this->filter_lfs_locks( $this->lfs_locks_from_metadata( $metadata ), $options );
		$ours = array();
		$theirs = array();
		foreach ( $locks as $lock ) {
			if ( ( $lock['owner']['name'] ?? '' ) === $owner ) {
				$ours[] = $lock;
			} else {
				$theirs[] = $lock;
			}
		}

		return $this->paginate_lfs_locks( array( 'ours' => $ours, 'theirs' => $theirs ), $options );
	}

	public function unlock_lfs_lock( $id, $lock_id, $owner, $options = array() ) {
		$metadata = $this->read_metadata( $id );
		$locks = $this->lfs_locks_from_metadata( $metadata );
		$owner = $this->normalize_lfs_lock_owner( $owner );
		$force = $this->bool_option( is_array( $options ) ? $options : array(), 'force' );
		foreach ( $locks as $index => $lock ) {
			if ( (string) ( $lock['id'] ?? '' ) !== (string) $lock_id ) {
				continue;
			}
			if ( ! $force && ( $lock['owner']['name'] ?? '' ) !== $owner ) {
				throw new ApiError( 'cannot unlock another user lock', 403 );
			}
			array_splice( $locks, $index, 1 );
			$metadata['lfs_locks'] = array_values( $locks );
			$metadata['updated_at'] = gmdate( 'c' );
			$this->write_metadata( $id, $metadata );

			return array( 'lock' => $lock );
		}

		throw new ApiError( 'lock not found', 404 );
	}

	public function lfs_lock_conflict_for_update( $id, $owner, $old_oid, $new_oid, $repository = null ) {
		if ( Commit::is_null_hash( $new_oid ) ) {
			return null;
		}
		$metadata = $this->read_metadata( $id );
		$owner = $this->normalize_lfs_lock_owner( $owner );
		$locks_by_path = array();
		foreach ( $this->lfs_locks_from_metadata( $metadata ) as $lock ) {
			if ( ( $lock['owner']['name'] ?? '' ) === $owner ) {
				continue;
			}
			$path = (string) ( $lock['path'] ?? '' );
			if ( '' !== $path ) {
				$locks_by_path[ $path ] = $lock;
			}
		}
		if ( empty( $locks_by_path ) ) {
			return null;
		}
		try {
			$changed_paths = $this->changed_paths_between_commits( $repository ?: $this->get_repo( $id ), $old_oid, $new_oid );
		} catch ( GitException $e ) {
			return null;
		}
		foreach ( $changed_paths as $path ) {
			if ( isset( $locks_by_path[ $path ] ) ) {
				return $locks_by_path[ $path ];
			}
		}

		return null;
	}

	public function lfs_lock_conflict_for_paths( $id, $owner, $paths ) {
		if ( empty( $paths ) ) {
			return null;
		}
		$metadata = $this->read_metadata( $id );
		$owner = $this->normalize_lfs_lock_owner( $owner );
		$changed_paths = array();
		foreach ( $paths as $path ) {
			$path = trim( (string) $path, '/' );
			if ( '' !== $path ) {
				$changed_paths[ $path ] = true;
			}
		}
		if ( empty( $changed_paths ) ) {
			return null;
		}
		foreach ( $this->lfs_locks_from_metadata( $metadata ) as $lock ) {
			if ( ( $lock['owner']['name'] ?? '' ) === $owner ) {
				continue;
			}
			$path = (string) ( $lock['path'] ?? '' );
			if ( isset( $changed_paths[ $path ] ) ) {
				return $lock;
			}
		}

		return null;
	}

	public function mark_import_archival_queued( $id, $details = array() ) {
		$metadata = $this->read_metadata( $id );
		$metadata['import_archival'] = array(
			'status'   => 'queued',
			'queuedAt' => gmdate( 'c' ),
			'ref'      => $details['ref'] ?? null,
			'before'   => $details['before'] ?? null,
			'after'    => $details['after'] ?? null,
		);
		$metadata['updated_at'] = gmdate( 'c' );
		$this->write_metadata( $id, $metadata );

		return $metadata['import_archival'];
	}

	public function dispatch_push_webhooks( $id, $ref, $before, $after ) {
		return $this->dispatch_webhooks(
			$id,
			'push',
			array(
				'repository' => array(
					'id'  => $id,
					'url' => $id,
				),
				'ref'       => $ref,
				'before'    => $before,
				'after'     => $after,
				'pushed_at' => gmdate( 'c' ),
			)
		);
	}

	public function dispatch_sync_webhooks( $id, $event, $run_count, $is_first_sync, $started_at, $completed_at = null, $error = null ) {
		$payload = array(
			'type' => $event,
			'repository' => array(
				'id'  => $id,
				'url' => $id,
			),
			'run_count'     => $run_count,
			'is_first_sync' => $is_first_sync,
			'started_at'    => $started_at,
		);
		if ( null !== $completed_at ) {
			$payload['completed_at'] = $completed_at;
		}
		if ( null !== $error ) {
			$payload['error'] = $error;
		}

		return $this->dispatch_webhooks( $id, $event, $payload );
	}

	public function dispatch_webhooks( $id, $event, $payload ) {
		$this->process_due_webhook_retries( $id );
		$metadata = $this->read_metadata( $id );
		$webhooks = is_array( $metadata['webhooks'] ?? null ) ? $metadata['webhooks'] : array();
		if ( empty( $webhooks ) ) {
			return array();
		}
		$deliveries = array();
		foreach ( $webhooks as $index => $webhook ) {
			if ( ! is_array( $webhook ) || empty( $webhook['url'] ) ) {
				continue;
			}
			$events = $webhook['events'] ?? array( 'push' );
			if ( is_string( $events ) ) {
				$events = array( $events );
			}
			if ( ! $this->webhook_subscribes_to_event( $events, $event ) ) {
				continue;
			}
			$delivery = $this->deliver_webhook( $event, $payload, $webhook, $index, 1 );
			$deliveries[] = $delivery;
			if ( empty( $delivery['ok'] ) ) {
				$metadata['webhook_retries'][] = $this->retry_entry_for_delivery( $event, $payload, $webhook, $index, $delivery, 1 );
			}
		}
		if ( ! empty( $deliveries ) ) {
			$metadata['webhook_deliveries'] = array_slice( array_merge( $deliveries, $metadata['webhook_deliveries'] ?? array() ), 0, 20 );
			$metadata['webhook_retries'] = array_slice( $metadata['webhook_retries'] ?? array(), -100 );
			$metadata['updated_at'] = gmdate( 'c' );
			$this->write_metadata( $id, $metadata );
		}

		return $deliveries;
	}

	private function finish_sync_run( $id ) {
		$metadata = $this->read_metadata( $id );
		$metadata['sync_run_count'] = (int) ( $metadata['sync_run_count'] ?? 0 ) + 1;
		$metadata['updated_at'] = gmdate( 'c' );
		$this->write_metadata( $id, $metadata );

		return $metadata['sync_run_count'];
	}

	private function record_upstream_push( $id, $result ) {
		$metadata = $this->read_metadata( $id );
		$metadata['upstream_push'] = $result;
		$metadata['updated_at'] = gmdate( 'c' );
		$this->write_metadata( $id, $metadata );
	}

	private function sync_error_message( $e ) {
		if ( $e instanceof ApiError ) {
			return $e->getMessage();
		}

		return 'sync failed';
	}

	private function list_files_recursive( $id, $options ) {
		$queue = array( $options['path'] ?? '' );
		$all   = array();
		$list_options = $options;
		unset( $list_options['cursor'], $list_options['limit'] );
		while ( $queue ) {
			$path = array_shift( $queue );
			foreach ( $this->list_files( $id, array_merge( $list_options, array( 'path' => $path ) ) )['entries'] as $entry ) {
				$all[] = $entry;
				if ( 'tree' === $entry['type'] ) {
					$queue[] = $entry['path'];
				}
			}
		}

		return $all;
	}

	private function public_webhooks( $webhooks ) {
		$public = array();
		foreach ( is_array( $webhooks ) ? $webhooks : array() as $webhook ) {
			if ( ! is_array( $webhook ) ) {
				continue;
			}
			$item = $webhook;
			unset( $item['secret'] );
			$public[] = $item;
		}

		return $public;
	}

	private function public_base_repo( $base_repo ) {
		if ( ! is_array( $base_repo ) ) {
			return null;
		}
		$public = array();
		foreach ( array( 'provider', 'owner', 'name' ) as $key ) {
			if ( isset( $base_repo[ $key ] ) ) {
				$public[ $key ] = $base_repo[ $key ];
			}
		}
		if ( ! isset( $public['provider'] ) ) {
			return array();
		}

		return $public;
	}

	private function redact_url_credentials( $url ) {
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || ( ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) ) ) {
			return $url;
		}
		$port     = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path     = $parts['path'] ?? '';
		$query    = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		$fragment = isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';

		return $parts['scheme'] . '://' . $parts['host'] . $port . $path . $query . $fragment;
	}

	private function public_webhook_retries( $retries ) {
		$public = array();
		foreach ( is_array( $retries ) ? $retries : array() as $retry ) {
			if ( ! is_array( $retry ) ) {
				continue;
			}
			$public[] = array(
				'event'          => $retry['event'] ?? null,
				'url'            => $retry['url'] ?? null,
				'webhookId'      => $retry['webhookId'] ?? null,
				'attempt'        => $retry['attempt'] ?? 1,
				'nextAttemptAt'  => $retry['nextAttemptAt'] ?? null,
				'lastStatusCode' => $retry['lastStatusCode'] ?? null,
				'lastError'      => $retry['lastError'] ?? null,
			);
		}

		return $public;
	}

	private function webhook_subscribes_to_event( $events, $event ) {
		foreach ( $events as $subscribed ) {
			if ( '*' === $subscribed || $event === $subscribed ) {
				return true;
			}
			if ( is_string( $subscribed ) && '*' === substr( $subscribed, -1 ) && 0 === strpos( $event, substr( $subscribed, 0, -1 ) ) ) {
				return true;
			}
		}

		return false;
	}

	private function process_due_webhook_retries( $id ) {
		$metadata = $this->read_metadata( $id );
		$queue = is_array( $metadata['webhook_retries'] ?? null ) ? $metadata['webhook_retries'] : array();
		if ( empty( $queue ) ) {
			return array();
		}
		$now = time();
		$remaining = array();
		$deliveries = array();
		foreach ( $queue as $retry ) {
			if ( ! is_array( $retry ) || strtotime( $retry['nextAttemptAt'] ?? '' ) > $now ) {
				$remaining[] = $retry;
				continue;
			}
			$webhook_match = $this->webhook_for_retry( $metadata['webhooks'] ?? array(), $retry );
			if ( null === $webhook_match ) {
				continue;
			}
			list( $webhook, $index ) = $webhook_match;
			$attempt = (int) ( $retry['attempt'] ?? 1 ) + 1;
			$delivery = $this->deliver_webhook( $retry['event'], $retry['payload'] ?? array(), $webhook, $index, $attempt );
			$deliveries[] = $delivery;
			if ( empty( $delivery['ok'] ) && $attempt < $this->webhook_max_attempts( $webhook ) ) {
				$remaining[] = $this->retry_entry_for_delivery( $retry['event'], $retry['payload'] ?? array(), $webhook, $index, $delivery, $attempt );
			}
		}
		if ( ! empty( $deliveries ) || count( $remaining ) !== count( $queue ) ) {
			$metadata['webhook_deliveries'] = array_slice( array_merge( $deliveries, $metadata['webhook_deliveries'] ?? array() ), 0, 20 );
			$metadata['webhook_retries'] = array_slice( $remaining, -100 );
			$metadata['updated_at'] = gmdate( 'c' );
			$this->write_metadata( $id, $metadata );
		}

		return $deliveries;
	}

	private function webhook_for_retry( $webhooks, $retry ) {
		foreach ( is_array( $webhooks ) ? $webhooks : array() as $index => $webhook ) {
			if ( ! is_array( $webhook ) ) {
				continue;
			}
			$id_matches = isset( $retry['webhookId'] ) && ( $webhook['id'] ?? (string) $index ) === $retry['webhookId'];
			$index_matches = isset( $retry['webhookIndex'] ) && (int) $retry['webhookIndex'] === (int) $index;
			if ( $id_matches || $index_matches ) {
				return array( $webhook, $index );
			}
		}

		return null;
	}

	private function retry_entry_for_delivery( $event, $payload, $webhook, $index, $delivery, $attempt ) {
		return array(
			'event'          => $event,
			'payload'        => $payload,
			'url'            => $webhook['url'],
			'webhookId'      => $webhook['id'] ?? (string) $index,
			'webhookIndex'   => $index,
			'attempt'        => $attempt,
			'nextAttemptAt'  => gmdate( 'c', time() + $this->webhook_retry_delay( $webhook, $attempt ) ),
			'lastStatusCode' => $delivery['statusCode'] ?? 0,
			'lastError'      => $delivery['error'] ?? null,
		);
	}

	private function webhook_max_attempts( $webhook ) {
		return max( 1, min( 10, (int) ( $webhook['maxAttempts'] ?? $webhook['max_attempts'] ?? 3 ) ) );
	}

	private function webhook_retry_delay( $webhook, $attempt ) {
		if ( isset( $webhook['retryDelay'] ) || isset( $webhook['retry_delay'] ) ) {
			return max( 0, (int) ( $webhook['retryDelay'] ?? $webhook['retry_delay'] ) );
		}
		$delays = array( 60, 300, 900 );

		return $delays[ max( 0, min( count( $delays ) - 1, $attempt - 1 ) ) ];
	}

	private function deliver_webhook( $event, $payload, $webhook, $index, $attempt = 1 ) {
		$body = json_encode( $payload );
		$timestamp = time();
		$secret = (string) ( $webhook['secret'] ?? '' );
		$signature = hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
		$headers = array(
			'Content-Type: application/json',
			'User-Agent: PHP-Git-Server-Webhook/1.0',
			'X-PHP-Git-Server-Event: ' . $event,
			'X-PHP-Git-Server-Signature: t=' . $timestamp . ',sha256=' . $signature,
		);
		$status = 0;
		$error = null;
		$result = @file_get_contents(
			$webhook['url'],
			false,
			stream_context_create(
				array(
					'http' => array(
						'method'        => 'POST',
						'header'        => implode( "\r\n", $headers ),
						'content'       => $body,
						'timeout'       => (float) ( $webhook['timeout'] ?? 2 ),
						'ignore_errors' => true,
					),
				)
			)
		);
		unset( $result );
		foreach ( $http_response_header ?? array() as $header ) {
			if ( preg_match( '#^HTTP/\S+\s+(\d+)#', $header, $matches ) ) {
				$status = (int) $matches[1];
				break;
			}
		}
		if ( 0 === $status ) {
			$error = 'delivery failed';
		} elseif ( $status < 200 || $status >= 300 ) {
			$error = 'delivery returned HTTP ' . $status;
		}

		return array(
			'event'       => $event,
			'url'         => $webhook['url'],
			'webhookId'   => $webhook['id'] ?? (string) $index,
			'statusCode'  => $status,
			'ok'          => $status >= 200 && $status < 300,
			'attempt'     => $attempt,
			'deliveredAt' => gmdate( 'c' ),
			'error'       => $error,
		);
	}

	private function diff_paths_from_options( $options ) {
		$values = array();
		foreach ( array( 'path', 'paths' ) as $key ) {
			if ( array_key_exists( $key, $options ) ) {
				$this->collect_path_values( $options[ $key ], $values );
			}
		}
		if ( empty( $values ) ) {
			return array( '' );
		}

		$paths = array();
		foreach ( $values as $path ) {
			$path = trim( (string) $path, '/' );
			if ( '' === $path || '.' === $path ) {
				return array( '' );
			}
			$paths[] = $path;
		}

		return array_values( array_unique( $paths ) );
	}

	private function collect_path_values( $value, &$values ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				$this->collect_path_values( $item, $values );
			}
			return;
		}

		$values[] = $value;
	}

	private function commit_record( GitRepository $repo, $sha, $include_details = true ) {
		$commit = $repo->read_object( $sha )->as_commit();
		$author = $this->parse_signature_identity( $commit->author );
		$committer = $this->parse_signature_identity( $commit->committer );

		$record = array(
			'sha'             => $sha,
			'date'            => $this->format_git_time( $commit->author_date ),
			'message'         => $commit->message,
			'author_name'     => $author['name'],
			'author_email'    => $author['email'],
			'committer_name'  => $committer['name'],
			'committer_email' => $committer['email'],
		);

		if ( $include_details && isset( $commit->gpgsig ) && '' !== (string) $commit->gpgsig ) {
			$record['payload']   = $commit->get_commit_string();
			$record['signature'] = $commit->gpgsig;
		}

		return $record;
	}

	private function commit_history_path_filter( $options ) {
		$path = $options['path'] ?? null;
		if ( is_array( $path ) ) {
			$path = reset( $path );
		}
		if ( null === $path ) {
			return null;
		}
		$path = trim( (string) $path, '/' );
		if ( '' === $path || '.' === $path ) {
			return null;
		}

		return $path;
	}

	private function commit_touches_path( GitRepository $repo, $sha, $path ) {
		$commit      = $repo->read_object( $sha )->as_commit();
		$current_oid = $this->path_oid_at_commit( $repo, $sha, $path );
		if ( empty( $commit->parents ) ) {
			return null !== $current_oid;
		}
		foreach ( $commit->parents as $parent_sha ) {
			$parent_oid = $this->path_oid_at_commit( $repo, $parent_sha, $path );
			if ( $parent_oid !== $current_oid ) {
				return true;
			}
		}

		return false;
	}

	private function path_oid_at_commit( GitRepository $repo, $sha, $path ) {
		try {
			return $repo->find_hash_by_path( $path, $sha );
		} catch ( GitException $e ) {
			unset( $e );

			return null;
		}
	}

	private function last_touch_commits_for_files( GitRepository $repo, $head, $files ) {
		if ( Commit::is_null_hash( $head ) || empty( $files ) ) {
			return array();
		}
		$pending = array();
		foreach ( $files as $file ) {
			if ( isset( $file['path'] ) ) {
				$pending[ $file['path'] ] = true;
			}
		}
		$last_commits = array();
		$history      = array_unique( array_merge( array( $head ), $repo->get_ancestors_hashes( array( 'commit_hash' => $head, 'on_missing' => 'return-early' ) ) ) );
		foreach ( $history as $sha ) {
			if ( empty( $pending ) ) {
				break;
			}
			if ( Commit::is_null_hash( $sha ) || ! $repo->has_object( $sha ) ) {
				continue;
			}
			foreach ( array_keys( $pending ) as $path ) {
				if ( $this->commit_touches_path( $repo, $sha, $path ) ) {
					$last_commits[ $path ] = $sha;
					unset( $pending[ $path ] );
				}
			}
		}

		return $last_commits;
	}

	private function commit_metadata_summary( GitRepository $repo, $sha ) {
		$commit = $repo->read_object( $sha )->as_commit();
		$author = $this->parse_signature_identity( $commit->author );

		return array(
			'author'  => $author['name'],
			'date'    => $this->format_git_time( $commit->author_date ),
			'message' => $commit->message,
		);
	}

	private function serialize_diff_tree( $diff ) {
		$serialized = array();
		foreach ( $diff as $name => $entry ) {
			if ( 'DELETE_PLACEHOLDER' === $entry ) {
				$serialized[ $name ] = array( 'status' => 'deleted' );
				continue;
			}
			$item = array(
				'name' => $entry->name,
				'mode' => $entry->mode,
				'sha'  => $entry->hash,
				'type' => $entry instanceof TreeEntry ? $this->entry_type( $entry ) : 'unknown',
			);
			if ( isset( $entry->content ) && is_array( $entry->content ) ) {
				$item['content'] = isset( $entry->content['type'] ) ? $entry->content : $this->serialize_diff_tree( $entry->content );
			}
			$serialized[ $name ] = $item;
		}

		return $serialized;
	}

	private function filter_diff_tree_by_paths( $diff, $paths, $prefix = '' ) {
		$filtered = array();
		foreach ( $diff as $name => $entry ) {
			$path = '' === $prefix ? $name : $prefix . '/' . $name;
			if ( $this->path_matches_filters( $path, $paths ) ) {
				$filtered[ $name ] = $entry;
				continue;
			}
			if ( 'DELETE_PLACEHOLDER' === $entry ) {
				continue;
			}
			if ( ! $this->path_has_descendant_filter( $path, $paths ) ) {
				continue;
			}
			if ( isset( $entry->content ) && is_array( $entry->content ) && ! isset( $entry->content['type'] ) ) {
				$child_content = $this->filter_diff_tree_by_paths( $entry->content, $paths, $path );
				if ( ! empty( $child_content ) ) {
					$filtered_entry = clone $entry;
					$filtered_entry->content = $child_content;
					$filtered[ $name ] = $filtered_entry;
				}
			}
		}

		return $filtered;
	}

	private function has_path_filters( $paths ) {
		return ! ( 1 === count( $paths ) && '' === $paths[0] );
	}

	private function path_matches_filters( $path, $filters ) {
		$path = trim( (string) $path, '/' );
		foreach ( $filters as $filter ) {
			if ( '' === $filter || $path === $filter || 0 === strpos( $path, $filter . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	private function path_has_descendant_filter( $path, $filters ) {
		$path = trim( (string) $path, '/' );
		foreach ( $filters as $filter ) {
			if ( '' !== $path && 0 === strpos( $filter, $path . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	private function flatten_diff_tree( $diff, $prefix = '' ) {
		$files = array();
		foreach ( $diff as $name => $entry ) {
			$path = '' === $prefix ? $name : $prefix . '/' . $name;
			if ( 'DELETE_PLACEHOLDER' === $entry ) {
				$files[] = array( 'path' => $path, 'status' => 'deleted' );
				continue;
			}
			if ( isset( $entry->content ) && is_array( $entry->content ) && ! isset( $entry->content['type'] ) ) {
				$files = array_merge( $files, $this->flatten_diff_tree( $entry->content, $path ) );
				continue;
			}
			$files[] = array(
				'path'   => $path,
				'status' => 'modified',
				'sha'    => $entry->hash,
				'mode'   => $entry->mode,
			);
		}

		return $files;
	}

	private function apply_unified_diff_to_tree( $id, $base_ref, $diff, $options = array() ) {
		$updates      = array();
		$deletes      = array();
		$current_file = null;
		$old_path     = null;
		$new_path     = null;
		$hunks        = array();
		$lines        = preg_split( "/\r\n|\n|\r/", $diff );

		$flush = function () use ( &$updates, &$deletes, &$current_file, &$old_path, &$new_path, &$hunks, $id, $base_ref, $options ) {
			if ( null === $current_file ) {
				return;
			}
			if ( '/dev/null' === $new_path ) {
				$deletes[] = $old_path;
			} else {
				$updates[] = array(
					'path'    => $new_path,
					'content' => $this->apply_hunks_to_file( $id, $base_ref, '/dev/null' === $old_path ? null : $old_path, $hunks, $options ),
				);
			}
			$current_file = null;
			$old_path     = null;
			$new_path     = null;
			$hunks        = array();
		};

		foreach ( $lines as $line ) {
			if ( 0 === strpos( $line, 'diff --git ' ) ) {
				$flush();
				$current_file = $line;
				continue;
			}
			if ( null === $current_file ) {
				continue;
			}
			if ( 0 === strpos( $line, '--- ' ) ) {
				$old_path = $this->diff_path( substr( $line, 4 ) );
				continue;
			}
			if ( 0 === strpos( $line, '+++ ' ) ) {
				$new_path = $this->diff_path( substr( $line, 4 ) );
				continue;
			}
			if ( preg_match( '/^@@ -(\d+)(?:,\d+)? \+(\d+)(?:,\d+)? @@/', $line, $matches ) ) {
				$hunks[] = array(
					'old_start' => (int) $matches[1],
					'lines'     => array(),
				);
				continue;
			}
			if ( ! empty( $hunks ) ) {
				$hunks[ count( $hunks ) - 1 ]['lines'][] = $line;
			}
		}
		$flush();

		return array(
			'files'   => $updates,
			'deletes' => $deletes,
		);
	}

	private function apply_hunks_to_file( $id, $base_ref, $path, $hunks, $options = array() ) {
		$original = array();
		if ( null !== $path ) {
			try {
				$original = preg_split( "/\n/", $this->get_file( $id, $path, array_merge( $options, array( 'ref' => $base_ref ) ) )['content'] );
			} catch ( ApiError $e ) {
				$original = array();
			}
		}
		if ( array( '' ) === $original ) {
			$original = array();
		}

		$output    = array();
		$old_index = 0;
		foreach ( $hunks as $hunk ) {
			$hunk_old_index = max( 0, $hunk['old_start'] - 1 );
			while ( $old_index < $hunk_old_index && $old_index < count( $original ) ) {
				$output[] = $original[ $old_index++ ];
			}
			foreach ( $hunk['lines'] as $line ) {
				if ( '' === $line ) {
					continue;
				}
				$prefix = $line[0];
				$value  = substr( $line, 1 );
				if ( ' ' === $prefix ) {
					$output[] = $old_index < count( $original ) ? $original[ $old_index ] : $value;
					++$old_index;
				} elseif ( '-' === $prefix ) {
					++$old_index;
				} elseif ( '+' === $prefix ) {
					$output[] = $value;
				}
			}
		}
		while ( $old_index < count( $original ) ) {
			$output[] = $original[ $old_index++ ];
		}

		return implode( "\n", $output );
	}

	private function diff_path( $path ) {
		$path = trim( $path );
		if ( '/dev/null' === $path ) {
			return '/dev/null';
		}
		if ( 0 === strpos( $path, 'a/' ) || 0 === strpos( $path, 'b/' ) ) {
			return substr( $path, 2 );
		}

		return $path;
	}

	private function path_allowed_by_globs( $path, $include_globs, $exclude_globs ) {
		$include_globs = is_array( $include_globs ) ? $include_globs : array();
		$exclude_globs = is_array( $exclude_globs ) ? $exclude_globs : array();
		$included      = empty( $include_globs );
		foreach ( $include_globs as $glob ) {
			if ( fnmatch( $glob, $path ) ) {
				$included = true;
				break;
			}
		}
		foreach ( $exclude_globs as $glob ) {
			if ( fnmatch( $glob, $path ) ) {
				return false;
			}
		}

		return $included;
	}

	private function path_allowed_by_extensions( $path, $extensions ) {
		if ( ! is_array( $extensions ) || empty( $extensions ) ) {
			return true;
		}
		$path_extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		foreach ( $extensions as $extension ) {
			$extension = strtolower( ltrim( (string) $extension, '.' ) );
			if ( $extension === $path_extension ) {
				return true;
			}
		}

		return false;
	}

	private function grep_regex( $pattern, $case_sensitive ) {
		$flags = $case_sensitive ? '' : 'i';
		$regex = '/' . str_replace( '/', '\\/', (string) $pattern ) . '/' . $flags;
		if ( false !== @preg_match( $regex, '' ) ) {
			return $regex;
		}

		return '/' . preg_quote( (string) $pattern, '/' ) . '/' . $flags;
	}

	private function value_to_bool( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			return in_array( strtolower( $value ), array( '1', 'true', 'yes', 'on' ), true );
		}

		return (bool) $value;
	}

	private function bool_option( $options, $key ) {
		if ( ! array_key_exists( $key, $options ) ) {
			return false;
		}

		return $this->value_to_bool( $options[ $key ] );
	}

	private function should_push_upstream( $base_repo ) {
		if ( $this->is_public_upstream_auth( $base_repo ) ) {
			return false;
		}

		foreach ( array( 'push', 'push_on_write', 'pushOnWrite', 'forward_push', 'forwardPush', 'write_through', 'writeThrough' ) as $key ) {
			if ( $this->bool_option( $base_repo, $key ) ) {
				return true;
			}
		}
		$mode = strtolower(
			(string) ( $base_repo['mode'] ?? $base_repo['sync_mode'] ?? $base_repo['syncMode'] ?? '' )
		);

		return in_array( $mode, array( 'push', 'push-on-write', 'read-write', 'read_write', 'mirror-write', 'mirror_write' ), true );
	}

	private function is_public_upstream_auth( $base_repo ) {
		$auth = $base_repo['auth'] ?? null;
		if ( is_array( $auth ) ) {
			$auth_type = $auth['auth_type'] ?? $auth['authType'] ?? null;
			if ( 'public' === strtolower( (string) $auth_type ) ) {
				return true;
			}
		}

		$auth_type = $base_repo['auth_type'] ?? $base_repo['authType'] ?? null;
		return 'public' === strtolower( (string) $auth_type );
	}

	private function branch_ref( $branch, $ephemeral = false ) {
		$branch = (string) $branch;
		if ( $ephemeral && 0 === strpos( $branch, 'refs/ephemeral/heads/' ) ) {
			return $branch;
		}
		if ( $ephemeral && 0 === strpos( $branch, 'refs/namespaces/ephemeral/refs/heads/' ) ) {
			return 'refs/ephemeral/heads/' . substr( $branch, strlen( 'refs/namespaces/ephemeral/refs/heads/' ) );
		}
		if ( $ephemeral && 0 === strpos( $branch, 'refs/heads/' ) ) {
			return 'refs/ephemeral/heads/' . substr( $branch, strlen( 'refs/heads/' ) );
		}
		if ( 0 === strpos( $branch, 'refs/' ) ) {
			return $branch;
		}

		return ( $ephemeral ? 'refs/ephemeral/heads/' : 'refs/heads/' ) . $branch;
	}

	public function resolve_repo_ref( $id, $ref, $options = array() ) {
		return $this->resolve_ref( $this->get_repo( $id ), $ref, $options );
	}

	public function branch_tip( $id, $branch, $options = array() ) {
		return $this->resolve_repo_ref( $id, $branch, $options );
	}

	private function is_internal_fork( $base_repo ) {
		$provider = strtolower( (string) ( $base_repo['provider'] ?? $base_repo['upstream_provider'] ?? $base_repo['upstreamProvider'] ?? '' ) );
		if ( isset( $base_repo['url'] ) || isset( $base_repo['remote_url'] ) || isset( $base_repo['remoteUrl'] ) || isset( $base_repo['upstream_url'] ) || isset( $base_repo['upstreamUrl'] ) ) {
			return false;
		}
		if ( in_array( $provider, array( 'github', 'gitlab', 'bitbucket' ), true ) ) {
			return false;
		}

		return ( $base_repo['operation'] ?? null ) === 'fork' || isset( $base_repo['id'] ) || isset( $base_repo['name'] );
	}

	private function fork_internal_repo( $id, GitRepository $repo, $base_repo, $default_branch ) {
		$source_id = $this->internal_source_id( $base_repo );
		if ( ! $source_id ) {
			throw new ApiError( 'base repo id is required for fork', 422 );
		}
		$source_path = $this->repo_path( $source_id ) . '/git';
		$target_path = $this->repo_path( $id ) . '/git';
		if ( ! is_dir( $source_path ) ) {
			throw new ApiError( 'base repo not found', 404 );
		}
		$this->copy_dir( $source_path, $target_path );
		$ref = $base_repo['sha'] ?? $base_repo['ref'] ?? null;
		if ( $ref ) {
			$sha = $this->resolve_ref( $repo, $ref );
			$repo->set_branch_tip( 'refs/heads/' . $default_branch, $sha );
			$repo->set_branch_tip( 'HEAD', 'ref: refs/heads/' . $default_branch );
		}
	}

	private function upstream_url( $base_repo, $metadata ) {
		$url = $base_repo['url'] ?? $base_repo['remote_url'] ?? $base_repo['remoteUrl'] ?? $base_repo['upstream_url'] ?? $base_repo['upstreamUrl'] ?? null;
		if ( ! $url && isset( $base_repo['owner'], $base_repo['name'] ) ) {
			$provider = strtolower( (string) ( $base_repo['provider'] ?? 'github' ) );
			$host = $base_repo['upstream_host'] ?? $base_repo['upstreamHost'] ?? null;
			$provider_hosts = array(
				'github'    => 'github.com',
				'gitlab'    => 'gitlab.com',
				'bitbucket' => 'bitbucket.org',
				'codeberg'  => 'codeberg.org',
				'sr.ht'     => 'git.sr.ht',
				'sourcehut' => 'git.sr.ht',
			);
			$host = $host ?: ( $provider_hosts[ $provider ] ?? null );
			if ( $host ) {
				$url = 'https://' . $host . '/' . rawurlencode( $base_repo['owner'] ) . '/' . rawurlencode( $base_repo['name'] ) . '.git';
			}
		}
		$credentials = $metadata['credentials']['default'] ?? ( is_array( $metadata['credentials'] ?? null ) ? reset( $metadata['credentials'] ) : null );
		if ( $url && is_array( $credentials ) && ! empty( $credentials['token'] ) ) {
			$parts = parse_url( $url );
			if ( is_array( $parts ) && isset( $parts['scheme'], $parts['host'] ) ) {
				$user = rawurlencode( $credentials['username'] ?? 'token' );
				$pass = rawurlencode( $credentials['token'] );
				$port = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
				$path = $parts['path'] ?? '';
				$url = $parts['scheme'] . '://' . $user . ':' . $pass . '@' . $parts['host'] . $port . $path;
			}
		}

		return $url;
	}

	private function new_git_credential_id() {
		return 'ggc_' . bin2hex( random_bytes( 8 ) );
	}

	private function public_credential( $credential ) {
		return array(
			'id'         => $credential['id'],
			'created_at' => $credential['created_at'],
		);
	}

	private function copy_dir( $source, $target ) {
		$this->ensure_dir( $target );
		foreach ( scandir( $source ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$source_path = $source . '/' . $entry;
			$target_path = $target . '/' . $entry;
			if ( is_dir( $source_path ) ) {
				$this->copy_dir( $source_path, $target_path );
			} else {
				$this->ensure_dir( dirname( $target_path ) );
				copy( $source_path, $target_path );
			}
		}
	}

	private function pull_internal_upstream( $id, $base_repo, $metadata, $options ) {
		$source_id = $this->internal_source_id( $base_repo );
		if ( ! $source_id ) {
			throw new ApiError( 'base repo id is required for pull-upstream', 422 );
		}
		$source_path = $this->repo_path( $source_id ) . '/git';
		$target_path = $this->repo_path( $id ) . '/git';
		if ( ! is_dir( $source_path ) ) {
			throw new ApiError( 'base repo not found', 404 );
		}
		$ref = $options['ref'] ?? $base_repo['ref'] ?? $base_repo['default_branch'] ?? $metadata['default_branch'];
		$source_repo = $this->get_repo( $source_id );
		$sha = $this->resolve_ref( $source_repo, $ref );
		$this->copy_dir( $source_path . '/objects', $target_path . '/objects' );
		$this->get_repo( $id )->set_branch_tip( $this->branch_ref( $ref, false ), $sha );
		$metadata = $this->read_metadata( $id );
		$metadata['updated_at'] = gmdate( 'c' );
		$this->write_metadata( $id, $metadata );

		return array(
			'status' => 'synced',
			'ref'    => $ref,
			'sha'    => $sha,
		);
	}

	private function internal_source_id( $base_repo ) {
		if ( isset( $base_repo['id'] ) ) {
			return $base_repo['id'];
		}
		if ( isset( $base_repo['owner'], $base_repo['name'] ) ) {
			return $base_repo['owner'] . '/' . $base_repo['name'];
		}

		return $base_repo['name'] ?? null;
	}

	private function default_branch_for_new_repo( $base_repo ) {
		if ( is_array( $base_repo ) && $this->is_internal_fork( $base_repo ) ) {
			$source_id = $this->internal_source_id( $base_repo );
			if ( $source_id ) {
				try {
					return $this->read_metadata( $source_id )['default_branch'] ?? 'main';
				} catch ( ApiError $e ) {
					unset( $e );
				}
			}
		}

		return 'main';
	}

	private function content_type_for_path( $path ) {
		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$types     = array(
			'css'  => 'text/css; charset=utf-8',
			'html' => 'text/html; charset=utf-8',
			'js'   => 'text/javascript; charset=utf-8',
			'json' => 'application/json',
			'md'   => 'text/markdown; charset=utf-8',
			'txt'  => 'text/plain; charset=utf-8',
			'xml'  => 'application/xml',
		);

		return $types[ $extension ] ?? 'application/octet-stream';
	}

	private function resolve_ref( GitRepository $repo, $ref, $options = array() ) {
		if ( preg_match( '/^[0-9a-f]{40}$/', $ref ) ) {
			return $ref;
		}
		try {
			return $repo->get_branch_tip( $ref );
		} catch ( GitException $e ) {
			unset( $e );
		}
		try {
			return $repo->get_branch_tip( $this->branch_ref( $ref, $this->bool_option( $options, 'ephemeral' ) ) );
		} catch ( GitException $e ) {
			unset( $e );
		}
		try {
			return $repo->get_branch_tip( 'refs/tags/' . $ref );
		} catch ( GitException $e ) {
			unset( $e );
		}

		throw new ApiError( 'ref not found', 404 );
	}

	private function format_signature( $signature ) {
		$name  = $signature['name'] ?? 'PHP Git Server';
		$email = $signature['email'] ?? 'php-git-server@example.local';

		return $name . ' <' . $email . '>';
	}

	private function parse_signature_identity( $signature ) {
		if ( preg_match( '/^(.*)\s+<([^>]+)>$/', (string) $signature, $matches ) ) {
			return array(
				'name'  => trim( $matches[1] ),
				'email' => trim( $matches[2] ),
			);
		}

		return array(
			'name'  => trim( (string) $signature ),
			'email' => '',
		);
	}

	private function format_git_time( $time ) {
		if ( preg_match( '/^(\d+)\s+([+-]\d{2})(\d{2})$/', (string) $time, $matches ) ) {
			$datetime = new \DateTimeImmutable( '@' . $matches[1] );
			return $datetime->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
		}
		try {
			return ( new \DateTimeImmutable( (string) $time ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
		} catch ( \Exception $e ) {
			return gmdate( 'Y-m-d\TH:i:s\Z' );
		}
	}

	private function http_date_for_git_time( $time ) {
		if ( preg_match( '/^(\d+)\s+([+-]\d{2})(\d{2})$/', (string) $time, $matches ) ) {
			return gmdate( 'D, d M Y H:i:s', (int) $matches[1] ) . ' GMT';
		}
		try {
			$timestamp = ( new \DateTimeImmutable( (string) $time ) )->getTimestamp();
			return gmdate( 'D, d M Y H:i:s', $timestamp ) . ' GMT';
		} catch ( \Exception $e ) {
			return gmdate( 'D, d M Y H:i:s' ) . ' GMT';
		}
	}

	private function entry_type( TreeEntry $entry ) {
		if ( $entry->is_tree() ) {
			return 'tree';
		}
		if ( $entry->is_file() ) {
			return 'blob';
		}
		if ( TreeEntry::FILE_MODE_SYMBOLIC_LINK === $entry->get_mode_bucket() ) {
			return 'symlink';
		}
		if ( TreeEntry::FILE_MODE_COMMIT === $entry->get_mode_bucket() ) {
			return 'submodule';
		}

		return 'unknown';
	}

	private function paginate( $key, $items, $options ) {
		$limit  = min( 100, max( 1, (int) ( $options['limit'] ?? 20 ) ) );
		$cursor = (int) ( $options['cursor'] ?? 0 );
		$page   = array_slice( $items, $cursor, $limit );
		$next   = $cursor + count( $page );

		return array(
			$key           => $page,
			'items'        => $page,
			'next_cursor'  => $next < count( $items ) ? (string) $next : null,
			'nextCursor'   => $next < count( $items ) ? (string) $next : null,
			'has_more'     => $next < count( $items ),
			'hasMore'      => $next < count( $items ),
		);
	}

	private function lfs_locks_from_metadata( $metadata ) {
		$locks = $metadata['lfs_locks'] ?? array();
		return is_array( $locks ) ? array_values( array_filter( $locks, 'is_array' ) ) : array();
	}

	private function normalize_lfs_lock_path( $path ) {
		$path = trim( (string) $path );
		if ( '' === $path || false !== strpos( $path, "\0" ) || 0 === strpos( $path, '/' ) || preg_match( '#(?:^|/)\.\.(?:/|$)#', $path ) ) {
			throw new ApiError( 'invalid lfs lock path', 422 );
		}

		return $path;
	}

	private function normalize_lfs_lock_owner( $owner ) {
		$owner = trim( (string) $owner );
		return '' === $owner ? 'authenticated-user' : $owner;
	}

	private function new_lfs_lock_id() {
		return 'lfs_lock_' . bin2hex( random_bytes( 8 ) );
	}

	private function changed_paths_between_commits( GitRepository $repository, $old_oid, $new_oid ) {
		$new_paths = $this->file_map_for_commit( $repository, $new_oid );
		if ( Commit::is_null_hash( $old_oid ) ) {
			return array_keys( $new_paths );
		}
		$old_paths = $this->file_map_for_commit( $repository, $old_oid );
		$all_paths = array_unique( array_merge( array_keys( $old_paths ), array_keys( $new_paths ) ) );
		$changed = array();
		foreach ( $all_paths as $path ) {
			if ( ( $old_paths[ $path ] ?? null ) !== ( $new_paths[ $path ] ?? null ) ) {
				$changed[] = $path;
			}
		}

		return $changed;
	}

	private function file_map_for_commit( GitRepository $repository, $commit_hash ) {
		if ( Commit::is_null_hash( $commit_hash ) ) {
			return array();
		}
		$commit = $repository->read_object( $commit_hash )->as_commit();
		if ( ! $commit->tree ) {
			return array();
		}

		return $this->file_map_for_tree( $repository, $commit->tree );
	}

	private function file_map_for_tree( GitRepository $repository, $tree_hash, $prefix = '' ) {
		$tree = $repository->read_object( $tree_hash )->as_tree();
		$files = array();
		foreach ( $tree->entries as $name => $entry ) {
			$path = '' === $prefix ? $name : $prefix . '/' . $name;
			if ( $entry->is_tree() ) {
				$files += $this->file_map_for_tree( $repository, $entry->hash, $path );
				continue;
			}
			$files[ $path ] = $entry->get_mode_bucket() . ' ' . $entry->hash;
		}

		return $files;
	}

	private function filter_lfs_locks( $locks, $options ) {
		$path = isset( $options['path'] ) ? (string) $options['path'] : null;
		$lock_id = isset( $options['id'] ) ? (string) $options['id'] : null;
		$filtered = array();
		foreach ( $locks as $lock ) {
			if ( null !== $path && $path !== (string) ( $lock['path'] ?? '' ) ) {
				continue;
			}
			if ( null !== $lock_id && $lock_id !== (string) ( $lock['id'] ?? '' ) ) {
				continue;
			}
			$filtered[] = $lock;
		}

		return $filtered;
	}

	private function paginate_lfs_locks( $payload, $options ) {
		$limit  = $this->lfs_lock_limit( $options );
		$cursor = $this->lfs_lock_cursor( $options );
		$next = null;
		foreach ( array( 'locks', 'ours', 'theirs' ) as $key ) {
			if ( ! isset( $payload[ $key ] ) ) {
				continue;
			}
			$total = count( $payload[ $key ] );
			$payload[ $key ] = array_slice( $payload[ $key ], $cursor, $limit );
			$key_next = $cursor + count( $payload[ $key ] );
			if ( $key_next < $total ) {
				$next = null === $next ? $key_next : min( $next, $key_next );
			}
		}
		if ( null !== $next ) {
			$payload['next_cursor'] = (string) $next;
		}

		return $payload;
	}

	private function lfs_lock_limit( $options ) {
		if ( ! array_key_exists( 'limit', $options ) ) {
			return 100;
		}
		$limit = $options['limit'];
		if ( is_array( $limit ) || ! preg_match( '/^-?\d+$/', (string) $limit ) ) {
			throw new ApiError( 'invalid lfs lock limit', 422 );
		}
		$limit = (int) $limit;
		if ( $limit < 1 ) {
			throw new ApiError( 'lfs lock limit is below minimum 1', 422 );
		}
		if ( $limit > 100 ) {
			throw new ApiError( 'lfs lock limit is above maximum 100', 422 );
		}

		return $limit;
	}

	private function lfs_lock_cursor( $options ) {
		if ( ! array_key_exists( 'cursor', $options ) ) {
			return 0;
		}
		$cursor = $options['cursor'];
		if ( is_array( $cursor ) || ! preg_match( '/^\d+$/', (string) $cursor ) ) {
			throw new ApiError( 'invalid lfs lock cursor', 422 );
		}

		return (int) $cursor;
	}

	private function strict_paginate( $key, $items, $options, $limits = array() ) {
		$page = $this->strict_page( $items, $options, $limits );

		return array(
			$key        => $page['items'],
			'has_more' => $page['has_more'],
		) + ( null === $page['next_cursor'] ? array() : array( 'next_cursor' => $page['next_cursor'] ) );
	}

	private function strict_page( $items, $options, $limits = array() ) {
		$default_limit = (int) ( $limits['default'] ?? 20 );
		$max_limit     = (int) ( $limits['max'] ?? 100 );
		$min_limit     = (int) ( $limits['min'] ?? 1 );
		if ( ! empty( $limits['enforce'] ) ) {
			$this->assert_limit_bounds( $options, $min_limit, $max_limit );
		}
		$limit_value   = array_key_exists( 'limit', $options ) ? $options['limit'] : $default_limit;
		$limit  = min( $max_limit, max( $min_limit, (int) $limit_value ) );
		$cursor = $this->strict_cursor_offset( $items, $options['cursor'] ?? 0 );
		$page   = array_slice( $items, $cursor, $limit );
		$next   = $cursor + count( $page );
		$has_more = $next < count( $items );
		return array(
			'items'       => $page,
			'has_more' => $has_more,
			'next_cursor' => $has_more ? $this->strict_next_cursor( $items, $page, $next ) : null,
		);
	}

	private function strict_cursor_offset( $items, $cursor ) {
		$cursor = (string) $cursor;
		if ( '' === $cursor || ctype_digit( $cursor ) ) {
			return (int) $cursor;
		}
		foreach ( $items as $index => $item ) {
			if ( isset( $item['cursor'] ) && hash_equals( (string) $item['cursor'], $cursor ) ) {
				return $index + 1;
			}
		}

		return 0;
	}

	private function strict_next_cursor( $items, $page, $next ) {
		if ( ! empty( $page ) ) {
			$last = end( $page );
			if ( is_array( $last ) && isset( $last['cursor'] ) ) {
				return (string) $last['cursor'];
			}
		}

		return (string) $next;
	}

	private function assert_limit_bounds( $options, $min, $max ) {
		if ( ! array_key_exists( 'limit', $options ) ) {
			return;
		}
		$limit = $options['limit'];
		if ( is_array( $limit ) || ! preg_match( '/^-?\d+$/', (string) $limit ) ) {
			throw new ApiError( 'limit must be an integer', 400 );
		}
		$limit = (int) $limit;
		if ( $limit < $min ) {
			throw new ApiError( 'limit is below minimum ' . $min, 400 );
		}
		if ( $limit > $max ) {
			throw new ApiError( 'limit is above maximum ' . $max, 400 );
		}
	}

	private function files_response( $files, $ref, $options ) {
		$response = $this->strict_paginate(
			'files',
			$files,
			$options,
			array(
				'default' => 1000,
				'max'     => 5000,
				'min'     => 0,
				'enforce' => true,
			)
		);
		$response['entries'] = array_map(
			static function ( $entry ) {
				return array(
					'path' => $entry['path'],
					'type' => $entry['type'],
					'mode' => $entry['mode'],
				);
			},
			$response['files']
		);
		$response['paths']   = array_values(
			array_map(
				static function ( $entry ) {
					return $entry['path'];
				},
				array_filter(
					$response['entries'],
					static function ( $entry ) {
						return 'blob' === ( $entry['type'] ?? null );
					}
				)
			)
		);
		$response['ref'] = $ref;
		unset( $response['files'] );

		return $response;
	}

	private function read_metadata( $id, $allow_deleted = false ) {
		$path = $this->repo_path( $id ) . '/metadata.json';
		if ( ! file_exists( $path ) ) {
			throw new ApiError( 'repository not found', 404 );
		}

		$metadata = json_decode( file_get_contents( $path ), true );
		if ( ! $allow_deleted && ( $metadata['deleted'] ?? false ) ) {
			throw new ApiError( 'repository not found', 404 );
		}

		return $metadata;
	}

	private function write_metadata( $id, $metadata ) {
		file_put_contents( $this->repo_path( $id ) . '/metadata.json', json_encode( $metadata, JSON_PRETTY_PRINT ) );
	}

	private function repo_path( $id ) {
		return $this->root . '/repos/' . $this->safe_id( $id );
	}

	private function safe_id( $id ) {
		return str_replace( array( '/', '\\', '..' ), array( '__', '__', '_' ), trim( $id ) );
	}

	private function ensure_dir( $path ) {
		if ( ! is_dir( $path ) ) {
			mkdir( $path, 0755, true );
		}
	}
}
