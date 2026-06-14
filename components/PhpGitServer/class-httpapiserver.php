<?php

namespace WordPress\PhpGitServer;

use Exception;
use WordPress\Git\GitEndpoint;
use WordPress\HttpServer\IncomingRequest;
use WordPress\HttpServer\Response\ResponseWriteStream;
use WordPress\HttpServer\StatusCode;

class HttpApiServer {
	private $store;
	private $options;
	private $request_schemas;
	private $validate_request_contracts = true;

	public function __construct( RepositoryStore $store, $options = array() ) {
		$this->store   = $store;
		$this->options = array_merge(
			array(
				'public_keys'             => array(),
				'allow_unverified_tokens' => false,
				'signing_keys'            => array(),
				'signing_keys_provider'   => null,
				'request_contracts'       => array(),
			),
			$options
		);
		$this->request_schemas = $this->index_request_schemas( $this->options['request_contracts'] );
	}

	public function handle_request( IncomingRequest $request, ResponseWriteStream $response ) {
		$path = '';
		try {
			$url  = $request->get_parsed_url();
			$path = $url->pathname;
			if ( $this->is_git_request( $path ) ) {
				$this->handle_git_request( $request, $response );
				return;
			}
			if ( false !== strpos( $path, '.git/info/lfs/' ) ) {
				$this->handle_lfs_request( $request, $response );
				return;
			}
			$this->handle_api_request( $request, $response );
		} catch ( ApiError $e ) {
			if ( $this->is_lfs_request_path( $path ) ) {
				$this->lfs_error( $response, $e->status_code, $e->getMessage(), $e->payload );
				return;
			}
			$this->problem( $response, $e->status_code, $e->getMessage(), $path, $e->payload );
		} catch ( PhpGitServerException $e ) {
			if ( $this->is_lfs_request_path( $path ) ) {
				$this->lfs_error( $response, 401, $e->getMessage() );
				return;
			}
			$this->problem( $response, 401, $e->getMessage(), $path );
		} catch ( Exception $e ) {
			if ( $this->is_lfs_request_path( $path ) ) {
				$this->lfs_error( $response, 500, $e->getMessage() );
				return;
			}
			$this->problem( $response, 500, $e->getMessage(), $path );
		}
	}

	private function handle_api_request( IncomingRequest $request, ResponseWriteStream $response ) {
		$method = strtoupper( $request->method );
		$path   = trim( $this->raw_request_path( $request ), '/' );
		$query  = $this->parse_query_string( $request->get_parsed_url()->search ?? '' );
		$body   = $this->json_body( $request );
		$parts  = explode( '/', $path );
		if ( 'api' === ( $parts[0] ?? '' ) ) {
			array_shift( $parts );
		}
		if ( 'v1' === ( $parts[0] ?? '' ) ) {
			array_shift( $parts );
			$previous = $this->validate_request_contracts;
			$this->validate_request_contracts = false;
			try {
				$this->handle_legacy_api_request( $request, $response, $parts, $query, $body );
			} finally {
				$this->validate_request_contracts = $previous;
			}
			return;
		}

		if ( array( 'repos' ) === $parts && 'GET' === $method ) {
			$claims = $this->authenticate( $request, null, 'org:read' );
			unset( $claims );
			$this->json( $response, 200, $this->store->list_repos( $query ) );
			return;
		}

		if ( array( 'repos' ) === $parts && 'POST' === $method ) {
			$claims = $this->authenticate( $request, $body['id'] ?? null, 'repo:write' );
			$this->validate_json_request_body( 'create_repo', $body );
			$id     = $body['id'] ?? $claims['repo'] ?? null;
			if ( ! $id ) {
				throw new ApiError( 'repository id is required', 422 );
			}
			if ( isset( $query['default_branch'] ) && ! isset( $body['default_branch'], $body['defaultBranch'] ) ) {
				$body['default_branch'] = $query['default_branch'];
			}
			$repo = $this->store->create_repo( $id, $body );
			$this->json( $response, 200, $this->repo_creation_response( $request, $repo ) );
			return;
		}

		if ( 'repos' !== ( $parts[0] ?? '' ) || ! isset( $parts[1] ) ) {
			throw new ApiError( 'not found', 404 );
		}

		list( $repo, $rest ) = $this->split_repo_resource( array_slice( $parts, 1 ) );

		if ( empty( $rest ) ) {
			if ( 'GET' === $method ) {
				$this->authenticate( $request, $repo, 'git:read' );
				$this->json( $response, 200, $this->store->repo_record( $repo ) );
				return;
			}
			if ( 'PATCH' === $method || 'PUT' === $method ) {
				$this->authenticate( $request, $repo, 'repo:write' );
				if ( 'PATCH' === $method ) {
					$this->validate_json_request_body( 'update_repo', $body );
				}
				$this->json( $response, 200, $this->store->update_repo( $repo, $body ) );
				return;
			}
			if ( 'DELETE' === $method ) {
				$this->authenticate( $request, $repo, 'repo:write' );
				$this->json( $response, 200, $this->store->delete_repo( $repo ) );
				return;
			}
		}

		$resource = $rest[0] ?? '';
		if ( 'branches' === $resource ) {
			$this->handle_branches( $request, $response, $repo, array_slice( $rest, 1 ), $query, $body );
			return;
		}
		if ( 'merge' === $resource ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$this->validate_json_request_body( 'merge_branch', $body );
			$source_branch = $body['sourceBranch'] ?? $body['source_branch'] ?? $body['source'] ?? null;
			$target_branch = $body['targetBranch'] ?? $body['target_branch'] ?? $body['target'] ?? null;
			if ( ! is_string( $source_branch ) || '' === trim( $source_branch ) ) {
				throw new ApiError( 'merge source_branch is required', 400 );
			}
			if ( ! is_string( $target_branch ) || '' === trim( $target_branch ) ) {
				throw new ApiError( 'merge target_branch is required', 400 );
			}
			if ( ! isset( $body['strategy'] ) || ! is_string( $body['strategy'] ) || '' === trim( $body['strategy'] ) ) {
				throw new ApiError( 'merge strategy is required', 400 );
			}
			$target_ephemeral = $this->bool_value( $body['target_is_ephemeral'] ?? $body['targetIsEphemeral'] ?? false );
			$this->enforce_ref_policy_for_payload( $claims, $body, $repo, $this->branch_ref( $target_branch, $target_ephemeral ), null, null );
			try {
				$this->json( $response, 200, $this->store->merge_branch( $repo, $source_branch, $target_branch, $body ) );
			} catch ( ApiError $e ) {
				if ( 409 === (int) $e->status_code ) {
					$this->json( $response, 409, array( 'error' => $e->getMessage() ) );
					return;
				}
				throw $e;
			}
			return;
		}
		if ( 'promote-ephemeral-branch' === $resource ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$source_branch = $body['sourceBranch'] ?? $body['source_branch'] ?? $body['branch'] ?? $body['name'] ?? null;
			$target_branch = $body['targetBranch'] ?? $body['target_branch'] ?? $source_branch;
			$this->enforce_ref_policy_for_payload( $claims, $body, $repo, $this->branch_ref( $target_branch, false ), null, null );
			$this->json( $response, 200, $this->store->promote_ephemeral_branch( $repo, $source_branch, $target_branch, $body ) );
			return;
		}
		if ( 'commits' === $resource || 'commit' === $resource || 'diff' === $resource || 'diff-commit' === $resource || 'commit-pack' === $resource || 'reset-commits' === $resource || 'restore-commit' === $resource ) {
			$this->handle_commits( $request, $response, $repo, $resource, array_slice( $rest, 1 ), $query, $body );
			return;
		}
		if ( 'files' === $resource || 'file' === $resource || 'archive' === $resource || 'grep' === $resource || 'blame' === $resource || 'head-file' === $resource || 'list-files-metadata' === $resource ) {
			$this->handle_files( $request, $response, $repo, $resource, array_slice( $rest, 1 ), $query, $body );
			return;
		}
		if ( 'tags' === $resource ) {
			$this->handle_tags( $request, $response, $repo, array_slice( $rest, 1 ), $query, $body );
			return;
		}
		if ( 'notes' === $resource || 'notes-read' === $resource || 'notes-write' === $resource || 'notes-delete' === $resource ) {
			$this->handle_notes( $request, $response, $repo, array_slice( $rest, 1 ), $body, $query );
			return;
		}
		if ( 'credentials' === $resource || 'git-credentials' === $resource ) {
			$this->handle_credentials( $request, $response, $repo, array_slice( $rest, 1 ), $body );
			return;
		}
		if ( 'pull-upstream' === $resource ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$this->validate_json_request_body( 'pull_upstream', $body );
			$ref = $body['ref'] ?? $query['ref'] ?? null;
			if ( $ref ) {
				$this->enforce_ref_policy_for_payload( $claims, array_merge( $query, $body ), $repo, $this->branch_ref( $ref, false ), null, null );
			}
			$this->store->pull_upstream( $repo, array_merge( $query, $body ) );
			$this->json( $response, 202, array( 'message' => 'Repository sync initiated successfully' ) );
			return;
		}
		if ( 'unset-base-repo' === $resource || 'base' === $resource ) {
			$this->authenticate( $request, $repo, 'repo:write' );
			if ( 'base' === $resource && 'DELETE' !== $method ) {
				throw new ApiError( 'not found', 404 );
			}
			$this->store->unset_base_repo( $repo );
			$this->json( $response, 200, array( 'message' => 'repository detached' ) );
			return;
		}

		throw new ApiError( 'not found', 404 );
	}

