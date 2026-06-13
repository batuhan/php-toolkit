<?php
declare( strict_types = 1 );

namespace Stattic\Git\Object;

use WordPress\ByteStream\ReadStream\ByteReadStream;
use WordPress\ByteStream\WriteStream\ByteWriteStream;
use WordPress\Filesystem\Filesystem;

final class OverlayObjectFilesystem implements Filesystem {
	public function __construct(
		private readonly Filesystem $writable,
		private readonly Filesystem $fallback
	) {}

	public function ls( $dir = '/' ) {
		$items = [];
		if ( $this->fallback->is_dir( $dir ) ) {
			$items = array_merge( $items, $this->fallback->ls( $dir ) );
		}
		if ( $this->writable->is_dir( $dir ) ) {
			$items = array_merge( $items, $this->writable->ls( $dir ) );
		}

		return array_values( array_unique( $items ) );
	}

	public function is_dir( $path ) {
		return $this->writable->is_dir( $path ) || $this->fallback->is_dir( $path );
	}

	public function is_file( $path ) {
		return $this->writable->is_file( $path ) || $this->fallback->is_file( $path );
	}

	public function exists( $path ) {
		return $this->writable->exists( $path ) || $this->fallback->exists( $path );
	}

	public function mkdir( $path, $options = array() ) {
		return $this->writable->mkdir( $path, $options );
	}

	public function rm( $path ) {
		return $this->writable->rm( $path );
	}

	public function rmdir( $path, $options = array() ) {
		return $this->writable->rmdir( $path, $options );
	}

	public function open_read_stream( $path ): ByteReadStream {
		return $this->writable->is_file( $path )
			? $this->writable->open_read_stream( $path )
			: $this->fallback->open_read_stream( $path );
	}

	public function open_write_stream( $path ): ByteWriteStream {
		return $this->writable->open_write_stream( $path );
	}

	public function put_contents( $path, $data, $options = array() ) {
		return $this->writable->put_contents( $path, $data, $options );
	}

	public function copy( $from_path, $to_path, $options = array() ) {
		return $this->writable->copy( $from_path, $to_path, $options );
	}

	public function rename( $from_path, $to_path, $options = array() ) {
		return $this->writable->rename( $from_path, $to_path, $options );
	}

	public function get_contents( $path ) {
		return $this->writable->is_file( $path )
			? $this->writable->get_contents( $path )
			: $this->fallback->get_contents( $path );
	}

	public function get_meta(): array {
		return [
			'writable' => $this->writable->get_meta(),
			'fallback' => $this->fallback->get_meta(),
		];
	}
}
