<?php

use PHPUnit\Framework\TestCase;
use WordPress\PhpGitServer\RepositoryStore;

class PhpGitServerRepositoryStoreTest extends TestCase {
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
}
