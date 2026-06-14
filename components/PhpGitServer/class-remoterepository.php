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

	public function getRemoteURL( $options = array() ) {
		return $this->get_remote_url( $options );
	}

	public function get_import_remote_url( $options = array() ) {
		return $this->get_remote_url( array_merge( $options, array( 'import' => true ) ) );
	}

	public function getImportRemoteURL( $options = array() ) {
		return $this->get_import_remote_url( $options );
	}

	public function get_ephemeral_remote_url( $options = array() ) {
		return $this->get_remote_url( array_merge( $options, array( 'ephemeral' => true ) ) );
	}

	public function getEphemeralRemoteURL( $options = array() ) {
		return $this->get_ephemeral_remote_url( $options );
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

	public function updateRepo( $updates ) {
		return $this->update_repo( $updates );
	}

	public function delete() {
		return $this->client->delete_repo( $this->id );
	}

	public function delete_repo() {
		return $this->delete();
	}

	public function deleteRepo() {
		return $this->delete_repo();
	}

	public function unset_base_repo() {
		return $this->client->request_repo( $this->id, 'DELETE', '/base', null, array( 'repo:write' ) );
	}

	public function unsetBaseRepo() {
		return $this->unset_base_repo();
	}

	public function create_commit( $options ) {
		return new CommitBuilder( $this->client, $this->id, $options );
	}

	public function createCommit( $options ) {
		return $this->create_commit( $options );
	}

	public function create_commit_from_files( $options ) {
		return $this->client->request_repo( $this->id, 'POST', '/commits', $options, array( 'git:write', 'git:read' ) );
	}

	public function createCommitFromFiles( $options ) {
		return $this->create_commit_from_files( $options );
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

	public function createCommitFromDiff( $options ) {
		return $this->create_commit_from_diff( $options );
	}

	public function create_commit_from_pack( $options ) {
		return $this->client->request_repo_ndjson( $this->id, 'POST', '/commit-pack', $this->pack_lines( $options ), array( 'git:write', 'git:read' ) );
	}

	public function createCommitFromPack( $options ) {
		return $this->create_commit_from_pack( $options );
	}

	public function list_branches( $options = array() ) {
		return $this->client->request_repo( $this->id, 'GET', '/branches' . $this->query( $options ) );
	}

	public function listBranches( $options = array() ) {
		return $this->list_branches( $options );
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

	public function createBranch( $options ) {
		return $this->create_branch( $options );
	}

	public function delete_branch( $name, $options = array() ) {
		return $this->client->request_repo( $this->id, 'DELETE', '/branches', array_merge( $options, array( 'name' => $name ) ), array( 'git:write' ) );
	}

	public function deleteBranch( $name, $options = array() ) {
		return $this->delete_branch( $name, $options );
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

	public function promoteEphemeralBranch( $source, $target = null, $options = array() ) {
		return $this->promote_ephemeral_branch( $source, $target, $options );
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

	public function getBranchDiff( $head, $base = null, $options = array() ) {
		return $this->get_branch_diff( $head, $base, $options );
	}

	public function list_commits( $options = array() ) {
		return $this->client->request_repo( $this->id, 'GET', '/commits' . $this->query( $options ) );
	}

	public function listCommits( $options = array() ) {
		return $this->list_commits( $options );
	}

	public function get_commit( $ref, $options = array() ) {
		$response = $this->client->request_repo( $this->id, 'GET', '/commit' . $this->query( array_merge( $options, array( 'sha' => $ref ) ) ) );

		return $response['commit'] ?? $response;
	}

	public function getCommit( $ref, $options = array() ) {
		return $this->get_commit( $ref, $options );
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

	public function getCommitDiff( $head, $base = null, $options = array() ) {
		return $this->get_commit_diff( $head, $base, $options );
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

	public function restoreCommit( $sha, $branch = null, $options = array() ) {
		return $this->restore_commit( $sha, $branch, $options );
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

	public function resetCommits( $sha, $branch = null, $options = array() ) {
		return $this->reset_commits( $sha, $branch, $options );
	}

	public function list_files( $options = array() ) {
		return $this->client->request_repo( $this->id, 'GET', '/files' . $this->query( $options ) );
	}

	public function listFiles( $options = array() ) {
		return $this->list_files( $options );
	}

	public function list_files_with_metadata( $options = array() ) {
		return $this->client->request_repo( $this->id, 'GET', '/files/metadata' . $this->query( $options ) );
	}

	public function listFilesWithMetadata( $options = array() ) {
		return $this->list_files_with_metadata( $options );
	}

	public function get_file( $path, $options = array() ) {
		return array(
			'path'    => $path,
			'content' => $this->get_file_stream( $path, $options ),
		);
	}

	public function getFile( $path, $options = array() ) {
		return $this->get_file( $path, $options );
	}

	public function get_file_stream( $path, $options = array() ) {
		return $this->client->request_repo_raw( $this->id, 'GET', '/file' . $this->query( array_merge( $options, array( 'path' => $path ) ) ) );
	}

	public function getFileStream( $path, $options = array() ) {
		return $this->get_file_stream( $path, $options );
	}

	public function head_file( $path, $options = array() ) {
		return $this->client->request_repo_headers( $this->id, 'HEAD', '/file' . $this->query( array_merge( $options, array( 'path' => $path ) ) ) );
	}

	public function headFile( $path, $options = array() ) {
		return $this->head_file( $path, $options );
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

	public function getArchiveStream( $options = array() ) {
		return $this->get_archive_stream( $options );
	}

	public function get_blame( $options ) {
		return $this->client->request_repo( $this->id, 'GET', '/blame' . $this->query( $options ) );
	}

	public function getBlame( $options ) {
		return $this->get_blame( $options );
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

	public function createTag( $options ) {
		return $this->create_tag( $options );
	}

	public function list_tags( $options = array() ) {
		return $this->client->request_repo( $this->id, 'GET', '/tags' . $this->query( $options ) );
	}

	public function listTags( $options = array() ) {
		return $this->list_tags( $options );
	}

	public function delete_tag( $name ) {
		return $this->client->request_repo( $this->id, 'DELETE', '/tags/' . rawurlencode( $name ), null, array( 'git:write' ) );
	}

	public function deleteTag( $name ) {
		return $this->delete_tag( $name );
	}

	public function get_note( $sha ) {
		return $this->client->request_repo( $this->id, 'GET', '/notes' . $this->query( array( 'sha' => $sha ) ) );
	}

	public function getNote( $sha ) {
		return $this->get_note( $sha );
	}

	public function create_note( $sha, $content ) {
		return $this->client->request_repo( $this->id, 'POST', '/notes', array( 'sha' => $sha, 'note' => $content, 'action' => 'add' ), array( 'git:write' ) );
	}

	public function createNote( $sha, $content ) {
		return $this->create_note( $sha, $content );
	}

	public function append_note( $sha, $content ) {
		return $this->client->request_repo( $this->id, 'POST', '/notes', array( 'sha' => $sha, 'note' => $content, 'action' => 'append' ), array( 'git:write' ) );
	}

	public function appendNote( $sha, $content ) {
		return $this->append_note( $sha, $content );
	}

	public function delete_note( $sha ) {
		return $this->client->request_repo( $this->id, 'DELETE', '/notes', array( 'sha' => $sha ), array( 'git:write' ) );
	}

	public function deleteNote( $sha ) {
		return $this->delete_note( $sha );
	}

	public function create_git_credential( $options, $credential = null ) {
		if ( ! is_array( $options ) ) {
			$username = $options;
			$options = is_array( $credential ) ? $credential : array( 'password' => $credential );
			if ( ! isset( $options['username'] ) ) {
				$options['username'] = $username;
			}
		}
		$options['repoId'] = $this->id;

		return $this->client->create_git_credential( $options );
	}

	public function createGitCredential( $options, $credential = null ) {
		return $this->create_git_credential( $options, $credential );
	}

	public function update_git_credential( $name, $credential ) {
		$credential = is_array( $credential ) ? $credential : array( 'password' => $credential );
		return $this->client->update_git_credential( array_merge( $credential, array( 'repoId' => $this->id, 'id' => $name ) ) );
	}

	public function updateGitCredential( $name, $credential ) {
		return $this->update_git_credential( $name, $credential );
	}

	public function delete_git_credential( $name ) {
		return $this->client->delete_git_credential( array( 'repoId' => $this->id, 'id' => $name ) );
	}

	public function deleteGitCredential( $name ) {
		return $this->delete_git_credential( $name );
	}

	public function pull_upstream( $options = array() ) {
		return $this->client->request_repo( $this->id, 'POST', '/pull-upstream', $options, array( 'git:write' ) );
	}

	public function pullUpstream( $options = array() ) {
		return $this->pull_upstream( $options );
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
