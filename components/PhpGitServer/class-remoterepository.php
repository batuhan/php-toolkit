<?php

namespace WordPress\PhpGitServer;

class RemoteRepository {
	private $client;
	public $id;
	public $defaultBranch;
	public $default_branch;

	public function __construct( Client $client, $data ) {
		$this->client         = $client;
		$this->id             = $data['id'] ?? $data['repo_id'];
		$this->defaultBranch  = $data['defaultBranch'] ?? $data['default_branch'] ?? 'main';
		$this->default_branch = $this->defaultBranch;
	}

	public function get_remote_url( $options = array() ) {
		return $this->client->remote_url(
			$this->id,
			$options['permissions'] ?? array( 'git:read', 'git:write' ),
			$options['ttl'] ?? 31536000,
			$options
		);
	}

	public function get_import_remote_url( $options = array() ) {
		return $this->get_remote_url( array_merge( $options, array( 'import' => true ) ) );
	}

	public function get_ephemeral_remote_url( $options = array() ) {
		return $this->get_remote_url( array_merge( $options, array( 'ephemeral' => true ) ) );
	}

	public function update( $updates ) {
		$data = $this->client->update_repo(
			$this->id,
			$this->official_fields(
				$updates,
				array(
					'defaultBranch' => 'default_branch',
				)
			)
		);
		$this->defaultBranch  = $data['defaultBranch'] ?? $data['default_branch'] ?? $this->defaultBranch;
		$this->default_branch = $this->defaultBranch;

		return $data;
	}

	public function update_repo( $updates ) {
		return $this->update( $updates );
	}

	public function delete() {
		return $this->client->delete_repo( $this->id );
	}

	public function delete_repo() {
		return $this->delete();
	}

	public function unset_base_repo() {
		return $this->client->request_repo( $this->id, 'DELETE', '/base', null, array( 'repo:write' ) );
	}

	public function create_commit( $options ) {
		return new CommitBuilder( $this->client, $this->id, $options );
	}

	public function create_commit_from_files( $options ) {
		return $this->client->request_repo( $this->id, 'POST', '/commits', $options, array( 'git:write', 'git:read' ) );
	}

	public function create_commit_from_diff( $options ) {
		$metadata = $options;
		$diff     = $metadata['diff'] ?? $metadata['patch'] ?? '';
		unset( $metadata['diff'], $metadata['patch'] );
		$lines = array(
			array( 'metadata' => $metadata ),
		);
		if ( '' !== $diff ) {
			$lines[] = array(
				'diff_chunk' => array(
					'data' => base64_encode( $diff ),
					'eof'  => true,
				),
			);
		}

		return $this->client->request_repo_ndjson( $this->id, 'POST', '/diff-commit', $lines, array( 'git:write', 'git:read' ) );
	}

	public function create_commit_from_pack( $options ) {
		return $this->client->request_repo_ndjson( $this->id, 'POST', '/commit-pack', $this->pack_lines( $options ), array( 'git:write', 'git:read' ) );
	}

	public function list_branches( $options = array() ) {
		return $this->client->request_repo( $this->id, 'GET', '/branches' . $this->query( $options ) );
	}

	public function create_branch( $options ) {
		return $this->client->request_repo(
			$this->id,
			'POST',
			'/branches/create',
			$this->official_fields(
				$options,
				array(
					'targetBranch'      => 'target_branch',
					'targetIsEphemeral' => 'target_is_ephemeral',
					'baseBranch'        => 'base_branch',
					'baseRef'           => 'base_ref',
					'baseIsEphemeral'   => 'base_is_ephemeral',
					'preferredBase'     => 'preferred_base',
				)
			),
			array( 'git:write', 'git:read' )
		);
	}

	public function delete_branch( $name, $options = array() ) {
		return $this->client->request_repo( $this->id, 'DELETE', '/branches', array_merge( $options, array( 'name' => $name ) ), array( 'git:write' ) );
	}

