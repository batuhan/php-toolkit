<?php
declare( strict_types = 1 );

namespace Stattic\Git\Refs;

use RuntimeException;

final class FileRefStore {
	public const NULL_OID = '0000000000000000000000000000000000000000';

	public function __construct(
		private readonly string $gitDirectory
	) {}

	public function read( string $ref ): string {
		RefName::assertValid( $ref );
		$path = $this->pathForRef( $ref );
		if ( ! is_file( $path ) ) {
			return self::NULL_OID;
		}

		$oid = trim( (string) file_get_contents( $path ) );
		return $this->isOid( $oid ) ? $oid : self::NULL_OID;
	}

	public function list( string $prefix = 'refs/' ): array {
		if ( ! str_starts_with( $prefix, 'refs/' ) || str_contains( $prefix, '..' ) || str_contains( $prefix, '\\' ) ) {
			throw new RuntimeException( 'git_ref_invalid_list_prefix:' . $prefix );
		}
		$root = $this->gitDirectory . '/' . trim( $prefix, '/' );
		if ( ! is_dir( $root ) ) {
			return [];
		}

		$refs = [];
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$ref = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $this->gitDirectory ) + 1 ) );
			RefName::assertValid( $ref );
			$refs[ $ref ] = $this->read( $ref );
		}
		ksort( $refs, SORT_STRING );
		return $refs;
	}

	public function transaction( array $updates ): RefTransaction {
		return new RefTransaction( $this, $updates );
	}

	public function applyTransaction( array $updates ): void {
		$locks = [];
		$committed = [];
		try {
			foreach ( $updates as $update ) {
				if ( ! $update instanceof RefUpdate ) {
					throw new RuntimeException( 'git_ref_invalid_update' );
				}
				$current = $this->read( $update->ref );
				if ( $current !== $update->oldOid ) {
					throw new RuntimeException( 'git_ref_old_oid_mismatch:' . $update->ref );
				}
				$lockPath = $this->pathForRef( $update->ref ) . '.lock';
				$directory = dirname( $lockPath );
				if ( ! is_dir( $directory ) && ! mkdir( $directory, 0775, true ) && ! is_dir( $directory ) ) {
					throw new RuntimeException( 'git_ref_directory_create_failed:' . $directory );
				}
				$handle = fopen( $lockPath, 'x' );
				if ( $handle === false ) {
					throw new RuntimeException( 'git_ref_lock_failed:' . $update->ref );
				}
				$locks[] = [ $update, $handle, $lockPath ];
				if ( $update->newOid !== self::NULL_OID ) {
					fwrite( $handle, $update->newOid . "\n" );
					fflush( $handle );
					if ( function_exists( 'fsync' ) ) {
						@fsync( $handle );
					}
				}
			}

			foreach ( $locks as [ $update, $handle, $lockPath ] ) {
				fclose( $handle );
				$target = $this->pathForRef( $update->ref );
				if ( $update->newOid === self::NULL_OID ) {
					if ( is_file( $target ) && ! @unlink( $target ) ) {
						throw new RuntimeException( 'git_ref_delete_failed:' . $update->ref );
					}
					if ( ! @unlink( $lockPath ) && is_file( $lockPath ) ) {
						throw new RuntimeException( 'git_ref_lock_cleanup_failed:' . $update->ref );
					}
					$committed[] = $update;
					continue;
				}
				if ( ! rename( $lockPath, $target ) ) {
					throw new RuntimeException( 'git_ref_commit_failed:' . $update->ref );
				}
				$committed[] = $update;
			}
		} catch ( \Throwable $error ) {
			foreach ( array_reverse( $committed ) as $update ) {
				$this->restoreRef( $update );
			}
			foreach ( $locks as [ $_update, $handle, $lockPath ] ) {
				if ( is_resource( $handle ) ) {
					fclose( $handle );
				}
				@unlink( $lockPath );
			}
			throw $error;
		}
	}

	private function pathForRef( string $ref ): string {
		RefName::assertValid( $ref );
		return $this->gitDirectory . '/' . $ref;
	}

	private function restoreRef( RefUpdate $update ): void {
		$target = $this->pathForRef( $update->ref );
		if ( $update->oldOid === self::NULL_OID ) {
			@unlink( $target );
			return;
		}

		$directory = dirname( $target );
		if ( ! is_dir( $directory ) && ! mkdir( $directory, 0775, true ) && ! is_dir( $directory ) ) {
			return;
		}
		@file_put_contents( $target, $update->oldOid . "\n", LOCK_EX );
	}

	private function isOid( string $oid ): bool {
		return preg_match( '/^[a-f0-9]{40}$/', $oid ) === 1;
	}
}