	private function handle_legacy_api_request( IncomingRequest $request, ResponseWriteStream $response, $parts, $query, $body ) {
		$method = strtoupper( $request->method );
		if ( array( 'repos' ) === $parts && 'GET' === $method ) {
			$claims = $this->authenticate( $request, null, 'org:read' );
			unset( $claims );
			$this->json( $response, 200, $this->store->list_repos( $query ) );
			return;
		}
		if ( array( 'repos' ) === $parts && 'POST' === $method ) {
			$claims = $this->authenticate( $request, $body['id'] ?? null, 'repo:write' );
			$id     = $body['id'] ?? $body['repo'] ?? $claims['repo'] ?? null;
			if ( ! $id ) {
				throw new ApiError( 'repository id is required', 422 );
			}
			if ( isset( $query['default_branch'] ) && ! isset( $body['default_branch'], $body['defaultBranch'] ) ) {
				$body['default_branch'] = $query['default_branch'];
			}
			$repo = $this->store->create_repo( $id, $body );
			$this->json( $response, 200, $this->repo_creation_response( $request, $repo ) );
			return;
		}
		if ( array( 'repo' ) === $parts && 'GET' === $method ) {
			$repo = $this->legacy_repo_id( $request, $query, $body, 'git:read' );
			$this->json( $response, 200, $this->store->repo_record( $repo ) );
			return;
		}
		if ( array( 'repo' ) === $parts && ( 'PATCH' === $method || 'PUT' === $method ) ) {
			$repo = $this->legacy_repo_id( $request, $query, $body, 'repo:write' );
			$this->json( $response, 200, $this->store->update_repo( $repo, $body ) );
			return;
		}

		if ( 'repos' !== ( $parts[0] ?? '' ) ) {
			throw new ApiError( 'not found', 404 );
		}

		$resource = $parts[1] ?? '';
		if ( 'delete' === $resource && 'DELETE' === $method ) {
			$repo = $this->legacy_repo_id( $request, $query, $body, 'repo:write' );
			$this->json( $response, 200, $this->store->delete_repo( $repo ) );
			return;
		}
		if ( 'base' === $resource && 'DELETE' === $method ) {
			$repo = $this->legacy_repo_id( $request, $query, $body, 'repo:write' );
			$this->store->unset_base_repo( $repo );
			$this->json( $response, 200, array( 'message' => 'repository detached' ) );
			return;
		}

		$scope = 'git:write';
		if (
			in_array( $resource, array( 'archive', 'blame', 'commit', 'diff', 'file', 'files', 'grep', 'head-file', 'list-files-metadata' ), true ) ||
			( in_array( $resource, array( 'branches', 'commits', 'tags', 'notes' ), true ) && in_array( $method, array( 'GET', 'HEAD' ), true ) )
		) {
			$scope = 'git:read';
		}
		if ( 'git-credentials' === $resource || 'credentials' === $resource ) {
			$scope = 'repo:write';
		}
		$repo = $this->legacy_repo_id( $request, $query, $body, $scope );

		if ( 'branches' === $resource ) {
			$this->handle_branches( $request, $response, $repo, array_slice( $parts, 2 ), $query, $body );
			return;
		}
		if ( 'merge' === $resource ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$target_branch = $body['targetBranch'] ?? $body['target_branch'] ?? $body['target'] ?? 'main';
			$target_ephemeral = $this->bool_value( $body['target_is_ephemeral'] ?? $body['targetIsEphemeral'] ?? false );
			$this->enforce_ref_policy( $claims, $repo, $this->branch_ref( $target_branch, $target_ephemeral ), null, null );
			try {
				$this->json( $response, 200, $this->store->merge_branch( $repo, $body['sourceBranch'] ?? $body['source_branch'] ?? $body['source'] ?? null, $target_branch, $body ) );
			} catch ( ApiError $e ) {
				if ( 409 === (int) $e->status_code ) {
					$this->json( $response, 409, array( 'error' => $e->getMessage() ) );
					return;
				}
				throw $e;
			}
			return;
		}
		if ( in_array( $resource, array( 'commits', 'commit', 'diff', 'diff-commit', 'commit-pack', 'reset-commits', 'restore-commit' ), true ) ) {
			$this->handle_commits( $request, $response, $repo, $resource, array_slice( $parts, 2 ), $query, $body );
			return;
		}
		if ( in_array( $resource, array( 'files', 'file', 'archive', 'grep', 'blame', 'head-file', 'list-files-metadata' ), true ) ) {
			$this->handle_files( $request, $response, $repo, $resource, array_slice( $parts, 2 ), $query, $body );
			return;
		}
		if ( 'tags' === $resource ) {
			$this->handle_tags( $request, $response, $repo, array_slice( $parts, 2 ), $query, $body );
			return;
		}
		if ( 'notes' === $resource || 'notes-read' === $resource || 'notes-write' === $resource || 'notes-delete' === $resource ) {
			$this->handle_notes( $request, $response, $repo, array_slice( $parts, 2 ), $body, $query );
			return;
		}
		if ( 'credentials' === $resource || 'git-credentials' === $resource ) {
			$this->handle_credentials( $request, $response, $repo, array_slice( $parts, 2 ), $body );
			return;
		}
		if ( 'pull-upstream' === $resource ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$ref = $body['ref'] ?? $query['ref'] ?? null;
			if ( $ref ) {
				$this->enforce_ref_policy( $claims, $repo, $this->branch_ref( $ref, false ), null, null );
			}
			$this->store->pull_upstream( $repo, array_merge( $query, $body ) );
			$this->json( $response, 202, array( 'message' => 'Repository sync initiated successfully' ) );
			return;
		}

		throw new ApiError( 'not found', 404 );
	}

	private function legacy_repo_id( IncomingRequest $request, $query, $body, $scope ) {
		$claims = $this->authenticate( $request, null, $scope );
		$repo   = $body['repo'] ?? $body['repo_id'] ?? $body['repository'] ?? $body['repo_name'] ?? $query['repo'] ?? $query['repo_id'] ?? $query['repository'] ?? $query['repo_name'] ?? $query['id'] ?? $claims['repo'] ?? null;
		if ( ! $repo ) {
			throw new ApiError( 'repository id is required', 422 );
		}

		return $repo;
	}

	private function handle_branches( IncomingRequest $request, ResponseWriteStream $response, $repo, $parts, $query, $body ) {
		$method = strtoupper( $request->method );
		if ( 'GET' === $method && empty( $parts ) ) {
			$this->authenticate( $request, $repo, 'git:read' );
			$this->json( $response, 200, $this->store->list_branches( $repo, $query ) );
			return;
		}
		if ( 'GET' === $method && isset( $parts[0] ) && 'diff' === $parts[0] ) {
			$this->authenticate( $request, $repo, 'git:read' );
			$branch = $query['head'] ?? $query['branch'] ?? null;
			if ( ! is_string( $branch ) || '' === trim( $branch ) ) {
				throw new ApiError( 'branch query parameter is required', 400 );
			}
			$this->json( $response, 200, $this->store->get_commit_diff( $repo, $branch, $query['base'] ?? $query['baseBranch'] ?? null, array_merge( $query, array( 'response_shape' => 'branch_diff' ) ) ) );
			return;
		}
		if ( 'POST' === $method && ( empty( $parts ) || ( isset( $parts[0] ) && 'create' === $parts[0] ) ) ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			if ( isset( $parts[0] ) && 'create' === $parts[0] ) {
				$this->validate_json_request_body( 'create_branch', $body );
			}
			$name = $body['name'] ?? $body['branch'] ?? $body['targetBranch'] ?? $body['target_branch'] ?? null;
			if ( ! is_string( $name ) || '' === trim( $name ) ) {
				throw new ApiError( 'branch target_branch is required', 400 );
			}
			$target_ephemeral = $this->bool_value( $body['target_is_ephemeral'] ?? $body['targetIsEphemeral'] ?? $body['ephemeral'] ?? false );
			$this->enforce_ref_policy_for_payload( $claims, $body, $repo, $this->branch_ref( $name, $target_ephemeral ), null, null );
			$this->json( $response, 200, $this->store->create_branch( $repo, $name, $body['from'] ?? $body['fromRef'] ?? $body['baseRef'] ?? $body['base_ref'] ?? null, $body ) );
			return;
		}
		if ( 'DELETE' === $method && empty( $parts ) ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$this->validate_json_request_body( 'delete_branch', $body );
			$name = $query['name'] ?? $query['branch'] ?? $query['targetBranch'] ?? $query['target_branch'] ?? $body['name'] ?? $body['branch'] ?? null;
			if ( ! is_string( $name ) || '' === trim( $name ) ) {
				throw new ApiError( 'branch name is required', 400 );
			}
			$target_ephemeral = $this->bool_value( $query['target_is_ephemeral'] ?? $query['targetIsEphemeral'] ?? $query['ephemeral'] ?? $body['target_is_ephemeral'] ?? $body['targetIsEphemeral'] ?? $body['ephemeral'] ?? false );
			$this->enforce_ref_policy_for_payload( $claims, array_merge( $query, $body ), $repo, $this->branch_ref( $name, $target_ephemeral ), null, null );
			$this->json( $response, 200, $this->store->delete_branch( $repo, $name, array_merge( $query, $body ) ) );
			return;
		}
		if ( 'DELETE' === $method && isset( $parts[0] ) ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$name = rawurldecode( $parts[0] );
			$target_ephemeral = $this->bool_value( $query['target_is_ephemeral'] ?? $query['targetIsEphemeral'] ?? $query['ephemeral'] ?? false );
			$this->enforce_ref_policy_for_payload( $claims, $query, $repo, $this->branch_ref( $name, $target_ephemeral ), null, null );
			$this->json( $response, 200, $this->store->delete_branch( $repo, $name, $query ) );
			return;
		}
		if ( 'POST' === $method && isset( $parts[0], $parts[1] ) && 'merge' === $parts[1] ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$target_branch = $body['targetBranch'] ?? $body['target_branch'] ?? $body['target'] ?? 'main';
			$target_ephemeral = $this->bool_value( $body['target_is_ephemeral'] ?? $body['targetIsEphemeral'] ?? false );
			$this->enforce_ref_policy_for_payload( $claims, $body, $repo, $this->branch_ref( $target_branch, $target_ephemeral ), null, null );
			$this->json( $response, 200, $this->store->merge_branch( $repo, rawurldecode( $parts[0] ), $target_branch, $body ) );
			return;
		}
		throw new ApiError( 'not found', 404 );
	}