	public function promote_ephemeral_branch( $source, $target = null, $options = array() ) {
		return $this->client->request_repo(
			$this->id,
			'POST',
			'/promote-ephemeral-branch',
			array_merge(
				$options,
				array(
					'source_branch' => $source,
					'target_branch' => $target ?? $source,
				)
			),
			array( 'git:write', 'git:read' )
		);
	}

	public function merge( $options ) {
		$options = $this->official_fields(
			$options,
			array(
				'sourceBranch'            => 'source_branch',
				'sourceIsEphemeral'       => 'source_is_ephemeral',
				'targetBranch'            => 'target_branch',
				'targetIsEphemeral'       => 'target_is_ephemeral',
				'expectedTargetSha'       => 'expected_target_sha',
				'commitMessage'           => 'commit_message',
				'allowUnrelatedHistories' => 'allow_unrelated_histories',
			)
		);
		if ( ! isset( $options['strategy'] ) ) {
			$options['strategy'] = 'merge';
		}

		return $this->client->request_repo( $this->id, 'POST', '/merge', $options, array( 'git:write', 'git:read' ) );
	}

	public function get_branch_diff( $head, $base = null, $options = array() ) {
		return $this->client->request_repo(
			$this->id,
			'GET',
			'/branches/diff' . $this->query(
				array_merge(
					$options,
					array_filter(
						array(
							'branch' => $head,
							'base' => $base,
						),
						static function ( $value ) {
							return null !== $value;
						}
					)
				)
			)
		);
	}

	public function list_commits( $options = array() ) {
		return $this->client->request_repo( $this->id, 'GET', '/commits' . $this->query( $options ) );
	}

	public function get_commit( $ref, $options = array() ) {
		$response = $this->client->request_repo( $this->id, 'GET', '/commit' . $this->query( array_merge( $options, array( 'sha' => $ref ) ) ) );

		return $response['commit'] ?? $response;
	}

	public function get_commit_diff( $head, $base = null, $options = array() ) {
		return $this->client->request_repo(
			$this->id,
			'GET',
			'/diff' . $this->query(
				array_merge(
					$options,
					array_filter(
						array(
							'sha'     => $head,
							'baseSha' => $base,
						),
						static function ( $value ) {
							return null !== $value;
						}
					)
				)
			)
		);
	}

	public function restore_commit( $sha, $branch = null, $options = array() ) {
		return $this->client->request_repo_ndjson(
			$this->id,
			'POST',
			'/restore-commit',
			array(
				array(
					'metadata' => array_merge(
						$options,
						array_filter(
							array(
								'commit_sha'    => $sha,
								'target_branch' => $branch,
							),
							static function ( $value ) {
								return null !== $value;
							}
						)
					),
				),
			),
			array( 'git:write', 'git:read' )
		);
	}

	public function reset_commits( $sha, $branch = null, $options = array() ) {
		return $this->client->request_repo(
			$this->id,
			'POST',
			'/reset-commits',
			array_merge(
				$options,
				array_filter(
					array(
						'commit_sha'    => $sha,
						'target_branch' => $branch,
					),
					static function ( $value ) {
						return null !== $value;
					}
				)
			),
			array( 'git:write', 'git:read' )
		);
	}

	public function list_files( $options = array() ) {
		return $this->client->request_repo( $this->id, 'GET', '/files' . $this->query( $options ) );
	}

	public function list_files_with_metadata( $options = array() ) {
		return $this->client->request_repo( $this->id, 'GET', '/files/metadata' . $this->query( $options ) );
	}

	public function get_file( $path, $options = array() ) {
		return array(
			'path'    => $path,
			'content' => $this->get_file_stream( $path, $options ),
		);
	}

	public function get_file_stream( $path, $options = array() ) {
		return $this->client->request_repo_raw( $this->id, 'GET', '/file' . $this->query( array_merge( $options, array( 'path' => $path ) ) ) );
	}

	public function head_file( $path, $options = array() ) {
		return $this->client->request_repo_headers( $this->id, 'HEAD', '/file' . $this->query( array_merge( $options, array( 'path' => $path ) ) ) );
	}

