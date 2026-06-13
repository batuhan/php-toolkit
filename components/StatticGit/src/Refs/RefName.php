<?php
declare( strict_types = 1 );

namespace Stattic\Git\Refs;

use InvalidArgumentException;

final class RefName {
	public static function assertValid( string $ref ): void {
		if ( $ref === 'HEAD' ) {
			return;
		}
		if ( ! str_starts_with( $ref, 'refs/' ) ) {
			throw new InvalidArgumentException( 'git_ref_must_start_with_refs:' . $ref );
		}
		if ( str_contains( $ref, '\\' ) || str_contains( $ref, "\0" ) || preg_match( '/[\x00-\x20\x7F]/', $ref ) ) {
			throw new InvalidArgumentException( 'git_ref_invalid_character:' . $ref );
		}
		if ( str_contains( $ref, '..' ) || str_contains( $ref, '//' ) || str_ends_with( $ref, '/' ) || str_ends_with( $ref, '.' ) ) {
			throw new InvalidArgumentException( 'git_ref_invalid_path:' . $ref );
		}

		foreach ( explode( '/', $ref ) as $segment ) {
			if ( $segment === '' || $segment === '.' || $segment === '..' || str_ends_with( $segment, '.lock' ) ) {
				throw new InvalidArgumentException( 'git_ref_invalid_segment:' . $ref );
			}
		}
	}
}