	private function handle_commits( IncomingRequest $request, ResponseWriteStream $response, $repo, $resource, $parts, $query, $body ) {
		$method = strtoupper( $request->method );
		if ( 'GET' === $method && 'commit' === $resource ) {
			$this->authenticate( $request, $repo, 'git:read' );
			$sha = $query['sha'] ?? $query['ref'] ?? $query['commitSha'] ?? $query['commit_sha'] ?? null;
			if ( ! is_string( $sha ) || '' === trim( $sha ) ) {
				throw new ApiError( 'commit sha is required', 400 );
			}
			$this->json( $response, 200, array( 'commit' => $this->store->get_commit( $repo, $sha, $query ) ) );
			return;
		}
		if ( 'GET' === $method && 'diff' === $resource ) {
			$this->authenticate( $request, $repo, 'git:read' );
			$sha = $query['head'] ?? $query['sha'] ?? null;
			if ( ! is_string( $sha ) || '' === trim( $sha ) ) {
				throw new ApiError( 'diff sha is required', 400 );
			}
			$this->json( $response, 200, $this->store->get_commit_diff( $repo, $sha, $query['base'] ?? $query['baseSha'] ?? $query['base_sha'] ?? null, array_merge( $query, array( 'response_shape' => 'commit_diff' ) ) ) );
			return;
		}
		if ( 'GET' === $method && 'commits' === $resource && isset( $parts[0], $parts[1] ) && 'diff' === $parts[1] ) {
			$this->authenticate( $request, $repo, 'git:read' );
			$this->json( $response, 200, $this->store->get_commit_diff( $repo, rawurldecode( $parts[0] ), $query['base'] ?? $query['baseSha'] ?? $query['base_sha'] ?? null, $query ) );
			return;
		}
		if ( 'GET' === $method && 'commits' === $resource && isset( $parts[0] ) && 'branch-diff' === $parts[0] ) {
			$this->authenticate( $request, $repo, 'git:read' );
			$this->json( $response, 200, $this->store->get_commit_diff( $repo, $query['head'] ?? $query['branch'] ?? null, $query['base'] ?? $query['baseBranch'] ?? null, $query ) );
			return;
		}
		if ( 'GET' === $method && 'commits' === $resource && isset( $query['head'] ) ) {
			$this->authenticate( $request, $repo, 'git:read' );
			$this->json( $response, 200, $this->store->get_commit_diff( $repo, $query['head'], $query['base'] ?? $query['baseSha'] ?? $query['base_sha'] ?? null, $query ) );
			return;
		}
		if ( 'GET' === $method && 'commits' === $resource && empty( $parts ) ) {
			$this->authenticate( $request, $repo, 'git:read' );
			$this->json( $response, 200, $this->store->list_commits( $repo, $query ) );
			return;
		}
		if ( 'GET' === $method && 'commits' === $resource && isset( $parts[0] ) ) {
			$this->authenticate( $request, $repo, 'git:read' );
			$this->json( $response, 200, $this->store->get_commit( $repo, rawurldecode( $parts[0] ), $query ) );
			return;
		}
		if ( 'POST' === $method && ( 'restore-commit' === $resource || ( 'commits' === $resource && isset( $parts[0] ) && 'restore' === $parts[0] ) ) ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$metadata = $this->commit_request_metadata( $body );
			$target_branch = $metadata['targetBranch'] ?? $metadata['target_branch'] ?? null;
			if ( $target_branch ) {
				$this->enforce_ref_policy_for_payload( $claims, $metadata, $repo, $this->branch_ref( $target_branch, $this->bool_value( $metadata['target_is_ephemeral'] ?? $metadata['targetIsEphemeral'] ?? $metadata['ephemeral'] ?? false ) ), null, null );
			}
			$this->json( $response, 201, $this->store->restore_commit( $repo, $metadata['commitSha'] ?? $metadata['commit_sha'] ?? $metadata['sha'] ?? null, $target_branch, $metadata ) );
			return;
		}
		if ( 'POST' === $method && 'reset-commits' === $resource ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$target_branch = $body['targetBranch'] ?? $body['target_branch'] ?? null;
			if ( $target_branch ) {
				$this->enforce_ref_policy_for_payload( $claims, $body, $repo, $this->branch_ref( $target_branch, $this->bool_value( $body['target_is_ephemeral'] ?? $body['targetIsEphemeral'] ?? $body['ephemeral'] ?? false ) ), null, null );
			}
			$this->json( $response, 200, $this->store->reset_commits( $repo, $body['commitSha'] ?? $body['commit_sha'] ?? $body['sha'] ?? null, $body['targetBranch'] ?? $body['target_branch'] ?? null, $body ) );
			return;
		}
		if ( 'POST' === $method && 'diff-commit' === $resource ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$this->enforce_commit_policy( $claims, $repo, $body );
			$this->json( $response, 201, $this->store->create_commit_from_diff( $repo, $body ) );
			return;
		}
		if ( 'POST' === $method && 'commit-pack' === $resource ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$this->enforce_commit_policy( $claims, $repo, $body );
			$this->json( $response, 201, $this->store->create_commit_from_pack( $repo, $body ) );
			return;
		}
		if ( 'POST' === $method ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$this->enforce_commit_policy( $claims, $repo, $body );
			$this->json( $response, 201, $this->store->create_commit_from_files( $repo, $body ) );
			return;
		}
		throw new ApiError( 'not found', 404 );
	}

