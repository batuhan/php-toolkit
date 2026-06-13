<?php
declare( strict_types = 1 );

namespace Stattic\Git\Object;

use RuntimeException;

final class Quarantine {
	public function __construct(
		private readonly string $path
	) {}

	public static function create( string $root ): self {
		$path = rtrim( $root, '/' ) . '/quarantine-' . bin2hex( random_bytes( 8 ) );
		if ( ! mkdir( $path, 0775, true ) && ! is_dir( $path ) ) {
			throw new RuntimeException( 'git_quarantine_create_failed:' . $path );
		}
		return new self( $path );
	}

	public function path(): string {
		return $this->path;
	}

	public function promoteTo( string $objectsDirectory ): void {
		$this->promoteDirectoryTo( $this->path, $objectsDirectory );
	}

	public function promoteObjectsTo( string $objectsDirectory ): void {
		$objectRoot = $this->path . '/objects';
		if ( ! is_dir( $objectRoot ) ) {
			$this->remove();
			return;
		}
		$this->promoteDirectoryTo( $objectRoot, $objectsDirectory );
	}

	private function promoteDirectoryTo( string $sourceDirectory, string $objectsDirectory ): void {
		if ( ! is_dir( $objectsDirectory ) && ! mkdir( $objectsDirectory, 0775, true ) && ! is_dir( $objectsDirectory ) ) {
			throw new RuntimeException( 'git_objects_directory_create_failed:' . $objectsDirectory );
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $sourceDirectory, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			$relative = substr( $item->getPathname(), strlen( $sourceDirectory ) + 1 );
			$target = $objectsDirectory . '/' . $relative;
			if ( $item->isDir() ) {
				if ( ! is_dir( $target ) && ! mkdir( $target, 0775, true ) && ! is_dir( $target ) ) {
					throw new RuntimeException( 'git_quarantine_promote_directory_failed:' . $target );
				}
				continue;
			}
			$directory = dirname( $target );
			if ( ! is_dir( $directory ) && ! mkdir( $directory, 0775, true ) && ! is_dir( $directory ) ) {
				throw new RuntimeException( 'git_quarantine_promote_parent_failed:' . $directory );
			}
			if ( ! is_file( $target ) && ! rename( $item->getPathname(), $target ) ) {
				throw new RuntimeException( 'git_quarantine_promote_file_failed:' . $relative );
			}
		}
		$this->remove();
	}

	public function remove(): void {
		if ( ! is_dir( $this->path ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->path, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $this->path );
	}
}
