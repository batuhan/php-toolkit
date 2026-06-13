<?php
declare( strict_types = 1 );

namespace Stattic\Git\Object;

use RuntimeException;
use Stattic\Git\Repository;
use WordPress\Git\Model\TreeEntry;

final class TreeMaterializer {
	public function __construct(
		private readonly Repository $repository
	) {}

	public function materializeCommit( string $commitOid, string $targetDirectory ): void {
		$commitOid = ( new CommitResolver( $this->repository ) )->resolveCommit( $commitOid );
		if ( is_dir( $targetDirectory ) ) {
			throw new RuntimeException( 'git_materialize_target_exists:' . $targetDirectory );
		}
		if ( ! mkdir( $targetDirectory, 0775, true ) && ! is_dir( $targetDirectory ) ) {
			throw new RuntimeException( 'git_materialize_target_create_failed:' . $targetDirectory );
		}

		$commit = $this->repository->upstream()->read_object( $commitOid )->as_commit();
		if ( ! is_string( $commit->tree ) || $commit->tree === '' ) {
			throw new RuntimeException( 'git_materialize_commit_tree_missing:' . $commitOid );
		}

		$this->materializeTree( $commit->tree, $targetDirectory, '' );
	}

	private function materializeTree( string $treeOid, string $targetDirectory, string $relativeRoot ): void {
		$tree = $this->repository->upstream()->read_object( $treeOid )->as_tree();
		foreach ( $tree->entries as $entry ) {
			if ( ! $entry instanceof TreeEntry ) {
				throw new RuntimeException( 'git_materialize_invalid_tree_entry:' . $relativeRoot );
			}
			$name = (string) $entry->name;
			$this->assertPathSegment( $name );
			$relativePath = $relativeRoot === '' ? $name : $relativeRoot . '/' . $name;
			$target = $targetDirectory . '/' . $relativePath;

			if ( $entry->get_mode_bucket() === TreeEntry::FILE_MODE_DIRECTORY ) {
				if ( ! mkdir( $target, 0775, true ) && ! is_dir( $target ) ) {
					throw new RuntimeException( 'git_materialize_directory_create_failed:' . $relativePath );
				}
				$this->materializeTree( (string) $entry->hash, $targetDirectory, $relativePath );
				continue;
			}

			if ( $entry->get_mode_bucket() === TreeEntry::FILE_MODE_SYMBOLIC_LINK ) {
				throw new RuntimeException( 'git_materialize_symlink_rejected:' . $relativePath );
			}
			if ( $entry->get_mode_bucket() === TreeEntry::FILE_MODE_COMMIT ) {
				throw new RuntimeException( 'git_materialize_submodule_rejected:' . $relativePath );
			}
			if ( ! $entry->is_file() ) {
				throw new RuntimeException( 'git_materialize_entry_rejected:' . $relativePath );
			}

			$directory = dirname( $target );
			if ( ! is_dir( $directory ) && ! mkdir( $directory, 0775, true ) && ! is_dir( $directory ) ) {
				throw new RuntimeException( 'git_materialize_file_directory_create_failed:' . $relativePath );
			}
			$bytes = $this->repository->upstream()->read_object( (string) $entry->hash )->consume_all();
			if ( file_put_contents( $target, $bytes, LOCK_EX ) === false ) {
				throw new RuntimeException( 'git_materialize_file_write_failed:' . $relativePath );
			}
			if ( $entry->get_mode_bucket() === TreeEntry::FILE_MODE_REGULAR_EXECUTABLE ) {
				@chmod( $target, 0775 );
			}
		}
	}

	private function assertPathSegment( string $segment ): void {
		if ( $segment === '' || $segment === '.' || $segment === '..' || str_contains( $segment, '/' ) || str_contains( $segment, '\\' ) || str_contains( $segment, "\0" ) ) {
			throw new RuntimeException( 'git_materialize_invalid_path_segment:' . $segment );
		}
	}
}