	private function handle_files( IncomingRequest $request, ResponseWriteStream $response, $repo, $resource, $parts, $query, $body ) {
		$method = strtoupper( $request->method );
		$this->authenticate( $request, $repo, 'git:read' );
		if ( 'file' === $resource && ( 'GET' === $method || 'HEAD' === $method ) ) {
			if ( ! isset( $query['path'] ) || ! is_string( $query['path'] ) || '' === trim( $query['path'] ) ) {
				throw new ApiError( 'file path is required', 400 );
			}
			$this->stream_file( $request, $response, $repo, $query['path'], $query, 'HEAD' === $method );
			return;
		}
		if ( ( 'head-file' === $resource || 'files' === $resource ) && 'HEAD' === $method && isset( $query['path'] ) ) {
			$this->stream_file( $request, $response, $repo, $query['path'], $query, true );
			return;
		}
		if ( 'head-file' === $resource && 'GET' === $method ) {
			$this->json( $response, 200, $this->store->head_file( $repo, $query['path'] ?? '', $query ) );
			return;
		}
		if ( ( 'list-files-metadata' === $resource || 'files' === $resource ) && 'GET' === $method && ( 'list-files-metadata' === $resource || ( isset( $parts[0] ) && 'metadata' === $parts[0] ) ) ) {
			$this->json( $response, 200, $this->store->list_files_metadata( $repo, $query ) );
			return;
		}
		if ( 'files' === $resource && 'GET' === $method ) {
			$this->json( $response, 200, $this->store->list_files( $repo, $query ) );
			return;
		}
		if ( 'grep' === $resource && ( 'GET' === $method || 'POST' === $method ) ) {
			$options = array_merge( $query, $body );
			if ( 'POST' === $method ) {
				$this->validate_json_request_body( 'grep', $body );
				if ( ! isset( $options['rev'] ) || ! is_string( $options['rev'] ) || '' === trim( $options['rev'] ) ) {
					throw new ApiError( 'grep rev is required', 400 );
				}
				if ( ! isset( $body['query'] ) || ! is_array( $body['query'] ) || ! isset( $body['query']['pattern'] ) || ! is_string( $body['query']['pattern'] ) || '' === trim( $body['query']['pattern'] ) ) {
					throw new ApiError( 'grep query.pattern is required', 400 );
				}
			}
			$pattern = null;
			if ( isset( $body['query'] ) && is_array( $body['query'] ) ) {
				$pattern = $body['query']['pattern'] ?? null;
			}
			$pattern = $pattern ?? $body['query'] ?? $body['q'] ?? $body['pattern'] ?? $query['q'] ?? $query['pattern'] ?? '';
			$this->json( $response, 200, $this->store->grep( $repo, $pattern, $options ), array( 'X-Cache' => 'MISS' ) );
			return;
		}
		if ( 'archive' === $resource && ( 'GET' === $method || 'POST' === $method ) ) {
			$options = array_merge( $query, $body );
			if ( 'POST' === $method ) {
				$this->validate_json_request_body( 'archive', $body );
			}
			if ( 'POST' === $method && ( ! isset( $options['ref'] ) || ! is_string( $options['ref'] ) || '' === trim( $options['ref'] ) ) ) {
				throw new ApiError( 'archive ref is required', 400 );
			}
			$archive = $this->store->archive( $repo, $options );
			$response->send_http_code( 200 );
			$response->send_header( 'Content-Type', 'application/gzip' );
			$response->send_header( 'Cache-Control', 'no-store' );
			$response->send_header( 'Content-Disposition', 'attachment; filename="' . $this->archive_filename( $repo, $options ) . '"' );
			$response->send_header( 'Content-Length', strlen( $archive ) );
			$response->append_bytes( $archive );
			$response->close_writing();
			return;
		}
		if ( 'blame' === $resource && 'GET' === $method ) {
			if ( ! isset( $query['path'] ) || ! is_string( $query['path'] ) || '' === trim( $query['path'] ) ) {
				throw new ApiError( 'blame path is required', 400 );
			}
			$this->json( $response, 200, $this->store->blame( $repo, $query['path'], $query ) );
			return;
		}
		unset( $body );
		throw new ApiError( 'not found', 404 );
	}

	private function handle_tags( IncomingRequest $request, ResponseWriteStream $response, $repo, $parts, $query, $body ) {
		$method = strtoupper( $request->method );
		if ( 'GET' === $method ) {
			$this->authenticate( $request, $repo, 'git:read' );
			$this->json( $response, 200, $this->store->list_tags( $repo, $query ) );
			return;
		}
		if ( 'POST' === $method ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$this->validate_json_request_body( 'create_tag', $body );
			if ( ! isset( $body['name'] ) || ! is_string( $body['name'] ) || '' === trim( $body['name'] ) ) {
				throw new ApiError( 'tag name is required', 400 );
			}
			if ( ! isset( $body['target'] ) || ! is_string( $body['target'] ) || '' === trim( $body['target'] ) ) {
				throw new ApiError( 'tag target is required', 400 );
			}
			$this->enforce_ref_policy_for_payload( $claims, $body, $repo, 'refs/tags/' . $body['name'], null, null );
			$this->json( $response, 200, $this->store->create_tag( $repo, $body['name'], $body['target'], $body ) );
			return;
		}
		if ( 'DELETE' === $method && ( isset( $parts[0] ) || isset( $body['name'] ) || isset( $query['name'] ) ) ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$name = isset( $parts[0] ) ? rawurldecode( $parts[0] ) : ( $body['name'] ?? $query['name'] );
			$this->enforce_ref_policy_for_payload( $claims, array_merge( $query, $body ), $repo, 'refs/tags/' . $name, null, null );
			$this->json( $response, 200, $this->store->delete_tag( $repo, $name ) );
			return;
		}
		throw new ApiError( 'not found', 404 );
	}

	private function handle_notes( IncomingRequest $request, ResponseWriteStream $response, $repo, $parts, $body, $query = array() ) {
		$method = strtoupper( $request->method );
		$sha    = rawurldecode( $parts[0] ?? ( $body['sha'] ?? $body['commitSha'] ?? $body['commit_sha'] ?? $query['sha'] ?? $query['commitSha'] ?? $query['commit_sha'] ?? '' ) );
		if ( 'GET' === $method ) {
			$this->authenticate( $request, $repo, 'git:read' );
			if ( ! is_string( $sha ) || '' === trim( $sha ) ) {
				throw new ApiError( 'note sha is required', 400 );
			}
			$this->json( $response, 200, $this->store->note( $repo, $sha ) );
			return;
		}
		if ( 'POST' === $method || 'PUT' === $method || 'PATCH' === $method ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			if ( 'POST' === $method ) {
				$this->validate_json_request_body( 'notes_write', $body );
			}
			if ( ! is_string( $sha ) || '' === trim( $sha ) ) {
				throw new ApiError( 'note sha is required', 400 );
			}
			$this->enforce_ref_policy_for_payload( $claims, $body, $repo, 'refs/notes/commits', null, null );
			$action = strtolower( (string) ( $body['action'] ?? '' ) );
			if ( 'remove' === $action || 'delete' === $action ) {
				$this->json( $response, 201, $this->store->delete_note( $repo, $sha, $body ) );
				return;
			}
			$append = 'append' === $action || ( empty( $action ) && $this->bool_value( $body['append'] ?? false ) );
			$this->json( $response, 201, $this->store->note( $repo, $sha, $body['content'] ?? $body['note'] ?? '', $append, $body ) );
			return;
		}
		if ( 'DELETE' === $method ) {
			$claims = $this->authenticate( $request, $repo, 'git:write' );
			$this->validate_json_request_body( 'notes_delete', $body );
			if ( ! is_string( $sha ) || '' === trim( $sha ) ) {
				throw new ApiError( 'note sha is required', 400 );
			}
			$this->enforce_ref_policy_for_payload( $claims, $body, $repo, 'refs/notes/commits', null, null );
			$this->json( $response, 201, $this->store->delete_note( $repo, $sha, $body ) );
			return;
		}
		throw new ApiError( 'not found', 404 );
	}

	private function handle_credentials( IncomingRequest $request, ResponseWriteStream $response, $repo, $parts, $body ) {
		$method = strtoupper( $request->method );
		$this->authenticate( $request, $repo, 'repo:write' );
		$name = isset( $parts[0] ) ? rawurldecode( $parts[0] ) : ( $body['id'] ?? $body['name'] ?? null );
		if ( 'DELETE' === $method ) {
			if ( ! $name ) {
				throw new ApiError( 'credential id is required', 422 );
			}
			$this->store->credential( $repo, $name, null );
			$response->send_http_code( 204 );
			$response->close_writing();
			return;
		}
		if ( 'POST' === $method ) {
			$this->validate_json_request_body( 'create_generic_git_credential', $body );
			$this->json( $response, 201, $this->store->credential( $repo, $name, $body ) );
			return;
		}
		if ( 'PUT' === $method || 'PATCH' === $method ) {
			if ( 'PUT' === $method ) {
				$this->validate_json_request_body( 'update_generic_git_credential', $body );
			}
			if ( ! $name ) {
				throw new ApiError( 'credential id is required', 422 );
			}
			$this->json( $response, 200, $this->store->credential( $repo, $name, $body ) );
			return;
		}
		throw new ApiError( 'not found', 404 );
	}

	private function handle_git_request( IncomingRequest $request, ResponseWriteStream $response ) {
		$request_path = $request->get_parsed_url()->pathname;
		$repo_id = $this->repo_from_git_path( $request_path );
		$namespace = $this->namespace_from_git_path( $request_path );
		$scope   = 'GET' === strtoupper( $request->method ) ? 'git:read' : 'git:write';
		$claims  = $this->authenticate( $request, $repo_id, $scope );
		$endpoint = new GitEndpoint(
			$this->store->get_repo( $repo_id ),
			array(
				'ref_namespace_prefix' => 'ephemeral' === $namespace ? 'refs/ephemeral/heads' : null,
				'ref_update_validator' => function ( $ref_name, $old_oid, $new_oid, $repository ) use ( $claims, $namespace, $repo_id ) {
					$policy_ref = $ref_name;
					if ( 'ephemeral' === $namespace && 0 === strpos( $ref_name, 'refs/heads/' ) ) {
						$policy_ref = 'refs/namespaces/ephemeral/' . $ref_name;
					}
					return $this->validate_ref_update_policy( $claims, $policy_ref, $old_oid, $new_oid, $repository, $repo_id );
				},
			)
		);
		$path     = $this->git_service_path( $request_path );
		$query    = ltrim( $request->get_parsed_url()->search ?? '', '?' );
		if ( $query ) {
			$path .= '?' . $query;
		}
		$result = $endpoint->handle_request( $path, $request->body_stream ? $request->body_stream->consume_all() : '', $response );
		if ( is_array( $result ) && '/git-receive-pack' === $path ) {
			$updates = $result['updates'] ?? array( $result );
			foreach ( $updates as $update ) {
				$this->store->dispatch_push_webhooks( $repo_id, $update['ref'] ?? null, $update['before'] ?? null, $update['after'] ?? null );
				if ( 'default' === $namespace ) {
					$this->store->push_upstream( $repo_id, $update['ref'] ?? null );
				}
				if ( 'import' === $namespace ) {
					$this->store->mark_import_archival_queued( $repo_id, $update );
				}
			}
		}
	}