	public function get_archive_stream( $options = array() ) {
		if ( ! isset( $options['ref'] ) ) {
			$options['ref'] = $this->defaultBranch;
		}
		$options = $this->official_fields(
			$options,
			array(
				'includeGlobs' => 'include_globs',
				'excludeGlobs' => 'exclude_globs',
				'maxBlobSize'  => 'max_blob_size',
			)
		);

		return $this->client->request_repo_raw( $this->id, 'POST', '/archive', $options );
	}

	public function get_blame( $options ) {
		return $this->client->request_repo( $this->id, 'GET', '/blame' . $this->query( $options ) );
	}

	public function grep( $pattern, $options = array() ) {
		$query = $options['query'] ?? array();
		if ( ! is_array( $query ) ) {
			$query = array();
		}
		$query['pattern'] = $pattern;
		if ( ! isset( $options['rev'] ) ) {
			$options['rev'] = $options['ref'] ?? $this->defaultBranch;
		}

		return $this->client->request_repo( $this->id, 'POST', '/grep', array_merge( $options, array( 'query' => $query ) ) );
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
		return $this->client->request_repo( $this->id, 'GET', '/notes' . $this->query( array( 'sha' => $sha ) ) );
	}

	public function create_note( $sha, $content ) {
		return $this->client->request_repo( $this->id, 'POST', '/notes', array( 'sha' => $sha, 'note' => $content, 'action' => 'add' ), array( 'git:write' ) );
	}

	public function append_note( $sha, $content ) {
		return $this->client->request_repo( $this->id, 'POST', '/notes', array( 'sha' => $sha, 'note' => $content, 'action' => 'append' ), array( 'git:write' ) );
	}

	public function delete_note( $sha ) {
		return $this->client->request_repo( $this->id, 'DELETE', '/notes', array( 'sha' => $sha ), array( 'git:write' ) );
	}

	public function create_git_credential( $name, $credential ) {
		return $this->update_git_credential( $name, $credential );
	}

	public function update_git_credential( $name, $credential ) {
		return $this->client->request_repo( $this->id, 'PUT', '/git-credentials/' . rawurlencode( $name ), $credential, array( 'repo:write' ) );
	}

	public function delete_git_credential( $name ) {
		return $this->client->request_repo( $this->id, 'DELETE', '/git-credentials/' . rawurlencode( $name ), null, array( 'repo:write' ) );
	}

	public function pull_upstream( $options = array() ) {
		return $this->client->request_repo( $this->id, 'POST', '/pull-upstream', $options, array( 'git:write' ) );
	}

	private function query( $options ) {
		return empty( $options ) ? '' : '?' . http_build_query( $options );
	}

	private function pack_lines( $options ) {
		$metadata = $options;
		$files    = array();
		$lines    = array();
		$index    = 0;
		foreach ( $metadata['files'] ?? array() as $file ) {
			if ( array_key_exists( 'content', $file ) && ( $file['operation'] ?? 'upsert' ) !== 'delete' ) {
				$content_id = $file['content_id'] ?? $file['contentId'] ?? 'blob-' . ++$index;
				$content    = (string) $file['content'];
				unset( $file['content'] );
				$file['content_id'] = $content_id;
				$lines[] = array(
					'blob_chunk' => array(
						'content_id' => $content_id,
						'data'       => base64_encode( $content ),
						'eof'        => true,
					),
				);
			}
			$files[] = $file;
		}
		if ( isset( $metadata['files'] ) ) {
			$metadata['files'] = $files;
		}

		return array_merge( array( array( 'metadata' => $metadata ) ), $lines );
	}

	private function official_fields( $options, $field_map ) {
		foreach ( $field_map as $alias => $official ) {
			if ( array_key_exists( $alias, $options ) && ! array_key_exists( $official, $options ) ) {
				$options[ $official ] = $options[ $alias ];
			}
			unset( $options[ $alias ] );
		}

		return $options;
	}
}
