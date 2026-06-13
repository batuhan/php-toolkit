<?php
declare( strict_types = 1 );

namespace Stattic\Git\UploadPack;

use Stattic\Git\Protocol\PktLine;
use Stattic\Git\Repository;
use WordPress\Git\GitEndpoint;
use WordPress\Git\Protocol\GitProtocolEncoderPipe;

final class UploadPackResponder {
	public function __construct(
		private readonly Repository $repository
	) {}

	public function advertiseV2(): string {
		return PktLine::encode( "version 2\n" )
			. PktLine::encode( "agent=stattic-php-git\n" )
			. PktLine::encode( "ls-refs=unborn\n" )
			. PktLine::encode( "fetch=shallow wait-for-done filter\n" )
			. PktLine::encode( "server-option\n" )
			. PktLine::encode( "object-format=sha1\n" )
			. PktLine::flush();
	}

	public function advertiseV0( array $refs ): string {
		$body = PktLine::encode( "# service=git-upload-pack\n" ) . PktLine::flush();
		$first = true;
		foreach ( $refs as $ref => $oid ) {
			$body .= PktLine::encode(
				$oid . ' ' . $ref . ( $first ? "\0multi_ack thin-pack side-band side-band-64k ofs-delta agent=stattic-php-git" : '' ) . "\n"
			);
			$first = false;
		}

		return $body . PktLine::flush();
	}

	public function handleV2Request( string $requestBytes ): string {
		$endpoint = new GitEndpoint( $this->repository->upstream() );
		$parsed = $endpoint->parse_message( $requestBytes );
		$response = new GitProtocolEncoderPipe();
		switch ( $parsed['capabilities']['command'] ?? null ) {
			case 'ls-refs':
				$endpoint->handle_ls_refs_request( $requestBytes, $response );
				break;
			case 'fetch':
				$endpoint->handle_fetch_request( $requestBytes, $response );
				break;
			default:
				$response->append_packet_line( "ERR unsupported upload-pack command\n" );
		}
		$response->close_writing();

		return $response->consume_all();
	}
}