	private function handle_lfs_request( IncomingRequest $request, ResponseWriteStream $response ) {
		$repo_id = $this->repo_from_git_path( $request->get_parsed_url()->pathname );
		$method  = strtoupper( $request->method );
		$path    = $request->get_parsed_url()->pathname;
		if ( false !== strpos( $path, '/objects/batch' ) ) {
			if ( 'POST' !== $method ) {
				throw new ApiError( 'lfs method not implemented', 501 );
			}
			$body = $this->json_body( $request );
			$this->authenticate( $request, $repo_id, ( $body['operation'] ?? 'download' ) === 'upload' ? 'git:write' : 'git:read' );
			$base = preg_replace( '#/objects/batch$#', '', $this->request_base_url( $request ) . $path );
			$this->lfs_json( $response, 200, $this->store->lfs_batch( $repo_id, $body['operation'] ?? 'download', $body['objects'] ?? array(), $base, $body ) );
			return;
		}
		if ( preg_match( '#/locks(?:/[^/]+/unlock|/verify)?$#', $path ) ) {
			$claims = $this->authenticate( $request, $repo_id, 'GET' === $method ? 'git:read' : 'git:write' );
			$owner  = $this->lfs_lock_owner( $claims );
			if ( preg_match( '#/locks/([^/]+)/unlock$#', $path, $matches ) ) {
				if ( 'POST' !== $method ) {
					throw new ApiError( 'lfs method not implemented', 501 );
				}
				$this->lfs_json( $response, 200, $this->store->unlock_lfs_lock( $repo_id, rawurldecode( $matches[1] ), $owner, $this->json_body( $request ) ) );
				return;
			}
			if ( preg_match( '#/locks/verify$#', $path ) ) {
				if ( 'POST' !== $method ) {
					throw new ApiError( 'lfs method not implemented', 501 );
				}
				$this->lfs_json( $response, 200, $this->store->verify_lfs_locks( $repo_id, $owner, $this->json_body( $request ) ) );
				return;
			}
			if ( preg_match( '#/locks$#', $path ) ) {
				if ( 'GET' === $method ) {
					$this->lfs_json( $response, 200, $this->store->list_lfs_locks( $repo_id, $this->parse_query_string( $request->get_parsed_url()->search ?? '' ) ) );
					return;
				}
				if ( 'POST' === $method ) {
					$this->lfs_json( $response, 201, $this->store->create_lfs_lock( $repo_id, $this->json_body( $request ), $owner ) );
					return;
				}
			}
			throw new ApiError( 'lfs method not implemented', 501 );
		}
		if ( preg_match( '#/objects/([0-9a-f]{64})$#', $path, $matches ) ) {
			if ( 'PUT' === $method ) {
				$this->authenticate( $request, $repo_id, 'git:write' );
				$this->store->put_lfs_object( $repo_id, $matches[1], $request->body_stream ? $request->body_stream->consume_all() : '' );
				$response->send_http_code( 200 );
				$response->close_writing();
				return;
			}
			if ( 'GET' === $method ) {
				$this->authenticate( $request, $repo_id, 'git:read' );
				$bytes = $this->store->get_lfs_object( $repo_id, $matches[1] );
				$response->send_http_code( 200 );
				$response->send_header( 'Content-Type', 'application/octet-stream' );
				$response->send_header( 'Content-Length', strlen( $bytes ) );
				$response->append_bytes( $bytes );
				$response->close_writing();
				return;
			}
			if ( 'HEAD' === $method ) {
				$this->authenticate( $request, $repo_id, 'git:read' );
				$metadata = $this->store->get_lfs_object_metadata( $repo_id, $matches[1] );
				$response->send_http_code( 200 );
				$response->send_header( 'Content-Type', 'application/octet-stream' );
				$response->send_header( 'Content-Length', $metadata['size'] );
				$response->close_writing();
				return;
			}
			$this->authenticate( $request, $repo_id, in_array( $method, array( 'GET', 'HEAD' ), true ) ? 'git:read' : 'git:write' );
			throw new ApiError( 'lfs method not implemented', 501 );
		}
		throw new ApiError( 'not found', 404 );
	}

	private function authenticate( IncomingRequest $request, $repo, $scope ) {
		$token = $this->bearer_token( $request );
		if ( ! $token ) {
			throw new PhpGitServerException( 'missing token' );
		}
		if ( ! empty( $this->options['public_keys'] ) ) {
			return Jwt::verify( $token, $this->options['public_keys'], array( 'repo' => $repo, 'scope' => $scope ) );
		}
		if ( ! $this->options['allow_unverified_tokens'] ) {
			throw new PhpGitServerException( 'JWT public key is not configured' );
		}
		$claims = Jwt::decode_unverified( $token );
		Jwt::validate_claims( $claims, array( 'repo' => $repo, 'scope' => $scope ) );

		return $claims;
	}

	private function bearer_token( IncomingRequest $request ) {
		$authorization = $request->get_header( 'authorization' );
		if ( preg_match( '/^Bearer\s+(.+)$/i', $authorization ?? '', $matches ) ) {
			return trim( $matches[1] );
		}
		if ( preg_match( '/^Basic\s+(.+)$/i', $authorization ?? '', $matches ) ) {
			$decoded = base64_decode( $matches[1] );
			if ( 0 === strpos( $decoded, 't:' ) ) {
				return substr( $decoded, 2 );
			}
		}

		return null;
	}

