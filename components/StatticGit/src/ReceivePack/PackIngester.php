<?php
declare( strict_types = 1 );

namespace Stattic\Git\ReceivePack;

use RuntimeException;
use Stattic\Git\Repository;
use WordPress\ByteStream\MemoryPipe;
use WordPress\Git\Protocol\Parser\GitProtocolDecoder;

final class PackIngester {
	public function __construct(
		private readonly Repository $repository
	) {}

	/** @return array<string, string> New loose objects indexed by oid. */
	public function ingest( string $receivePackBytes ): array {
		$before = $this->looseObjects();
		try {
			$decoder = new GitProtocolDecoder(
				new MemoryPipe( $receivePackBytes ),
				[ 'write_to_repository' => $this->repository->upstream() ]
			);

			while ( $decoder->next_token() ) {
			}
		} catch ( \Throwable $error ) {
			try {
				$this->rollback( array_diff_key( $this->looseObjects(), $before ) );
			} catch ( \Throwable ) {
			}
			throw $error;
		}

		return array_diff_key( $this->looseObjects(), $before );
	}

	/** @param ReceiveCommand[] $commands */
	public function assertNewObjectsAvailable( array $commands ): void {
		foreach ( $commands as $command ) {
			if ( ! $command instanceof ReceiveCommand || $command->newOid === '0000000000000000000000000000000000000000' ) {
				continue;
			}
			if ( ! $this->repository->upstream()->has_object( $command->newOid ) ) {
				throw new RuntimeException( 'git_receive_new_object_missing:' . $command->ref . ':' . $command->newOid );
			}
		}
	}

	/** @param array<string, string> $objects */
	public function rollback( array $objects ): void {
		foreach ( $objects as $oid => $path ) {
			if ( ! $this->isOid( $oid ) || $this->pathForOid( $oid ) !== $path || ! is_file( $path ) ) {
				continue;
			}
			if ( ! unlink( $path ) ) {
				throw new RuntimeException( 'git_receive_object_rollback_failed:' . $oid );
			}
			$directory = dirname( $path );
			@rmdir( $directory );
		}
	}

	/** @return array<string, string> */
	private function looseObjects(): array {
		$objectsRoot = $this->repository->path() . '/objects';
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

	private function pathForOid( string $oid ): string {
		return $this->repository->path() . '/objects/' . substr( $oid, 0, 2 ) . '/' . substr( $oid, 2 );
	}

	private function isOid( string $oid ): bool {
		return preg_match( '/^[a-f0-9]{40}$/', $oid ) === 1;
	}
}
