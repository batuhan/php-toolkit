<?php
declare( strict_types = 1 );

namespace Stattic\Git\Protocol;

use RuntimeException;

final class PktLine {
	public static function encode( string $payload ): string {
		$length = strlen( $payload ) + 4;
		if ( $length > 0xffff ) {
			throw new RuntimeException( 'git_pkt_line_too_long' );
		}

		return sprintf( '%04x', $length ) . $payload;
	}

	public static function flush(): string {
		return '0000';
	}

	/** @return string[] */
	public static function decodeAll( string $bytes ): array {
		$offset = 0;
		$packets = [];
		while ( $offset < strlen( $bytes ) ) {
			$header = substr( $bytes, $offset, 4 );
			if ( strlen( $header ) < 4 || preg_match( '/^[0-9a-f]{4}$/', $header ) !== 1 ) {
				throw new RuntimeException( 'git_pkt_line_invalid_header' );
			}
			$offset += 4;
			if ( $header === '0000' ) {
				$packets[] = '';
				continue;
			}
			$length = hexdec( $header );
			if ( $length < 4 ) {
				throw new RuntimeException( 'git_pkt_line_invalid_length' );
			}
			$payloadLength = $length - 4;
			$payload = substr( $bytes, $offset, $payloadLength );
			if ( strlen( $payload ) !== $payloadLength ) {
				throw new RuntimeException( 'git_pkt_line_truncated' );
			}
			$packets[] = $payload;
			$offset += $payloadLength;
		}

		return $packets;
	}
}