	private function json_body( IncomingRequest $request ) {
		$content_length = $request->get_header( 'content-length' );
		$transfer_encoding = $request->get_header( 'transfer-encoding' );
		if ( null === $content_length && null === $transfer_encoding ) {
			return array();
		}
		if ( null !== $content_length && 0 === (int) $content_length ) {
			return array();
		}
		$raw = $request->body_stream ? $request->body_stream->consume_all() : '';
		if ( '' === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( is_array( $decoded ) ) {
			return $decoded;
		}

		$lines = array();
		foreach ( preg_split( "/\r\n|\n|\r/", $raw ) as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$decoded_line = json_decode( $line, true );
			if ( ! is_array( $decoded_line ) ) {
				throw new ApiError( 'invalid json body', 400 );
			}
			$lines[] = $decoded_line;
		}
		if ( empty( $lines ) ) {
			throw new ApiError( 'invalid json body', 400 );
		}

		return array( '_ndjson' => $lines );
	}

	private function index_request_schemas( $contracts ) {
		$schemas = array();
		if ( ! is_array( $contracts ) ) {
			return $schemas;
		}

		foreach ( $contracts as $contract ) {
			if ( ! is_array( $contract ) || empty( $contract['operationId'] ) || ! is_string( $contract['operationId'] ) ) {
				continue;
			}
			$json_schema = $contract['requestBody']['schemaByContentType']['application/json'] ?? null;
			if ( is_array( $json_schema ) ) {
				$schemas[ $contract['operationId'] ] = $json_schema;
			}
		}

		return $schemas;
	}

	private function validate_json_request_body( $operation_id, $body ) {
		if ( ! $this->validate_request_contracts || isset( $body['_ndjson'] ) || ! isset( $this->request_schemas[ $operation_id ] ) ) {
			return;
		}

		$errors = $this->validate_value_against_schema( $body, $this->request_schemas[ $operation_id ], 'body' );
		if ( ! empty( $errors ) ) {
			throw new ApiError( 'request body does not match API contract: ' . $errors[0], 400 );
		}
	}

	private function validate_value_against_schema( $value, $schema, $path ) {
		if ( ! is_array( $schema ) ) {
			return array();
		}

		$errors = array();
		if ( array_key_exists( 'type', $schema ) && ! $this->schema_type_matches( $value, $schema['type'] ) ) {
			return array( $path . ' expected ' . $this->schema_type_label( $schema['type'] ) );
		}
		if ( isset( $schema['enum'] ) && is_array( $schema['enum'] ) && ! in_array( '__legacy_name_redacted__', $schema['enum'], true ) && ! in_array( $value, $schema['enum'], true ) ) {
			$errors[] = $path . ' is not one of the allowed enum values';
		}
		if ( ( is_int( $value ) || is_float( $value ) ) && array_key_exists( 'minimum', $schema ) && $value < $schema['minimum'] ) {
			$errors[] = $path . ' is below minimum ' . $schema['minimum'];
		}
		if ( ( is_int( $value ) || is_float( $value ) ) && array_key_exists( 'maximum', $schema ) && $value > $schema['maximum'] ) {
			$errors[] = $path . ' is above maximum ' . $schema['maximum'];
		}

		$is_object_schema = isset( $schema['type'] ) && ( 'object' === $schema['type'] || ( is_array( $schema['type'] ) && in_array( 'object', $schema['type'], true ) ) );
		if ( is_array( $value ) && array_is_list( $value ) && ! $is_object_schema ) {
			if ( isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
				foreach ( $value as $index => $item ) {
					$errors = array_merge( $errors, $this->validate_value_against_schema( $item, $schema['items'], $path . '[' . $index . ']' ) );
				}
			}
			return $errors;
		}

		if ( is_array( $value ) ) {
			$properties = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();
			foreach ( $schema['required'] ?? array() as $required ) {
				if ( ! array_key_exists( $required, $value ) ) {
					$errors[] = $path . '.' . $required . ' is required';
				}
				if ( ! array_key_exists( $required, $properties ) ) {
					$properties[ $required ] = array();
				}
			}
			foreach ( $value as $key => $child ) {
				if ( array_key_exists( $key, $properties ) ) {
					$errors = array_merge( $errors, $this->validate_value_against_schema( $child, $properties[ $key ], $path . '.' . $key ) );
					continue;
				}
				$additional = $schema['additionalProperties'] ?? true;
				if ( false === $additional ) {
					$errors[] = $path . '.' . $key . ' is not allowed';
				} elseif ( is_array( $additional ) ) {
					$errors = array_merge( $errors, $this->validate_value_against_schema( $child, $additional, $path . '.' . $key ) );
				}
			}
		}

		return $errors;
	}

	private function schema_type_matches( $value, $type ) {
		if ( is_array( $type ) ) {
			foreach ( $type as $candidate ) {
				if ( $this->schema_type_matches( $value, $candidate ) ) {
					return true;
				}
			}
			return false;
		}
		if ( ! is_string( $type ) ) {
			return true;
		}

		switch ( $type ) {
			case 'array':
				return is_array( $value ) && array_is_list( $value );
			case 'boolean':
				return is_bool( $value );
			case 'integer':
				return is_int( $value );
			case 'null':
				return null === $value;
			case 'number':
				return is_int( $value ) || is_float( $value );
			case 'object':
				return is_array( $value ) && ( ! array_is_list( $value ) || empty( $value ) );
			case 'string':
				return is_string( $value );
		}

		return true;
	}

	private function schema_type_label( $type ) {
		if ( is_array( $type ) ) {
			return implode( '|', $type );
		}

		return is_string( $type ) ? $type : 'valid value';
	}

	private function parse_query_string( $search ) {
		$raw = ltrim( (string) $search, '?' );
		$query = array();
		parse_str( $raw, $query );
		if ( '' === $raw ) {
			return $query;
		}

		$repeated = array();
		foreach ( explode( '&', $raw ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$parts = explode( '=', $pair, 2 );
			$key   = rawurldecode( str_replace( '+', ' ', $parts[0] ) );
			if ( '' === $key || false !== strpos( $key, '[' ) ) {
				continue;
			}
			$value = rawurldecode( str_replace( '+', ' ', $parts[1] ?? '' ) );
			$repeated[ $key ][] = $value;
		}
		foreach ( $repeated as $key => $values ) {
			if ( count( $values ) > 1 ) {
				$query[ $key ] = $values;
			}
		}

		return $query;
	}

	private function stream_file( IncomingRequest $request, ResponseWriteStream $response, $repo, $path, $query, $headers_only ) {
		$file          = $this->store->get_file( $repo, $path, $query );
		$content       = $file['content'];
		$content_start = 0;
		$content_end   = strlen( $content ) - 1;
		$status        = 200;
		if ( $this->send_precondition_failed_if_stale( $request, $response, $file, $headers_only ) ) {
			return;
		}
		if ( $this->send_not_modified_if_fresh( $request, $response, $file ) ) {
			return;
		}
		$range         = $request->get_header( 'range' );
		if ( is_string( $range ) && $this->if_range_allows_range( $request, $file ) && preg_match( '/^bytes=(\d*)-(\d*)$/', $range, $matches ) ) {
			$start = '' === $matches[1] ? null : (int) $matches[1];
			$end   = '' === $matches[2] ? null : (int) $matches[2];
			if ( null === $start && null !== $end ) {
				if ( 0 >= $end ) {
					$this->send_range_not_satisfiable( $response, $file, strlen( $content ), $headers_only );
					return;
				}
				$start = max( 0, strlen( $content ) - $end );
				$end   = strlen( $content ) - 1;
			}
			if ( null !== $start ) {
				$content_start = $start;
				$content_end   = null === $end ? strlen( $content ) - 1 : min( $end, strlen( $content ) - 1 );
				if ( $content_start > $content_end || $content_start >= strlen( $content ) ) {
					$this->send_range_not_satisfiable( $response, $file, strlen( $content ), $headers_only );
					return;
				}
				$status        = 206;
			}
		}
		$body = 0 <= $content_end ? substr( $content, $content_start, $content_end - $content_start + 1 ) : '';

		$response->send_http_code( $status );
		$response->send_header( 'Accept-Ranges', 'bytes' );
		$response->send_header( 'Content-Type', $file['contentType'] ?? 'application/octet-stream' );
		$response->send_header( 'ETag', $file['etag'] );
		$response->send_header( 'Last-Modified', $file['lastModified'] );
		$response->send_header( 'X-Blob-Sha', $file['blob_sha'] ?? $file['sha'] ?? '' );
		$response->send_header( 'X-Last-Commit-Sha', $file['last_commit_sha'] ?? $file['commit_sha'] ?? '' );
		if ( 0 <= $content_end ) {
			$response->send_header( 'Content-Range', 'bytes ' . $content_start . '-' . $content_end . '/' . strlen( $content ) );
		}
		$response->send_header( 'Content-Length', strlen( $body ) );
		if ( ! $headers_only ) {
			$response->append_bytes( $body );
		}
		$response->close_writing();
	}

	private function send_precondition_failed_if_stale( IncomingRequest $request, ResponseWriteStream $response, $file, $headers_only ) {
		$if_match = $request->get_header( 'if-match' );
		if ( null !== $if_match && ! $this->etag_matches( $if_match, $file['etag'] ?? null ) ) {
			$this->send_precondition_failed( $response, $file, $headers_only );
			return true;
		}
		$if_unmodified_since = $request->get_header( 'if-unmodified-since' );
		if ( $if_unmodified_since && ! empty( $file['lastModified'] ) ) {
			$since = strtotime( $if_unmodified_since );
			$last  = strtotime( $file['lastModified'] );
			if ( false !== $since && false !== $last && $last > $since ) {
				$this->send_precondition_failed( $response, $file, $headers_only );
				return true;
			}
		}

		return false;
	}

	private function send_not_modified_if_fresh( IncomingRequest $request, ResponseWriteStream $response, $file ) {
		if ( $this->etag_matches( $request->get_header( 'if-none-match' ), $file['etag'] ?? null ) ) {
			$this->send_not_modified( $response, $file );
			return true;
		}
		if ( null !== $request->get_header( 'if-none-match' ) ) {
			return false;
		}
		$if_modified_since = $request->get_header( 'if-modified-since' );
		if ( ! $if_modified_since || empty( $file['lastModified'] ) ) {
			return false;
		}
		$since = strtotime( $if_modified_since );
		$last  = strtotime( $file['lastModified'] );
		if ( false === $since || false === $last || $since < $last ) {
			return false;
		}
		$this->send_not_modified( $response, $file );

		return true;
	}

	private function etag_matches( $header, $etag ) {
		if ( ! is_string( $header ) || ! is_string( $etag ) || '' === trim( $header ) ) {
			return false;
		}
		foreach ( explode( ',', $header ) as $candidate ) {
			$candidate = trim( $candidate );
			if ( '*' === $candidate || $candidate === $etag || $candidate === 'W/' . $etag ) {
				return true;
			}
		}

		return false;
	}

	private function if_range_allows_range( IncomingRequest $request, $file ) {
		$if_range = $request->get_header( 'if-range' );
		if ( ! is_string( $if_range ) || '' === trim( $if_range ) ) {
			return true;
		}
		if ( $this->etag_matches( $if_range, $file['etag'] ?? null ) ) {
			return true;
		}
		if ( empty( $file['lastModified'] ) ) {
			return false;
		}
		$range_time = strtotime( $if_range );
		$last       = strtotime( $file['lastModified'] );

		return false !== $range_time && false !== $last && $last <= $range_time;
	}

	private function send_not_modified( ResponseWriteStream $response, $file ) {
		$response->send_http_code( 304 );
		$response->send_header( 'Accept-Ranges', 'bytes' );
		$response->send_header( 'ETag', $file['etag'] );
		$response->send_header( 'Last-Modified', $file['lastModified'] );
		$response->send_header( 'X-Blob-Sha', $file['blob_sha'] ?? $file['sha'] ?? '' );
		$response->send_header( 'X-Last-Commit-Sha', $file['last_commit_sha'] ?? $file['commit_sha'] ?? '' );
		$response->close_writing();
	}

	private function send_precondition_failed( ResponseWriteStream $response, $file, $headers_only ) {
		$body = json_encode( $this->problem_payload( 412, 'precondition failed' ) );
		$response->send_http_code( 412 );
		$response->send_header( 'Accept-Ranges', 'bytes' );
		$response->send_header( 'ETag', $file['etag'] );
		$response->send_header( 'Last-Modified', $file['lastModified'] );
		$response->send_header( 'X-Blob-Sha', $file['blob_sha'] ?? $file['sha'] ?? '' );
		$response->send_header( 'X-Last-Commit-Sha', $file['last_commit_sha'] ?? $file['commit_sha'] ?? '' );
		$response->send_header( 'Content-Type', 'application/problem+json' );
		$response->send_header( 'Content-Length', $headers_only ? 0 : strlen( $body ) );
		if ( ! $headers_only ) {
			$response->append_bytes( $body );
		}
		$response->close_writing();
	}

	private function send_range_not_satisfiable( ResponseWriteStream $response, $file, $size, $headers_only ) {
		$body = json_encode( $this->problem_payload( 416, 'range not satisfiable' ) );
		$response->send_http_code( 416 );
		$response->send_header( 'Accept-Ranges', 'bytes' );
		$response->send_header( 'Content-Range', 'bytes */' . $size );
		$response->send_header( 'ETag', $file['etag'] );
		$response->send_header( 'Last-Modified', $file['lastModified'] );
		$response->send_header( 'X-Blob-Sha', $file['blob_sha'] ?? $file['sha'] ?? '' );
		$response->send_header( 'X-Last-Commit-Sha', $file['last_commit_sha'] ?? $file['commit_sha'] ?? '' );
		$response->send_header( 'Content-Type', 'application/problem+json' );
		$response->send_header( 'Content-Length', $headers_only ? 0 : strlen( $body ) );
		if ( ! $headers_only ) {
			$response->append_bytes( $body );
		}
		$response->close_writing();
	}

	private function request_base_url( IncomingRequest $request ) {
		$parts  = parse_url( $request->url );
		$scheme = $this->first_forwarded_header( $request, 'x-forwarded-proto' )
			?? $this->forwarded_param( $request, 'proto' )
			?? $parts['scheme']
			?? 'http';
		$scheme = strtolower( $scheme );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			$scheme = $parts['scheme'] ?? 'http';
		}

		$host = $this->first_forwarded_header( $request, 'x-forwarded-host' )
			?? $this->forwarded_param( $request, 'host' )
			?? $request->get_header( 'host' )
			?? $parts['host']
			?? 'localhost';
		$host = $this->clean_forwarded_host( $host ) ?: 'localhost';
		$port = $this->first_forwarded_header( $request, 'x-forwarded-port' );
		if ( null !== $port && false === strpos( $host, ':' ) && ctype_digit( $port ) && ! $this->is_default_port( $scheme, $port ) ) {
			$host .= ':' . $port;
		}

		$prefix = $this->first_forwarded_header( $request, 'x-forwarded-prefix' ) ?? '';
		$prefix = '/' . trim( $prefix, '/' );
		if ( '/' === $prefix ) {
			$prefix = '';
		}

		return rtrim( $scheme . '://' . $host . $prefix, '/' );
	}

	private function first_forwarded_header( IncomingRequest $request, $name ) {
		$value = $request->get_header( $name );
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}

		return trim( explode( ',', $value, 2 )[0], " \t\n\r\0\x0B\"" );
	}

