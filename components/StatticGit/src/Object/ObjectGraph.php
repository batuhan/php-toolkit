<?php
declare( strict_types = 1 );

namespace Stattic\Git\Object;

use RuntimeException;
use Stattic\Git\Repository;
use WordPress\Git\Model\TreeEntry;

final class ObjectGraph {
	public function __construct(
		private readonly Repository $repository
	) {}

	/** @param array<int, string> $roots */
	public function reachableFrom( array $roots ): array {
		$reachable = [];
		$stack = [];
		foreach ( $roots as $root ) {
			if ( is_string( $root ) && $this->isOid( $root ) ) {
				$stack[] = $root;
			}
		}

		while ( $stack !== [] ) {
			$oid = array_pop( $stack );
			if ( isset( $reachable[ $oid ] ) ) {
				continue;
			}
			if ( ! $this->repository->upstream()->has_object( $oid ) ) {
				continue;
			}
			$reachable[ $oid ] = true;

			$object = $this->repository->upstream()->read_object( $oid );
			$type = $object->get_object_type_name();
			if ( $type === 'commit' ) {
				$commit = $object->as_commit();
				if ( is_string( $commit->tree ) && $this->isOid( $commit->tree ) ) {
					$stack[] = $commit->tree;
				}
				foreach ( $commit->parents as $parent ) {
					if ( is_string( $parent ) && $this->isOid( $parent ) ) {
						$stack[] = $parent;
					}
				}
				continue;
			}
			if ( $type === 'tree' ) {
				$tree = $object->as_tree();
				foreach ( $tree->entries as $entry ) {
					if ( $entry instanceof TreeEntry && is_string( $entry->hash ) && $this->isOid( $entry->hash ) ) {
						$stack[] = $entry->hash;
					}
				}
				continue;
			}
			if ( $type === 'tag' ) {
				$target = $this->tagTarget( $object->consume_all() );
				if ( $target !== null ) {
					$stack[] = $target;
				}
				continue;
			}
			if ( $type !== 'blob' ) {
				throw new RuntimeException( 'git_object_graph_unknown_type:' . $type . ':' . $oid );
			}
		}

		ksort( $reachable, SORT_STRING );
		return $reachable;
	}

	public function looseObjects( string $gitDirectory ): array {
		$objectsRoot = rtrim( $gitDirectory, '/' ) . '/objects';
		if ( ! is_dir( $objectsRoot ) ) {
			return [];
		}
		$objects = [];
		foreach ( glob( $objectsRoot . '/[0-9a-f][0-9a-f]/[0-9a-f]*' ) ?: [] as $path ) {
			if ( ! is_file( $path ) ) {
				continue;
			}
			$oid = basename( dirname( $path ) ) . basename( $path );
			if ( $this->isOid( $oid ) ) {
				$objects[ $oid ] = $path;
			}
		}
		ksort( $objects, SORT_STRING );

		return $objects;
	}

	private function isOid( string $oid ): bool {
		return preg_match( '/^[a-f0-9]{40}$/', $oid ) === 1;
	}

	private function tagTarget( string $bytes ): ?string {
		foreach ( preg_split( "/\n/", $bytes ) ?: [] as $line ) {
			if ( $line === '' ) {
				break;
			}
			if ( str_starts_with( $line, 'object ' ) ) {
				$target = substr( $line, strlen( 'object ' ) );
				return $this->isOid( $target ) ? $target : null;
			}
		}

		return null;
	}
}
