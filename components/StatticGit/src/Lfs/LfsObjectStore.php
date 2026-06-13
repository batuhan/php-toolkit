<?php
declare( strict_types = 1 );

namespace Stattic\Git\Lfs;

use RuntimeException;

final class LfsObjectStore {
	public function __construct(
		private readonly string $root,
		private readonly string $hrefBase
	) {}

	public function pathForOid( string $oid ): string {
		$this->assertOid( $oid );
		return rtrim( $this->root, '/' ) . '/' . substr( $oid, 0, 2 ) . '/' . $oid;
	}

	public function has( string $oid ): bool {
		return is_file( $this->pathForOid( $oid ) );
	}

	public function put( string $oid, string $sourcePath ): void {
		$target = $this->pathForOid( $oid );
		$directory = dirname( $target );
		if ( ! is_dir( $directory ) && ! mkdir( $directory, 0775, true ) && ! is_dir( $directory ) ) {
			throw new RuntimeException( 'git_lfs_directory_create_failed:' . $directory );
		}

		if ( is_file( $target ) ) {
			return;
		}
		if ( ! copy( $sourcePath, $target ) ) {
			throw new RuntimeException( 'git_lfs_object_write_failed:' . $oid );
		}
	}

	public function batch( array $request ): array {
		$operation = (string) ( $request['operation'] ?? 'download' );
		$objects = [];

		foreach ( $request['objects'] ?? [] as $object ) {
			if ( ! is_array( $object ) ) {
				continue;
			}
			$oid = (string) ( $object['oid'] ?? '' );
			$size = (int) ( $object['size'] ?? 0 );
			$this->assertOid( $oid );

			$entry = [
				'oid' => $oid,
				'size' => $size,
			];
			if ( $operation === 'download' ) {
				if ( $this->has( $oid ) ) {
					$entry['actions'] = [
						'download' => [
							'href' => $this->hrefForOid( $oid ),
						],
					];
				} else {
					$entry['error'] = [
						'code' => 404,
						'message' => 'Object does not exist.',
					];
				}
			} elseif ( $operation === 'upload' ) {
				if ( ! $this->has( $oid ) ) {
					$entry['actions'] = [
						'upload' => [
							'href' => $this->hrefForOid( $oid ),
						],
					];
				}
			} else {
				$entry['error'] = [
					'code' => 400,
					'message' => 'Unsupported LFS operation.',
				];
			}

			$objects[] = $entry;
		}

		return [
			'transfer' => 'basic',
			'objects' => $objects,
		];
	}

	private function hrefForOid( string $oid ): string {
		return rtrim( $this->hrefBase, '/' ) . '/objects/' . $oid;
	}

	private function assertOid( string $oid ): void {
		if ( preg_match( '/^[a-f0-9]{64}$/', $oid ) !== 1 ) {
			throw new RuntimeException( 'git_lfs_invalid_oid:' . $oid );
		}
	}
}
