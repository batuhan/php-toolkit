<?php

use PHPUnit\Framework\TestCase;
use WordPress\PhpGitServer\Client;
use WordPress\PhpGitServer\HttpApiServer;
use WordPress\PhpGitServer\RepositoryStore;

class RepositoryStoreTest extends TestCase {
	public function test_create_repo_and_commit_file() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );

		$repo = $store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );
		$this->assertSame( 'team/project', $repo['repo_id'] );

		$result = $store->create_commit_from_files(
			'team/project',
			array(
				'targetBranch'  => 'main',
				'commitMessage' => 'initial commit',
				'author'        => array(
					'name'  => 'PHP Git Server',
					'email' => 'code@example.test',
				),
				'files'         => array(
					array(
						'path'    => 'README.md',
						'content' => "# Hello\n",
					),
				),
			)
		);

		$this->assertArrayHasKey( 'commitSha', $result );
		$file = $store->get_file( 'team/project', 'README.md', array( 'ref' => 'main' ) );
		$this->assertSame( "# Hello\n", $file['content'] );
	}

	public function test_lfs_batch_uses_per_object_download_errors() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );

		$oid = hash( 'sha256', 'missing lfs object' );
		$response = $store->lfs_batch(
			'team/project',
			'download',
			array(
				array(
					'oid'  => $oid,
					'size' => 18,
				),
			),
			'https://git.example.test/team/project.git/info/lfs'
		);

		$this->assertSame( 'basic', $response['transfer'] );
		$this->assertSame( 'sha256', $response['hash_algo'] );
		$this->assertSame( $oid, $response['objects'][0]['oid'] );
		$this->assertSame( 18, $response['objects'][0]['size'] );
		$this->assertSame( array( 'code' => 404, 'message' => 'Object does not exist' ), $response['objects'][0]['error'] );
		$this->assertArrayNotHasKey( 'actions', $response['objects'][0] );
	}

	public function test_lfs_batch_omits_upload_action_for_existing_objects() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );

		$bytes = 'hello lfs object';
		$oid = hash( 'sha256', $bytes );
		$store->put_lfs_object( 'team/project', $oid, $bytes );

		$response = $store->lfs_batch(
			'team/project',
			'upload',
			array(
				array(
					'oid'  => $oid,
					'size' => strlen( $bytes ),
				),
			),
			'https://git.example.test/team/project.git/info/lfs'
		);

		$this->assertSame( $oid, $response['objects'][0]['oid'] );
		$this->assertSame( 'sha256', $response['hash_algo'] );
		$this->assertSame( strlen( $bytes ), $response['objects'][0]['size'] );
		$this->assertArrayNotHasKey( 'actions', $response['objects'][0] );
		$this->assertArrayNotHasKey( 'error', $response['objects'][0] );
		$this->assertSame(
			array(
				'oid'  => $oid,
				'size' => strlen( $bytes ),
			),
			$store->get_lfs_object_metadata( 'team/project', $oid )
		);
	}

	public function test_lfs_object_metadata_rejects_missing_objects() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );

		$this->expectException( WordPress\PhpGitServer\ApiError::class );
		$this->expectExceptionMessage( 'lfs object not found' );

		$store->get_lfs_object_metadata( 'team/project', str_repeat( '0', 64 ) );
	}

	public function test_lfs_locks_can_be_created_listed_verified_and_unlocked() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );

		$created = $store->create_lfs_lock( 'team/project', array( 'path' => 'assets/model.bin' ), 'alice' );
		$lock = $created['lock'];

		$this->assertMatchesRegularExpression( '/^lfs_lock_[0-9a-f]{16}$/', $lock['id'] );
		$this->assertSame( 'assets/model.bin', $lock['path'] );
		$this->assertSame( array( 'name' => 'alice' ), $lock['owner'] );

		$list = $store->list_lfs_locks( 'team/project', array( 'path' => 'assets/model.bin' ) );
		$this->assertCount( 1, $list['locks'] );
		$this->assertSame( $lock['id'], $list['locks'][0]['id'] );

		$verify = $store->verify_lfs_locks( 'team/project', 'alice' );
		$this->assertCount( 1, $verify['ours'] );
		$this->assertCount( 0, $verify['theirs'] );

		$verify = $store->verify_lfs_locks( 'team/project', 'bob' );
		$this->assertCount( 0, $verify['ours'] );
		$this->assertCount( 1, $verify['theirs'] );

		$unlocked = $store->unlock_lfs_lock( 'team/project', $lock['id'], 'alice' );
		$this->assertSame( $lock['id'], $unlocked['lock']['id'] );
		$this->assertCount( 0, $store->list_lfs_locks( 'team/project' )['locks'] );
	}

	public function test_lfs_locks_reject_conflicts_and_other_user_unlocks() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );
		$lock = $store->create_lfs_lock( 'team/project', array( 'path' => 'assets/model.bin' ), 'alice' )['lock'];

		try {
			$store->create_lfs_lock( 'team/project', array( 'path' => 'assets/model.bin' ), 'bob' );
			$this->fail( 'Expected duplicate lock creation to fail.' );
		} catch ( WordPress\PhpGitServer\ApiError $error ) {
			$this->assertSame( 409, $error->status_code );
			$this->assertSame( 'already created lock', $error->getMessage() );
			$this->assertSame( $lock['id'], $error->payload['lock']['id'] );
		}

		try {
			$store->unlock_lfs_lock( 'team/project', $lock['id'], 'bob' );
			$this->fail( 'Expected another user unlock to fail.' );
		} catch ( WordPress\PhpGitServer\ApiError $error ) {
			$this->assertSame( 403, $error->status_code );
			$this->assertSame( 'cannot unlock another user lock', $error->getMessage() );
		}

		$unlocked = $store->unlock_lfs_lock( 'team/project', $lock['id'], 'bob', array( 'force' => true ) );
		$this->assertSame( $lock['id'], $unlocked['lock']['id'] );
	}

	public function test_lfs_locks_reject_invalid_paths() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );

		$this->expectException( WordPress\PhpGitServer\ApiError::class );
		$this->expectExceptionMessage( 'invalid lfs lock path' );

		$store->create_lfs_lock( 'team/project', array( 'path' => '../outside.bin' ), 'alice' );
	}

	public function test_lfs_lock_pagination_rejects_invalid_limits_and_cursors() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );
		$store->create_lfs_lock( 'team/project', array( 'path' => 'assets/model.bin' ), 'alice' );

		try {
			$store->list_lfs_locks( 'team/project', array( 'limit' => 'abc' ) );
			$this->fail( 'Expected non-integer LFS lock limit to fail.' );
		} catch ( WordPress\PhpGitServer\ApiError $error ) {
			$this->assertSame( 422, $error->status_code );
			$this->assertSame( 'invalid lfs lock limit', $error->getMessage() );
		}

		try {
			$store->list_lfs_locks( 'team/project', array( 'limit' => 0 ) );
			$this->fail( 'Expected LFS lock limit below minimum to fail.' );
		} catch ( WordPress\PhpGitServer\ApiError $error ) {
			$this->assertSame( 422, $error->status_code );
			$this->assertSame( 'lfs lock limit is below minimum 1', $error->getMessage() );
		}

		try {
			$store->verify_lfs_locks( 'team/project', 'alice', array( 'limit' => 101 ) );
			$this->fail( 'Expected LFS lock verify limit above maximum to fail.' );
		} catch ( WordPress\PhpGitServer\ApiError $error ) {
			$this->assertSame( 422, $error->status_code );
			$this->assertSame( 'lfs lock limit is above maximum 100', $error->getMessage() );
		}

		try {
			$store->verify_lfs_locks( 'team/project', 'alice', array( 'cursor' => 'not-a-cursor' ) );
			$this->fail( 'Expected non-integer LFS lock cursor to fail.' );
		} catch ( WordPress\PhpGitServer\ApiError $error ) {
			$this->assertSame( 422, $error->status_code );
			$this->assertSame( 'invalid lfs lock cursor', $error->getMessage() );
		}
	}

	public function test_lfs_lock_conflicts_are_detected_for_ref_updates() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );
		$initial = $store->create_commit_from_files(
			'team/project',
			array(
				'targetBranch'  => 'main',
				'commitMessage' => 'initial',
				'author'        => array(
					'name'  => 'Alice',
					'email' => 'alice@example.test',
				),
				'files'         => array(
					array(
						'path'    => 'assets/model.bin',
						'content' => 'first',
					),
				),
			)
		);
		$store->create_lfs_lock( 'team/project', array( 'path' => 'assets/model.bin' ), 'alice' );
		$changed_locked_path = $store->create_commit_from_files(
			'team/project',
			array(
				'targetBranch'  => 'main',
				'commitMessage' => 'locked update',
				'author'        => array(
					'name'  => 'Bob',
					'email' => 'bob@example.test',
				),
				'files'         => array(
					array(
						'path'    => 'assets/model.bin',
						'content' => 'second',
					),
				),
			)
		);
		$changed_other_path = $store->create_commit_from_files(
			'team/project',
			array(
				'targetBranch'  => 'main',
				'commitMessage' => 'other update',
				'author'        => array(
					'name'  => 'Bob',
					'email' => 'bob@example.test',
				),
				'files'         => array(
					array(
						'path'    => 'docs/readme.txt',
						'content' => 'safe',
					),
				),
			)
		);

		$conflict = $store->lfs_lock_conflict_for_update( 'team/project', 'bob', $initial['commitSha'], $changed_locked_path['commitSha'] );
		$this->assertSame( 'assets/model.bin', $conflict['path'] );
		$this->assertNull( $store->lfs_lock_conflict_for_update( 'team/project', 'alice', $initial['commitSha'], $changed_locked_path['commitSha'] ) );
		$this->assertNull( $store->lfs_lock_conflict_for_update( 'team/project', 'bob', $changed_locked_path['commitSha'], $changed_other_path['commitSha'] ) );
		$conflict = $store->lfs_lock_conflict_for_paths( 'team/project', 'bob', array( 'assets/model.bin' ) );
		$this->assertSame( 'assets/model.bin', $conflict['path'] );
		$this->assertNull( $store->lfs_lock_conflict_for_paths( 'team/project', 'alice', array( 'assets/model.bin' ) ) );
		$this->assertNull( $store->lfs_lock_conflict_for_paths( 'team/project', 'bob', array( 'docs/readme.txt' ) ) );
	}

	public function test_credentials_require_username_and_password() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );

		try {
			$store->credential( 'team/project', null, array( 'password' => 'secret' ) );
			$this->fail( 'Expected credential creation without a username to fail.' );
		} catch ( WordPress\PhpGitServer\ApiError $error ) {
			$this->assertSame( 400, $error->status_code );
			$this->assertSame( 'credential username is required', $error->getMessage() );
		}

		try {
			$store->credential( 'team/project', null, array( 'username' => 'git' ) );
			$this->fail( 'Expected credential creation without a password to fail.' );
		} catch ( WordPress\PhpGitServer\ApiError $error ) {
			$this->assertSame( 400, $error->status_code );
			$this->assertSame( 'credential password is required', $error->getMessage() );
		}

		$credential = $store->credential(
			'team/project',
			null,
			array(
				'username' => 'git',
				'password' => 'secret',
			)
		);

		$this->assertMatchesRegularExpression( '/^ggc_[0-9a-f]{16}$/', $credential['id'] );
		$this->assertArrayHasKey( 'created_at', $credential );
		$this->assertArrayNotHasKey( 'username', $credential );
		$this->assertArrayNotHasKey( 'password', $credential );
		$this->assertArrayNotHasKey( 'token', $credential );
	}

	public function test_list_repos_uses_opaque_cursor_pagination() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/alpha', array( 'default_branch' => 'main' ) );
		$store->create_repo( 'team/beta', array( 'default_branch' => 'main' ) );

		$first = $store->list_repos( array( 'limit' => 1 ) );

		$this->assertTrue( $first['has_more'] );
		$this->assertSame( 'team/alpha', $first['repos'][0]['repo_id'] );
		$this->assertArrayHasKey( 'next_cursor', $first );
		$this->assertNotSame( '1', $first['next_cursor'] );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]+$/', $first['next_cursor'] );

		$second = $store->list_repos(
			array(
				'limit'  => 1,
				'cursor' => $first['next_cursor'],
			)
		);

		$this->assertFalse( $second['has_more'] );
		$this->assertSame( 'team/beta', $second['repos'][0]['repo_id'] );
		$this->assertArrayNotHasKey( 'next_cursor', $second );
	}

	public function test_list_repos_still_accepts_legacy_numeric_cursors() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/alpha', array( 'default_branch' => 'main' ) );
		$store->create_repo( 'team/beta', array( 'default_branch' => 'main' ) );

		$page = $store->list_repos(
			array(
				'limit'  => 1,
				'cursor' => '1',
			)
		);

		$this->assertFalse( $page['has_more'] );
		$this->assertSame( 'team/beta', $page['repos'][0]['repo_id'] );
	}

	public function test_list_repos_rejects_invalid_cursors() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/alpha', array( 'default_branch' => 'main' ) );

		$this->expectException( WordPress\PhpGitServer\ApiError::class );
		$this->expectExceptionMessage( 'invalid cursor' );

		$store->list_repos( array( 'cursor' => 'not-a-valid-cursor' ) );
	}

	public function test_list_repos_rejects_limits_outside_contract_bounds() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/alpha', array( 'default_branch' => 'main' ) );

		try {
			$store->list_repos( array( 'limit' => 0 ) );
			$this->fail( 'Expected list_repos limit below the OpenAPI minimum to fail.' );
		} catch ( WordPress\PhpGitServer\ApiError $error ) {
			$this->assertSame( 400, $error->status_code );
			$this->assertSame( 'limit is below minimum 1', $error->getMessage() );
		}

		try {
			$store->list_repos( array( 'limit' => 101 ) );
			$this->fail( 'Expected list_repos limit above the OpenAPI maximum to fail.' );
		} catch ( WordPress\PhpGitServer\ApiError $error ) {
			$this->assertSame( 400, $error->status_code );
			$this->assertSame( 'limit is above maximum 100', $error->getMessage() );
		}
	}

	public function test_file_listing_rejects_limits_outside_contract_bounds() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );

		try {
			$store->list_files( 'team/project', array( 'limit' => 5001 ) );
			$this->fail( 'Expected list_files limit above the OpenAPI maximum to fail.' );
		} catch ( WordPress\PhpGitServer\ApiError $error ) {
			$this->assertSame( 400, $error->status_code );
			$this->assertSame( 'limit is above maximum 5000', $error->getMessage() );
		}

		try {
			$store->list_files_metadata( 'team/project', array( 'limit' => 1001 ) );
			$this->fail( 'Expected list_files_metadata limit above the OpenAPI maximum to fail.' );
		} catch ( WordPress\PhpGitServer\ApiError $error ) {
			$this->assertSame( 400, $error->status_code );
			$this->assertSame( 'limit is above maximum 1000', $error->getMessage() );
		}
	}

	public function test_ephemeral_ref_helpers_rewrite_qualified_branch_refs() {
		$store_method = new ReflectionMethod( RepositoryStore::class, 'branch_ref' );
		$store_method->setAccessible( true );
		$store = new RepositoryStore( sys_get_temp_dir() . '/php-git-server-test-' . uniqid() );

		$this->assertSame( 'refs/ephemeral/heads/scratch', $store_method->invoke( $store, 'scratch', true ) );
		$this->assertSame( 'refs/ephemeral/heads/scratch', $store_method->invoke( $store, 'refs/heads/scratch', true ) );
		$this->assertSame( 'refs/ephemeral/heads/scratch', $store_method->invoke( $store, 'refs/namespaces/ephemeral/refs/heads/scratch', true ) );
		$this->assertSame( 'refs/heads/scratch', $store_method->invoke( $store, 'refs/heads/scratch', false ) );

		$server_method = new ReflectionMethod( HttpApiServer::class, 'branch_ref' );
		$server_method->setAccessible( true );
		$server = new HttpApiServer( $store );

		$this->assertSame( 'refs/namespaces/ephemeral/refs/heads/scratch', $server_method->invoke( $server, 'scratch', true ) );
		$this->assertSame( 'refs/namespaces/ephemeral/refs/heads/scratch', $server_method->invoke( $server, 'refs/heads/scratch', true ) );
		$this->assertSame( 'refs/namespaces/ephemeral/refs/heads/scratch', $server_method->invoke( $server, 'refs/namespaces/ephemeral/refs/heads/scratch', true ) );
		$this->assertSame( 'refs/heads/scratch', $server_method->invoke( $server, 'refs/heads/scratch', false ) );
	}

	public function test_request_contract_validation_rejects_missing_required_and_out_of_bounds_values() {
		$store  = new RepositoryStore( sys_get_temp_dir() . '/php-git-server-test-' . uniqid() );
		$server = new HttpApiServer(
			$store,
			array(
				'request_contracts' => array(
					array(
						'operationId' => 'create_branch',
						'requestBody' => array(
							'schemaByContentType' => array(
								'application/json' => array(
									'type'                 => 'object',
									'additionalProperties' => false,
									'required'             => array( 'target_branch', 'options' ),
									'properties'           => array(
										'target_branch' => array( 'type' => 'string' ),
										'limit'         => array(
											'type'    => 'integer',
											'minimum' => 1,
											'maximum' => 3,
										),
										'options'       => array(
											'type'                 => 'object',
											'additionalProperties' => false,
											'required'             => array( 'depth' ),
											'properties'           => array(
												'depth' => array(
													'type'    => 'integer',
													'minimum' => 0,
												),
											),
										),
									),
								),
							),
						),
					),
				),
			)
		);
		$validate = new ReflectionMethod( HttpApiServer::class, 'validate_json_request_body' );
		$validate->setAccessible( true );

		try {
			$validate->invoke( $server, 'create_branch', array( 'base_ref' => 'main' ) );
			$this->fail( 'Expected a missing required field to fail request contract validation.' );
		} catch ( WordPress\PhpGitServer\ApiError $error ) {
			$this->assertSame( 400, $error->status_code );
			$this->assertSame( 'request body does not match API contract: body.target_branch is required', $error->getMessage() );
		}

		try {
			$validate->invoke(
				$server,
				'create_branch',
				array(
					'target_branch' => 'main',
					'options'       => array(),
				)
			);
			$this->fail( 'Expected a missing nested required field to fail request contract validation.' );
		} catch ( WordPress\PhpGitServer\ApiError $error ) {
			$this->assertSame( 400, $error->status_code );
			$this->assertSame( 'request body does not match API contract: body.options.depth is required', $error->getMessage() );
		}

		try {
			$validate->invoke(
				$server,
				'create_branch',
				array(
					'target_branch' => 'main',
					'limit'         => 4,
					'options'       => array( 'depth' => 0 ),
				)
			);
			$this->fail( 'Expected an out-of-bounds value to fail request contract validation.' );
		} catch ( WordPress\PhpGitServer\ApiError $error ) {
			$this->assertSame( 400, $error->status_code );
			$this->assertSame( 'request body does not match API contract: body.limit is above maximum 3', $error->getMessage() );
		}

		$validate->invoke(
			$server,
			'create_branch',
			array(
				'target_branch' => 'main',
				'limit'         => 1,
				'options'       => array( 'depth' => 0 ),
			)
		);
		$this->addToAssertionCount( 1 );
	}

	public function test_client_create_repo_body_translates_internal_fork_shorthand_to_contract_shape() {
		$client = new Client(
			array(
				'name' => 'test',
				'key'  => 'unused',
			)
		);
		$method = new ReflectionMethod( Client::class, 'create_repo_body' );
		$method->setAccessible( true );

		$body = $method->invoke(
			$client,
			array(
				'id'            => 'team/target',
				'defaultBranch' => 'trunk',
				'baseRepo'      => array(
					'id'  => 'team/source',
					'ref' => 'release',
				),
			)
		);

		$this->assertArrayNotHasKey( 'id', $body );
		$this->assertArrayNotHasKey( 'baseRepo', $body );
		$this->assertSame( 'trunk', $body['default_branch'] );
		$this->assertSame(
			array(
				'ref'            => 'release',
				'provider'       => 'php-git-server',
				'owner'          => 'team',
				'operation'      => 'fork',
				'name'           => 'source',
				'default_branch' => 'main',
			),
			$body['base_repo']
		);
	}

	public function test_fully_qualified_ephemeral_commit_stays_in_ephemeral_namespace() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );
		$store->create_commit_from_files(
			'team/project',
			array(
				'targetBranch'  => 'main',
				'commitMessage' => 'main',
				'author'        => array(
					'name'  => 'PHP Git Server',
					'email' => 'code@example.test',
				),
				'files'         => array(
					array(
						'path'    => 'README.md',
						'content' => "main\n",
					),
				),
			)
		);

		$store->create_commit_from_files(
			'team/project',
			array(
				'targetBranch'        => 'refs/heads/scratch',
				'target_is_ephemeral' => true,
				'baseBranch'          => 'main',
				'commitMessage'       => 'ephemeral',
				'author'              => array(
					'name'  => 'PHP Git Server',
					'email' => 'code@example.test',
				),
				'files'               => array(
					array(
						'path'    => 'EPHEMERAL.md',
						'content' => "ephemeral\n",
					),
				),
			)
		);

		$file = $store->get_file( 'team/project', 'EPHEMERAL.md', array( 'ref' => 'scratch', 'ephemeral' => true ) );
		$this->assertSame( "ephemeral\n", $file['content'] );

		$this->expectException( WordPress\PhpGitServer\ApiError::class );
		$this->expectExceptionMessage( 'ref not found' );
		$store->get_file( 'team/project', 'EPHEMERAL.md', array( 'ref' => 'scratch' ) );
	}

	public function test_get_file_reports_missing_paths_as_api_errors() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );
		$store->create_commit_from_files(
			'team/project',
			array(
				'targetBranch'  => 'main',
				'commitMessage' => 'initial',
				'author'        => array(
					'name'  => 'PHP Git Server',
					'email' => 'code@example.test',
				),
				'files'         => array(
					array(
						'path'    => 'README.md',
						'content' => "main\n",
					),
				),
			)
		);

		$this->expectException( WordPress\PhpGitServer\ApiError::class );
		$this->expectExceptionMessage( 'file not found' );
		$store->get_file( 'team/project', 'NOPE.md', array( 'ref' => 'main' ) );
	}

	public function test_lfs_object_upload_rejects_oid_mismatch() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );

		$this->expectException( WordPress\PhpGitServer\ApiError::class );
		$this->expectExceptionMessage( 'lfs object oid mismatch' );

		$store->put_lfs_object( 'team/project', str_repeat( '0', 64 ), 'not zero hash' );
	}

	public function test_lfs_batch_rejects_unsupported_transfers() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );

		$this->expectException( WordPress\PhpGitServer\ApiError::class );
		$this->expectExceptionMessage( 'unsupported lfs transfer adapter' );

		$store->lfs_batch(
			'team/project',
			'download',
			array(),
			'https://git.example.test/team/project.git/info/lfs',
			array( 'transfers' => array( 'custom' ) )
		);
	}

	public function test_lfs_batch_reports_hash_algorithm_mismatch_per_object() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );
		$oid = hash( 'sha256', 'hello lfs object' );

		$response = $store->lfs_batch(
			'team/project',
			'download',
			array(
				array(
					'oid'  => $oid,
					'size' => 16,
				),
			),
			'https://git.example.test/team/project.git/info/lfs',
			array( 'hash_algo' => 'sha512' )
		);

		$this->assertSame( $oid, $response['objects'][0]['oid'] );
		$this->assertSame( array( 'code' => 409, 'message' => 'Hash algorithm must be sha256' ), $response['objects'][0]['error'] );
		$this->assertArrayNotHasKey( 'actions', $response['objects'][0] );
	}

	public function test_lfs_batch_rejects_invalid_objects() {
		$root  = sys_get_temp_dir() . '/php-git-server-test-' . uniqid();
		$store = new RepositoryStore( $root );
		$store->create_repo( 'team/project', array( 'default_branch' => 'main' ) );

		$this->expectException( WordPress\PhpGitServer\ApiError::class );
		$this->expectExceptionMessage( 'invalid lfs object' );

		$store->lfs_batch(
			'team/project',
			'download',
			array(
				array(
					'oid'  => 'not-a-sha',
					'size' => 1,
				),
			),
			'https://git.example.test/team/project.git/info/lfs'
		);
	}

	public function test_upstream_url_derives_documented_provider_hosts() {
		$store = new RepositoryStore( sys_get_temp_dir() . '/php-git-server-test-' . uniqid() );
		$method = new ReflectionMethod( RepositoryStore::class, 'upstream_url' );
		$method->setAccessible( true );

		$cases = array(
			'github'    => 'https://github.com/team/project.git',
			'gitlab'    => 'https://gitlab.com/team/project.git',
			'bitbucket' => 'https://bitbucket.org/team/project.git',
			'codeberg'  => 'https://codeberg.org/team/project.git',
			'sr.ht'     => 'https://git.sr.ht/team/project.git',
			'sourcehut' => 'https://git.sr.ht/team/project.git',
		);

		foreach ( $cases as $provider => $expected ) {
			$this->assertSame(
				$expected,
				$method->invoke(
					$store,
					array(
						'provider' => $provider,
						'owner'    => 'team',
						'name'     => 'project',
					),
					array()
				),
				$provider
			);
		}
	}

	public function test_upstream_url_uses_explicit_hosts_for_self_hosted_providers() {
		$store = new RepositoryStore( sys_get_temp_dir() . '/php-git-server-test-' . uniqid() );
		$method = new ReflectionMethod( RepositoryStore::class, 'upstream_url' );
		$method->setAccessible( true );

		$this->assertSame(
			'https://git.example.test/team/project.git',
			$method->invoke(
				$store,
				array(
					'provider'      => 'gitea',
					'owner'         => 'team',
					'name'          => 'project',
					'upstream_host' => 'git.example.test',
				),
				array()
			)
		);

		$this->assertSame(
			'https://forge.example.test/team/project.git',
			$method->invoke(
				$store,
				array(
					'provider'     => 'forgejo',
					'owner'        => 'team',
					'name'         => 'project',
					'upstreamHost' => 'forge.example.test',
				),
				array()
			)
		);
	}

	public function test_public_upstream_auth_never_pushes_back() {
		$store = new RepositoryStore( sys_get_temp_dir() . '/php-git-server-test-' . uniqid() );
		$method = new ReflectionMethod( RepositoryStore::class, 'should_push_upstream' );
		$method->setAccessible( true );

		$this->assertFalse(
			$method->invoke(
				$store,
				array(
					'auth'        => array( 'authType' => 'public' ),
					'pushOnWrite' => true,
				)
			)
		);

		$this->assertFalse(
			$method->invoke(
				$store,
				array(
					'auth' => array( 'auth_type' => 'public' ),
					'mode' => 'read-write',
				)
			)
		);

		$this->assertFalse(
			$method->invoke(
				$store,
				array(
					'authType'     => 'public',
					'writeThrough' => 'true',
				)
			)
		);

		$this->assertTrue(
			$method->invoke(
				$store,
				array(
					'auth'        => array( 'auth_type' => 'jwt' ),
					'pushOnWrite' => true,
				)
			)
		);
	}
}
