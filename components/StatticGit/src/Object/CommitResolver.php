<?php
declare( strict_types = 1 );

namespace Stattic\Git\Object;

use RuntimeException;
use Stattic\Git\Repository;

final class CommitResolver {
	public function __construct(
		private readonly Repository $repository
	) {}

	public function resolveCommit( string $oid ): string {
		$this->assertOid( $oid );
		$seen = [];
		$current = $oid;

		for ( $depth = 0; $depth < 8; $depth++ ) {
			if ( isset( $seen[ $current ] ) ) {
				throw new RuntimeException( 'git_commit_resolve_cycle:' . $oid );
			}
			$seen[ $current ] = true;

			$object = $this->repository->upstream()->read_object( $current );
			$type = $object->get_object_type_name();
			if ( $type === 'commit' ) {
				return $current;
			}
			if ( $type !== 'tag' ) {
				throw new RuntimeException( 'git_commit_resolve_not_commit:' . $oid . ':' . $type );
			}

			$current = $this->tagTarget( $object->consume_all(), $current );
		}

		throw new RuntimeException( 'git_commit_resolve_too_deep:' . $oid );
	}

	private function tagTarget( string $bytes, string $oid ): string {
		$target = null;
		$type = null;
		foreach ( preg_split( "/\n/", $bytes ) ?: [] as $line ) {
			if ( $line === '' ) {
				break;
			}
			if ( str_starts_with( $line, 'object ' ) ) {
				$target = substr( $line, strlen( 'object ' ) );
				continue;
			}
			if ( str_starts_with( $line, 'type ' ) ) {
				$type = substr( $line, strlen( 'type ' ) );
			}
		}

		if ( ! is_string( $target ) || ! is_string( $type ) || ! in_array( $type, [ 'commit', 'tag' ], true ) ) {
			throw new RuntimeException( 'git_tag_target_invalid:' . $oid );
		}
		$this->assertOid( $target );

		return $target;
	}

	private function assertOid( string $oid ): void {
		if ( preg_match( '/^[a-f0-9]{40}$/', $oid ) !== 1 ) {
			throw new RuntimeException( 'git_commit_resolve_invalid_oid:' . $oid );
		}
	}
}
