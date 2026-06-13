<?php

namespace WordPress\PhpGitServer;

class RemoteRepository {
	private $client;
	public $id;
	public $defaultBranch;
	public $default_branch;

	public function __construct( Client $client, $data ) {
		$this->client         = $client;
		$this->id             = $data['id'];
		$this->defaultBranch  = $data['defaultBranch'] ?? $data['default_branch'] ?? 'main';
		$this->default_branch = $this->defaultBranch;
	}

	public function get_remote_url( $options = array() ) {
		return $this->client->remote_url(
			$this->id,
			$options['permissions'] ?? array( 'git:read', 'git:write' ),
			$options['ttl'] ?? 31536000
		);
	}

	public function create_commit( $options ) {
		return new CommitBuilder( $this->client, $this->id, $options );
	}

	public function create_commit_from_diff( $options ) {
		return $this->client->request_repo( $this->id, 'POST', '/commits/diff', $options, array( 'git:write', 'git:read' ) );
	}

	public function list_branches( $options = array() ) {
		return $this->client->request_repo( $this->id, 'GET', '/branches' . $this->query( $options ) );
	}

	public function create_branch( $options ) {
		return $this->client->request_repo( $this->id, 'POST', '/branches', $options, array( 'git:write', 'git:read' ) );
	}

	public function delete_branch( $name ) {
		return $this->client->request_repo( $this->id, 'DELETE', '/branches/' . rawurlencode( $name ), null, array( 'git:write' ) );
	}

	public function merge( $options ) {
		return $this->client->request_repo( $this->id, 'POST', '/branches/' . rawurlencode( $options['sourceBranch'] ?? $options['source'] ) . '/merge', $options, array( 'git:write', 'git:read' ) );
	}

	public function list_commits( $options = array() ) {
		return $this->client->request_repo( $this->id, 'GET', '/commits' . $this->query( $options ) );
	}

	public function get_commit( $ref ) {
		return $this->client->request_repo( $this->id, 'GET', '/commits/' . rawurlencode( $ref ) );
	}

	public function list_files( $options = array() ) {
		return $this->client->request_repo( $this->id, 'GET', '/files' . $this->query( $options ) );
	}

	public function get_file_stream( $path, $options = array() ) {
		return $this->client->request_repo( $this->id, 'GET', '/files' . $this->query( array_merge( $options, array( 'path' => $path ) ) ) );
	}

	public function grep( $pattern, $options = array() ) {
		return $this->client->request_repo( $this->id, 'GET', '/grep' . $this->query( array_merge( $options, array( 'pattern' => $pattern ) ) ) );
	}

	public function create_tag( $options ) {
		return $this->client->request_repo( $this->id, 'POST', '/tags', $options, array( 'git:write', 'git:read' ) );
	}

	public function list_tags( $options = array() ) {
		return $this->client->request_repo( $this->id, 'GET', '/tags' . $this->query( $options ) );
	}

	public function delete_tag( $name ) {
		return $this->client->request_repo( $this->id, 'DELETE', '/tags/' . rawurlencode( $name ), null, array( 'git:write' ) );
	}

	public function get_note( $sha ) {
		return $this->client->request_repo( $this->id, 'GET', '/notes/' . rawurlencode( $sha ) );
	}

	public function create_note( $sha, $content ) {
		return $this->client->request_repo( $this->id, 'POST', '/notes/' . rawurlencode( $sha ), array( 'content' => $content, 'append' => false ), array( 'git:write' ) );
	}

	public function append_note( $sha, $content ) {
		return $this->client->request_repo( $this->id, 'POST', '/notes/' . rawurlencode( $sha ), array( 'content' => $content, 'append' => true ), array( 'git:write' ) );
	}

	public function delete_note( $sha ) {
		return $this->client->request_repo( $this->id, 'DELETE', '/notes/' . rawurlencode( $sha ), null, array( 'git:write' ) );
	}

	public function create_git_credential( $name, $credential ) {
		return $this->client->request_repo( $this->id, 'POST', '/credentials/' . rawurlencode( $name ), $credential, array( 'repo:write' ) );
	}

	public function update_git_credential( $name, $credential ) {
		return $this->client->request_repo( $this->id, 'PUT', '/credentials/' . rawurlencode( $name ), $credential, array( 'repo:write' ) );
	}

	public function delete_git_credential( $name ) {
		return $this->client->request_repo( $this->id, 'DELETE', '/credentials/' . rawurlencode( $name ), null, array( 'repo:write' ) );
	}

	public function pull_upstream() {
		return $this->client->request_repo( $this->id, 'POST', '/pull-upstream', array(), array( 'git:write' ) );
	}

	private function query( $options ) {
		return empty( $options ) ? '' : '?' . http_build_query( $options );
	}
}
