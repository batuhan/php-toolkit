<?php
declare( strict_types = 1 );

namespace Stattic\Git;

use Stattic\Git\Refs\FileRefStore;
use WordPress\Filesystem\Filesystem;
use WordPress\Filesystem\LocalFilesystem;
use WordPress\Git\GitRepository;

final class Repository {
	private GitRepository $repository;
	private FileRefStore $refs;
	private string $path;

	public function __construct( string $path, ?Filesystem $objectStorageFilesystem = null ) {
		$path = rtrim( $path, '/' );
		$this->path = $path;
		$options = $objectStorageFilesystem === null ? [] : [ 'object_storage_filesystem' => $objectStorageFilesystem ];
		$this->repository = new GitRepository( LocalFilesystem::create( $path ), $options );
		$this->refs = new FileRefStore( $path );
	}

	public function path(): string {
		return $this->path;
	}

	public function upstream(): GitRepository {
		return $this->repository;
	}

	public function refs(): FileRefStore {
		return $this->refs;
	}
}