	private function forwarded_param( IncomingRequest $request, $name ) {
		$forwarded = $this->first_forwarded_header( $request, 'forwarded' );
		if ( null === $forwarded ) {
			return null;
		}
		foreach ( explode( ';', $forwarded ) as $part ) {
			$pieces = array_pad( explode( '=', trim( $part ), 2 ), 2, null );
			if ( strtolower( (string) $pieces[0] ) !== strtolower( $name ) || null === $pieces[1] ) {
				continue;
			}

			return trim( $pieces[1], " \t\n\r\0\x0B\"" );
		}

		return null;
	}

	private function clean_forwarded_host( $host ) {
		$host = trim( str_replace( array( "\r", "\n" ), '', (string) $host ), " \t\n\r\0\x0B\"" );
		if ( '' === $host || false !== strpos( $host, '/' ) ) {
			return '';
		}

		return $host;
	}

	private function is_default_port( $scheme, $port ) {
		return ( 'https' === $scheme && '443' === $port ) || ( 'http' === $scheme && '80' === $port );
	}

	private function raw_request_path( IncomingRequest $request ) {
		$parts = parse_url( $request->url );
		return $parts['path'] ?? $request->get_parsed_url()->pathname;
	}

	private function repo_creation_response( IncomingRequest $request, $repo ) {
		$repo_id = (string) ( $repo['id'] ?? $repo['repo_id'] ?? '' );

		return array(
			'repo_id'  => $repo_id,
			'http_url' => $this->request_base_url( $request ) . '/' . ltrim( $repo_id, '/' ),
			'message'  => 'repository created',
		);
	}

	private function archive_filename( $repo, $options ) {
		$record = $this->store->repo_record( $repo );
		$ref    = $options['ref'] ?? $record['default_branch'] ?? 'HEAD';
		$sha    = $this->store->resolve_repo_ref( $repo, $ref, $options );
		$name   = preg_replace( '/[^A-Za-z0-9._-]+/', '-', trim( (string) $repo, '/' ) );
		$name   = trim( $name, '-' );
		if ( '' === $name ) {
			$name = 'repository';
		}

		return $name . '-' . substr( $sha, 0, 12 ) . '.tar.gz';
	}

	private function validate_ref_update_policy( $claims, $ref_name, $old_oid, $new_oid, $repository, $repo_id = null ) {
		if ( null !== $repo_id ) {
			$conflict = $this->store->lfs_lock_conflict_for_update( $repo_id, $this->lfs_lock_owner( $claims ), $old_oid, $new_oid, $repository );
			if ( $conflict ) {
				return 'lfs lock rejected update to ' . ( $conflict['path'] ?? 'locked path' );
			}
		}
		$policies = $claims['refPolicies'] ?? $claims['ref_policies'] ?? array();
		$policy   = $this->matching_ref_policy( $policies, $ref_name );
		if ( null === $policy ) {
			return null;
		}
		$ops = $policy['ops'] ?? array();
		if ( in_array( 'no-push', $ops, true ) ) {
			return 'ref policy rejected push';
		}
		if ( in_array( 'verify-sig', $ops, true ) ) {
			if ( null === $repo_id || null === $new_oid ) {
				return 'signature verification failed';
			}
			$result = $this->store->verify_introduced_commit_signatures( $repo_id, $old_oid, $new_oid, $this->signing_keys() );
			if ( ! ( $result['ok'] ?? false ) ) {
				return 'signature verification failed';
			}
		}
		if ( in_array( 'no-force-push', $ops, true ) && null !== $old_oid && null !== $new_oid && ! $this->is_fast_forward_update( $repository, $old_oid, $new_oid ) ) {
			return 'ref policy rejected non-fast-forward update';
		}

		return null;
	}

	private function enforce_commit_policy( $claims, $repo, $body ) {
		$metadata = $this->commit_request_metadata( $body );
		$this->enforce_lfs_lock_policy_for_paths( $claims, $repo, $this->commit_request_paths( $metadata, $body ) );
		$target_branch = $metadata['targetBranch'] ?? $metadata['target_branch'] ?? null;
		if ( ! $target_branch ) {
			return;
		}
		$target_ephemeral = $this->bool_value( $metadata['target_is_ephemeral'] ?? $metadata['targetIsEphemeral'] ?? $metadata['ephemeral'] ?? false );
		$this->enforce_ref_policy_for_payload( $claims, $metadata, $repo, $this->branch_ref( $target_branch, $target_ephemeral ), null, null );
	}

	private function enforce_lfs_lock_policy_for_paths( $claims, $repo, $paths ) {
		$conflict = $this->store->lfs_lock_conflict_for_paths( $repo, $this->lfs_lock_owner( $claims ), $paths );
		if ( $conflict ) {
			throw new ApiError( 'lfs lock rejected update to ' . ( $conflict['path'] ?? 'locked path' ), 403 );
		}
	}

	private function commit_request_paths( $metadata, $body ) {
		$paths = array();
		foreach ( array( $metadata, $body ) as $payload ) {
			if ( ! is_array( $payload ) ) {
				continue;
			}
			foreach ( $payload['files'] ?? array() as $file ) {
				if ( is_array( $file ) && isset( $file['path'] ) ) {
					$paths[] = $file['path'];
				}
			}
			foreach ( $payload['deletes'] ?? array() as $path ) {
				$paths[] = $path;
			}
			if ( isset( $payload['diff'] ) && is_string( $payload['diff'] ) ) {
				$paths = array_merge( $paths, $this->paths_from_unified_diff( $payload['diff'] ) );
			}
		}

		return array_values( array_unique( array_map( 'strval', $paths ) ) );
	}

	private function paths_from_unified_diff( $diff ) {
		$paths = array();
		foreach ( preg_split( "/\r\n|\n|\r/", (string) $diff ) as $line ) {
			if ( 0 === strpos( $line, '--- ' ) || 0 === strpos( $line, '+++ ' ) ) {
				$path = substr( $line, 4 );
				if ( '/dev/null' === $path ) {
					continue;
				}
				if ( 0 === strpos( $path, 'a/' ) || 0 === strpos( $path, 'b/' ) ) {
					$path = substr( $path, 2 );
				}
				$paths[] = $path;
			}
		}

		return $paths;
	}

