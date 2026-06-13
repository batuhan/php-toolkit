<?php
declare( strict_types = 1 );

namespace Stattic\Git\ReceivePack;

use RuntimeException;

final class ReceivePackRequest {
	public function parse( string $requestBytes ): ReceivePackPayload {
		$offset = 0;
		$commands = [];

		while ( $offset < strlen( $requestBytes ) ) {
			$header = substr( $requestBytes, $offset, 4 );
			if ( strlen( $header ) < 4 || preg_match( '/^[0-9a-f]{4}$/', $header ) !== 1 ) {
				throw new RuntimeException( 'git_receive_pack_invalid_packet_header' );
			}
			$offset += 4;
			if ( $header === '0000' ) {
				return new ReceivePackPayload( $commands, substr( $requestBytes, $offset ) );
			}

			$length = hexdec( $header );
			if ( $length < 4 ) {
				throw new RuntimeException( 'git_receive_pack_invalid_packet_length' );
			}
			$payloadLength = $length - 4;
			$payload = substr( $requestBytes, $offset, $payloadLength );
			if ( strlen( $payload ) !== $payloadLength ) {
				throw new RuntimeException( 'git_receive_pack_truncated_packet' );
			}
			$commands[] = ReceiveCommand::parse( $payload );
			$offset += $payloadLength;
		}

		return new ReceivePackPayload( $commands, '' );
	}

	/** @return ReceiveCommand[] */
	public function parseCommands( string $requestBytes ): array {
		return $this->parse( $requestBytes )->commands;
	}
}
