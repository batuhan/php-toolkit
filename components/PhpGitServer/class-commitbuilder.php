<?php

namespace WordPress\PhpGitServer;

class CommitBuilder {
	private $client;
	private $repo_id;
	private $options;
	private $files = array();
	private $deletes = array();

	public function __construct( Client $client, $repo_id, $options ) {
		$this->client  = $client;
		$this->repo_id = $repo_id;
		$this->options = $options;
	}

	public function add_file_from_string( $path, $content ) {
		$this->files[] = array(
			'path'      => $path,
			'content'   => $content,
			'operation' => 'write',
		);

		return $this;
	}

	public function addFileFromString( $path, $content ) {
		return $this->add_file_from_string( $path, $content );
	}

	public function delete_file( $path ) {
		$this->deletes[] = $path;

		return $this;
	}

	public function deleteFile( $path ) {
		return $this->delete_file( $path );
	}

	public function send() {
		return $this->client->request_repo(
			$this->repo_id,
			'POST',
			'/commits',
			array_merge(
				$this->options,
				array(
					'files'   => $this->files,
					'deletes' => $this->deletes,
				)
			),
			array( 'git:write', 'git:read' )
		);
	}
}