	private function commit_request_metadata( $body ) {
		return $body['metadata'] ?? ( isset( $body['_ndjson'][0]['metadata'] ) ? $body['_ndjson'][0]['metadata'] : ( $body['_ndjson'][0] ?? $body ) );
	}

	private function enforce_ref_policy( $claims, $repo, $ref_name, $old_oid = null, $new_oid = null ) {
		$error = $this->validate_ref_update_policy( $claims, $ref_name, $old_oid, $new_oid, $this->store->get_repo( $repo ), $repo );
		if ( $error ) {
			throw new ApiError( $error, 403 );
		}
	}

	private function signing_keys() {
		$provider = $this->options['signing_keys_provider'] ?? null;
		if ( is_callable( $provider ) ) {
			$keys = call_user_func( $provider );
			return is_array( $keys ) ? $keys : array();
		}
		$keys = $this->options['signing_keys'] ?? array();

		return is_array( $keys ) ? $keys : array();
	}

	private function enforce_ref_policy_for_payload( $claims, $payload, $repo, $ref_name, $old_oid = null, $new_oid = null ) {
		$this->enforce_ref_policy( $claims, $repo, $ref_name, $old_oid, $new_oid );
		$policies = $this->payload_ref_policies( $payload );
		if ( null === $policies ) {
			return;
		}
		$this->enforce_ref_policy( array( 'refPolicies' => $policies ), $repo, $ref_name, $old_oid, $new_oid );
	}

	private function payload_ref_policies( $payload ) {
		if ( ! is_array( $payload ) ) {
			return null;
		}
		if ( array_key_exists( 'refPolicies', $payload ) ) {
			return $payload['refPolicies'];
		}
		if ( array_key_exists( 'ref_policies', $payload ) ) {
			return $payload['ref_policies'];
		}

		return null;
	}

	private function bool_value( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			return in_array( strtolower( $value ), array( '1', 'true', 'yes', 'on' ), true );
		}

		return (bool) $value;
	}

	private function branch_ref( $branch, $ephemeral ) {
		$branch = (string) $branch;
		if ( $ephemeral && 0 === strpos( $branch, 'refs/namespaces/ephemeral/' ) ) {
			return $branch;
		}
		if ( $ephemeral && 0 === strpos( $branch, 'refs/heads/' ) ) {
			return 'refs/namespaces/ephemeral/' . $branch;
		}
		if ( 0 === strpos( $branch, 'refs/' ) ) {
			return $branch;
		}

		return ( $ephemeral ? 'refs/namespaces/ephemeral/refs/heads/' : 'refs/heads/' ) . $branch;
	}

	private function matching_ref_policy( $policies, $ref_name ) {
		if ( ! is_array( $policies ) ) {
			return null;
		}
		foreach ( $policies as $policy ) {
			if ( ! is_array( $policy ) || ! isset( $policy['pattern'] ) ) {
				continue;
			}
			$pattern = $this->normalize_ref_policy_pattern( $policy['pattern'] );
			if ( '*' === $pattern || $pattern === $ref_name || ( '*' === substr( $pattern, -1 ) && 0 === strpos( $ref_name, substr( $pattern, 0, -1 ) ) ) ) {
				return $policy;
			}
		}

		return null;
	}

	private function normalize_ref_policy_pattern( $pattern ) {
		$pattern = (string) $pattern;
		if ( '*' === $pattern || 'HEAD' === $pattern || 0 === strpos( $pattern, 'refs/' ) ) {
			return $pattern;
		}

		return 'refs/heads/' . $pattern;
	}

	private function is_fast_forward_update( $repository, $old_oid, $new_oid ) {
		if ( $old_oid === $new_oid || \WordPress\Git\Model\Commit::is_null_hash( $old_oid ) ) {
			return true;
		}
		if ( \WordPress\Git\Model\Commit::is_null_hash( $new_oid ) ) {
			return false;
		}
		$ancestors = $repository->get_ancestors_hashes(
			array(
				'commit_hash' => $new_oid,
				'on_missing'  => 'return-early',
			)
		);

		return in_array( $old_oid, $ancestors, true );
	}

	private function json( ResponseWriteStream $response, $status, $payload, $headers = array() ) {
		$body = json_encode( $payload );
		$response->send_http_code( $status );
		$response->send_header( 'Content-Type', 'application/json' );
		foreach ( $headers as $name => $value ) {
			$response->send_header( $name, $value );
		}
		$response->send_header( 'Content-Length', strlen( $body ) );
		$response->append_bytes( $body );
		$response->close_writing();
	}

	private function lfs_json( ResponseWriteStream $response, $status, $payload, $headers = array() ) {
		$body = json_encode( $payload );
		$response->send_http_code( $status );
		$response->send_header( 'Content-Type', 'application/vnd.git-lfs+json' );
		foreach ( $headers as $name => $value ) {
			$response->send_header( $name, $value );
		}
		$response->send_header( 'Content-Length', strlen( $body ) );
		$response->append_bytes( $body );
		$response->close_writing();
	}

	private function lfs_error( ResponseWriteStream $response, $status, $message, $extra = array() ) {
		$headers = array();
		if ( 401 === (int) $status ) {
			$headers['LFS-Authenticate'] = 'Basic realm="Git LFS"';
		}
		$payload = array_merge( is_array( $extra ) ? $extra : array(), array( 'message' => $message ) );
		$this->lfs_json( $response, $status, $payload, $headers );
	}

	private function lfs_lock_owner( $claims ) {
		$subject = $claims['sub'] ?? $claims['iss'] ?? 'authenticated-user';
		$subject = trim( (string) $subject );

		return '' === $subject ? 'authenticated-user' : $subject;
	}

	private function problem( ResponseWriteStream $response, $status, $detail, $instance = null, $extra = array() ) {
		$body = json_encode( $this->problem_payload( $status, $detail, $instance, $extra ) );
		$response->send_http_code( $status );
		$response->send_header( 'Content-Type', 'application/problem+json' );
		$response->send_header( 'Content-Length', strlen( $body ) );
		$response->append_bytes( $body );
		$response->close_writing();
	}

	private function problem_payload( $status, $detail, $instance = null, $extra = array() ) {
		$payload = array_merge(
			is_array( $extra ) ? $extra : array(),
			array(
				'type'   => 'about:blank',
				'title'  => StatusCode::text( (int) $status ),
				'status' => (int) $status,
				'detail' => (string) $detail,
				'error'  => (string) $detail,
			)
		);
		if ( null !== $instance && '' !== $instance ) {
			$payload['instance'] = $instance;
		}

		return $payload;
	}

	private function is_git_request( $path ) {
		return false !== strpos( $path, '.git/info/refs' ) ||
			false !== strpos( $path, '.git/HEAD' ) ||
			false !== strpos( $path, '.git/git-upload-pack' ) ||
			false !== strpos( $path, '.git/git-receive-pack' );
	}

	private function is_lfs_request_path( $path ) {
		return false !== strpos( $path, '.git/info/lfs/' );
	}

	private function repo_from_git_path( $path ) {
		if ( preg_match( '#^/(.+)\.git(?:/|$)#', $path, $matches ) ) {
			return $this->strip_git_namespace_suffix( rawurldecode( $matches[1] ) );
		}

		throw new ApiError( 'repository not found in git path', 404 );
	}

	private function git_service_path( $path ) {
		return preg_replace( '#^/.+\.git#', '', $path, 1 );
	}

	private function namespace_from_git_path( $path ) {
		if ( ! preg_match( '#^/(.+)\.git(?:/|$)#', $path, $matches ) ) {
			return 'default';
		}
		$repo = rawurldecode( $matches[1] );
		if ( preg_match( '/\\+ephemeral$/', $repo ) ) {
			return 'ephemeral';
		}
		if ( preg_match( '/\\+import$/', $repo ) ) {
			return 'import';
		}

		return 'default';
	}

	private function strip_git_namespace_suffix( $repo ) {
		return preg_replace( '/\\+(?:ephemeral|import)$/', '', $repo );
	}

	private function split_repo_resource( $parts ) {
		$resources = array(
			'branches'        => true,
			'merge'           => true,
			'promote-ephemeral-branch' => true,
			'commits'         => true,
			'commit'          => true,
			'diff'            => true,
			'diff-commit'     => true,
			'commit-pack'     => true,
			'reset-commits'   => true,
			'restore-commit'  => true,
			'files'           => true,
			'file'            => true,
			'head-file'       => true,
			'list-files-metadata' => true,
			'archive'         => true,
			'grep'            => true,
			'blame'           => true,
			'tags'            => true,
			'notes'           => true,
			'notes-read'      => true,
			'notes-write'     => true,
			'notes-delete'    => true,
			'credentials'     => true,
			'git-credentials' => true,
			'pull-upstream'   => true,
			'unset-base-repo' => true,
			'base'            => true,
		);
		$resource_index = null;
		foreach ( $parts as $index => $part ) {
			if ( isset( $resources[ $part ] ) ) {
				$resource_index = $index;
				break;
			}
		}
		if ( null === $resource_index ) {
			return array( rawurldecode( implode( '/', $parts ) ), array() );
		}

		return array(
			rawurldecode( implode( '/', array_slice( $parts, 0, $resource_index ) ) ),
			array_slice( $parts, $resource_index ),
		);
	}
}
