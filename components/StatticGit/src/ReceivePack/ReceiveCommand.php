<?php
declare( strict_types = 1 );

namespace Stattic\Git\ReceivePack;

use RuntimeException;
use Stattic\Git\Refs\RefUpdate;

final class ReceiveCommand {
	private const SUPPORTED_CAPABILITIES = [
		'atomic' => true,
		'delete-refs' => true,
		'object-format=sha1' => true,
		'ofs-delta' => true,
		'push-options' => true,
		'quiet' => true,
		'report-status' => true,
		'report-status-v2' => true,
		'side-band-64k' => true,
	];

	public function __construct(
		public readonly string $oldOid,
		public readonly string $newOid,
		public readonly string $ref,
		public readonly array $capabilities = []
	) {}

	public static function parse( string $line ): self {
		$line = rtrim( $line, "\n" );
		[ $command, $capabilityBytes ] = array_pad( explode( "\0", $line, 2 ), 2, '' );
		$parts = preg_split( '/\s+/', trim( $command ) );
		if ( ! is_array( $parts ) || count( $parts ) !== 3 ) {
			throw new RuntimeException( 'git_receive_command_invalid' );
		}

		return new self(
			oldOid: self::assertOid( $parts[0] ),
			newOid: self::assertOid( $parts[1] ),
			ref: $parts[2],
			capabilities: self::parseCapabilities( $capabilityBytes )
		);
	}

	public function toRefUpdate(): RefUpdate {
		return new RefUpdate( $this->ref, $this->oldOid, $this->newOid );
	}

	private static function assertOid( string $oid ): string {
		if ( preg_match( '/^[a-f0-9]{40}$/', $oid ) !== 1 ) {
			throw new RuntimeException( 'git_receive_command_invalid_oid:' . $oid );
		}
		return $oid;
	}

	/** @return string[] */
	private static function parseCapabilities( string $capabilityBytes ): array {
		if ( $capabilityBytes === '' ) {
			return [];
		}

		$capabilities = preg_split( '/\s+/', trim( $capabilityBytes ) ) ?: [];
		foreach ( $capabilities as $capability ) {
			if ( $capability === '' ) {
				continue;
			}
			if ( isset( self::SUPPORTED_CAPABILITIES[ $capability ] ) ) {
				continue;
			}
			if ( str_starts_with( $capability, 'agent=' ) || str_starts_with( $capability, 'session-id=' ) ) {
				continue;
			}
			if ( str_starts_with( $capability, 'object-format=' ) ) {
				throw new RuntimeException( 'git_receive_pack_unsupported_object_format:' . substr( $capability, strlen( 'object-format=' ) ) );
			}

			throw new RuntimeException( 'git_receive_pack_unsupported_capability:' . $capability );
		}

		return array_values( array_filter( $capabilities, static fn ( string $capability ): bool => $capability !== '' ) );
	}
}
