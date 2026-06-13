<?php

namespace WordPress\PhpGitServer;

use WordPress\Filesystem\LocalFilesystem;
use WordPress\Git\GitException;
use WordPress\Git\GitRepository;
use WordPress\Git\Model\Commit;
use WordPress\Git\Model\TreeEntry;

class RepositoryStore {
	private $root;

	public function __construct( $root ) {
		$this->root = rtrim( $root, '/\\' );
		$this->ensure_dir( $this->root );
		$this->ensure_dir( $this->root . '/repos' );
		$this->ensure_dir( $this->root . '/lfs' );
	}

	public function create_repo( $id, $options = array() ) {
		$repo_path = $this->repo_path( $id );
		if ( is_dir( $repo_path ) && file_exists( $repo_path . '/metadata.json' ) ) {
			throw new ApiError( 'repository already exists', 409 );
		}
		$this->ensure_dir( $repo_path );
		$default_branch = $options['default_branch'] ?? 'main';
		$repo           = new GitRepository(
			LocalFilesystem::create( $repo_path . '/git' ),
			array( 'default_branch' => $default_branch )
		);
		$repo->set_branch_tip( 'HEAD', 'ref: refs/heads/' . $default_branch );
		$this->write_metadata(
			$id,
			array(
				'id'             => $id,
				'default_branch' => $default_branch,
				'created_at'     => gmdate( 'c' ),
				'updated_at'     => gmdate( 'c' ),
				'base_repo'      => $options['base_repo'] ?? null,
				'credentials'    => array(),
				'notes'          => array(),
				'deleted'        => false,
			)
		);

		return $this->repo_record( $id );
	}

	public function get_repo( $id ) {
		if ( ! file_exists( $this->repo_path( $id ) . '/metadata.json' ) ) {
			throw new ApiError( 'repository not found', 404 );
		}

		return new GitRepository( LocalFilesystem::create( $this->repo_path( $id ) . '/git' ) );
	}

	public function repo_record( $id ) {
		$metadata = $this->read_metadata( $id );

		return array(
			'id'            => $metadata['id'],
			'defaultBranch' => $metadata['default_branch'],
			'default_branch' => $metadata['default_branch'],
			'baseRepo'      => $metadata['base_repo'] ?? null,
			'createdAt'     => $metadata['created_at'] ?? null,
			'updatedAt'     => $metadata['updated_at'] ?? null,
		);
	}

	public function update_repo( $id, $updates ) {
		$metadata = $this->read_metadata( $id );
		if ( isset( $updates['defaultBranch'] ) ) {
			$metadata['default_branch'] = $updates['defaultBranch'];
		}
		if ( array_key_exists( 'baseRepo', $updates ) ) {
			$metadata['base_repo'] = $updates['baseRepo'];
		}
		$metadata['updated_at'] = gmdate( 'c' );
		$this->write_metadata( $id, $metadata );

		return $this->repo_record( $id );
	}

	public function unset_base_repo( $id ) {
		return $this->update_repo( $id, array( 'baseRepo' => null ) );
	}

	public function delete_repo( $id ) {
		$metadata            = $this->read_metadata( $id );
		$metadata['deleted'] = true;
		$metadata['updated_at'] = gmdate( 'c' );
		$this->write_metadata( $id, $metadata );

		return array( 'deleted' => true );
	}

	public function list_repos( $options = array() ) {
		$q      = strtolower( $options['q'] ?? '' );
		$limit  = min( 100, max( 1, (int) ( $options['limit'] ?? 20 ) ) );
		$cursor = (int) ( $options['cursor'] ?? 0 );
		$ids    = array();
		foreach ( scandir( $this->root . '/repos' ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$metadata_path = $this->root . '/repos/' . $entry . '/metadata.json';
			if ( ! file_exists( $metadata_path ) ) {
				continue;
			}
			$metadata = json_decode( file_get_contents( $metadata_path ), true );
			if ( $metadata['deleted'] ?? false ) {
				continue;
			}
			if ( $q && false === strpos( strtolower( $metadata['id'] ), $q ) ) {
				continue;
			}
			$ids[] = $metadata['id'];
		}
		sort( $ids );
		$page = array_slice( $ids, $cursor, $limit );
		$repos = array_map(
			function ( $id ) {
				return $this->repo_record( $id );
			},
			$page
		);
		$next = $cursor + count( $repos );

		return array(
			'repos'       => $repos,
			'items'       => $repos,
			'next_cursor' => $next < count( $ids ) ? (string) $next : null,
			'nextCursor'  => $next < count( $ids ) ? (string) $next : null,
			'has_more'    => $next < count( $ids ),
			'hasMore'     => $next < count( $ids ),
		);
	}

	public function list_branches( $id, $options = array() ) {
		$repo     = $this->get_repo( $id );
		$refs     = $repo->list_refs( array( 'refs/heads/' ) );
		$branches = array();
		foreach ( $refs as $ref => $sha ) {
			if ( 0 !== strpos( $ref, 'refs/heads/' ) ) {
				continue;
			}
			$branches[] = array(
				'name' => substr( $ref, strlen( 'refs/heads/' ) ),
				'sha'  => $sha,
				'ref'  => $ref,
			);
		}

		return $this->paginate( 'branches', $branches, $options );
	}

	public function create_branch( $id, $name, $from = null ) {
		if ( ! $name ) {
			throw new ApiError( 'branch name is required', 422 );
		}
		$repo = $this->get_repo( $id );
		$sha  = $from ? $this->resolve_ref( $repo, $from ) : $repo->get_branch_tip( 'HEAD' );
		$repo->create_branch( 'refs/heads/' . $name, $sha );

		return array( 'name' => $name, 'sha' => $sha, 'ref' => 'refs/heads/' . $name );
	}

	public function delete_branch( $id, $name ) {
		$metadata = $this->read_metadata( $id );
		if ( $name === $metadata['default_branch'] ) {
			throw new ApiError( 'default branch cannot be deleted', 422 );
		}
		$this->get_repo( $id )->delete_branch( 'refs/heads/' . $name );

		return array( 'deleted' => true );
	}

	public function create_commit_from_files( $id, $options ) {
		$repo          = $this->get_repo( $id );
		$target_branch = $options['targetBranch'] ?? $options['target_branch'] ?? $this->read_metadata( $id )['default_branch'];
		$previous_head = $repo->get_branch_tip( 'HEAD', array( 'follow_symrefs' => false ) );
		$repo->checkout( 'refs/heads/' . $target_branch );
		$updates = array();
		$deletes = array();
		foreach ( $options['files'] ?? array() as $file ) {
			$path = $file['path'] ?? null;
			if ( ! $path ) {
				continue;
			}
			if ( ( $file['operation'] ?? 'write' ) === 'delete' ) {
				$deletes[] = $path;
			} else {
				$updates[ $path ] = $file['content'] ?? '';
			}
		}
		foreach ( $options['deletes'] ?? array() as $path ) {
			$deletes[] = $path;
		}
		$author = $this->format_signature( $options['author'] ?? array() );
		$commit_sha = $repo->commit(
			array(
				'updates' => $updates,
				'deletes' => $deletes,
				'commit'  => array(
					'message'   => $options['commitMessage'] ?? $options['commit_message'] ?? 'Changes',
					'author'    => $author,
					'committer' => $this->format_signature( $options['committer'] ?? $options['author'] ?? array() ),
				),
			)
		);
		$repo->checkout( $previous_head );

		return array(
			'commitSha'     => $commit_sha,
			'commit_sha'    => $commit_sha,
			'targetBranch'  => $target_branch,
			'target_branch' => $target_branch,
		);
	}

	public function create_commit_from_pack( $id, $body ) {
		$metadata = $body['metadata'] ?? $body;
		$lines    = $body['_ndjson'] ?? array();
		if ( ! empty( $lines ) ) {
			$metadata = $lines[0]['metadata'] ?? $lines[0];
		}

		$contents = array();
		foreach ( $lines as $line ) {
			if ( ! isset( $line['blob_chunk'] ) ) {
				continue;
			}
			$chunk = $line['blob_chunk'];
			$id_key = $chunk['content_id'] ?? $chunk['contentId'] ?? null;
			if ( ! $id_key ) {
				continue;
			}
			$contents[ $id_key ] = ( $contents[ $id_key ] ?? '' ) . base64_decode( $chunk['data'] ?? '' );
		}

		$files = array();
		foreach ( $metadata['files'] ?? $body['files'] ?? array() as $file ) {
			$operation = $file['operation'] ?? 'upsert';
			if ( 'delete' === $operation ) {
				$files[] = array(
					'path'      => $file['path'] ?? null,
					'operation' => 'delete',
				);
				continue;
			}
			$content_id = $file['content_id'] ?? $file['contentId'] ?? null;
			$files[] = array(
				'path'    => $file['path'] ?? null,
				'content' => null !== $content_id ? ( $contents[ $content_id ] ?? '' ) : ( $file['content'] ?? '' ),
			);
		}

		return $this->create_commit_from_files(
			$id,
			array(
				'targetBranch'  => $metadata['target_branch'] ?? $metadata['targetBranch'] ?? null,
				'commitMessage' => $metadata['commit_message'] ?? $metadata['commitMessage'] ?? 'Changes',
				'author'        => $metadata['author'] ?? array(),
				'committer'     => $metadata['committer'] ?? $metadata['author'] ?? array(),
				'files'         => $files,
			)
		);
	}

	public function create_commit_from_diff( $id, $body ) {
		$metadata = $body['metadata'] ?? $body;
		$diff     = $body['diff'] ?? $body['patch'] ?? '';
		foreach ( $body['_ndjson'] ?? array() as $index => $line ) {
			if ( 0 === $index && isset( $line['metadata'] ) ) {
				$metadata = $line['metadata'];
				continue;
			}
			if ( isset( $line['diff_chunk'] ) ) {
				$diff .= base64_decode( $line['diff_chunk']['data'] ?? '' );
			}
		}
		if ( '' === $diff ) {
			throw new ApiError( 'diff payload is required', 422 );
		}

		$target_branch = $metadata['target_branch'] ?? $metadata['targetBranch'] ?? $this->read_metadata( $id )['default_branch'];
		$base_ref      = $metadata['base_branch'] ?? $metadata['baseBranch'] ?? $target_branch;
		$changes       = $this->apply_unified_diff_to_tree( $id, $base_ref, $diff );

		return $this->create_commit_from_files(
			$id,
			array(
				'targetBranch'  => $target_branch,
				'commitMessage' => $metadata['commit_message'] ?? $metadata['commitMessage'] ?? 'Apply patch',
				'author'        => $metadata['author'] ?? array(),
				'committer'     => $metadata['committer'] ?? $metadata['author'] ?? array(),
				'files'         => $changes['files'],
				'deletes'       => $changes['deletes'],
			)
		);
	}

	public function list_commits( $id, $options = array() ) {
		$repo   = $this->get_repo( $id );
		$branch = $options['branch'] ?? $this->read_metadata( $id )['default_branch'];
		$head   = $this->resolve_ref( $repo, $branch );
		$shas   = Commit::is_null_hash( $head ) ? array() : array_merge( array( $head ), $repo->get_ancestors_hashes( array( 'commit_hash' => $head, 'on_missing' => 'return-early' ) ) );
		$commits = array();
		foreach ( array_unique( $shas ) as $sha ) {
			if ( Commit::is_null_hash( $sha ) || ! $repo->has_object( $sha ) ) {
				continue;
			}
			$commits[] = $this->commit_record( $repo, $sha );
		}

		return $this->paginate( 'commits', $commits, $options );
	}

	public function get_commit( $id, $ref ) {
		$repo = $this->get_repo( $id );

		return $this->commit_record( $repo, $this->resolve_ref( $repo, $ref ) );
	}

	public function list_files( $id, $options = array() ) {
		$repo = $this->get_repo( $id );
		$ref  = $options['ref'] ?? $this->read_metadata( $id )['default_branch'];
		$path = trim( $options['path'] ?? '', '/' );
		$commit_sha = $this->resolve_ref( $repo, $ref );
		if ( Commit::is_null_hash( $commit_sha ) ) {
			return array( 'files' => array(), 'items' => array(), 'next_cursor' => null, 'has_more' => false );
		}
		$oid   = '' === $path ? $repo->read_object( $commit_sha )->as_commit()->tree : $repo->find_hash_by_path( $path, $commit_sha );
		$tree  = $repo->read_object( $oid )->as_tree();
		$files = array();
		foreach ( $tree->entries as $name => $entry ) {
			$full_path = '' === $path ? $name : $path . '/' . $name;
			$files[] = array(
				'path' => $full_path,
				'mode' => $entry->mode,
				'sha'  => $entry->hash,
				'type' => $this->entry_type( $entry ),
			);
		}

		return $this->paginate( 'files', $files, $options );
	}

	public function get_file( $id, $path, $options = array() ) {
		$repo       = $this->get_repo( $id );
		$commit_sha = $this->resolve_ref( $repo, $options['ref'] ?? $this->read_metadata( $id )['default_branch'] );
		$oid        = $repo->find_hash_by_path( $path, $commit_sha );
		$object     = $repo->read_object( $oid );
		$content    = $object->consume_all();

		return array(
			'path'        => $path,
			'sha'         => $oid,
			'content'     => $content,
			'encoding'    => 'utf-8',
			'size'        => strlen( $content ),
			'etag'        => '"' . $oid . '"',
			'lastModified' => gmdate( 'D, d M Y H:i:s' ) . ' GMT',
			'contentType' => $this->content_type_for_path( $path ),
		);
	}

	public function head_file( $id, $path, $options = array() ) {
		$file = $this->get_file( $id, $path, $options );
		unset( $file['content'] );

		return $file;
	}

	public function list_files_metadata( $id, $options = array() ) {
		$files = $this->list_files_recursive( $id, $options );
		$ref   = $options['ref'] ?? $this->read_metadata( $id )['default_branch'];
		$commit = $this->get_commit( $id, $ref );
		foreach ( $files as &$file ) {
			$file['commit'] = $commit;
		}

		return $this->paginate( 'files', $files, $options );
	}

	public function archive( $id, $options = array() ) {
		$tmp = tempnam( sys_get_temp_dir(), 'php-git-server-archive-' );
		if ( false === $tmp ) {
			throw new ApiError( 'archive temp file could not be created', 500 );
		}
		unlink( $tmp );
		$tar = $tmp . '.tar';
		$gz  = $tmp . '.tar.gz';
		$phar = new \PharData( $tar );
		$prefix = $options['archive']['prefix'] ?? $options['prefix'] ?? '';
		foreach ( $this->list_files_recursive( $id, array( 'ref' => $options['ref'] ?? $this->read_metadata( $id )['default_branch'] ) ) as $entry ) {
			if ( 'blob' !== $entry['type'] ) {
				continue;
			}
			$path = $entry['path'];
			if ( ! $this->path_allowed_by_globs( $path, $options['include_globs'] ?? array(), $options['exclude_globs'] ?? array() ) ) {
				continue;
			}
			$file = $this->get_file( $id, $path, $options );
			$phar->addFromString( $prefix . $path, $file['content'] );
		}
		$phar->compress( \Phar::GZ );
		unset( $phar );
		$bytes = file_get_contents( $gz );
		@unlink( $tar );
		@unlink( $gz );

		return false === $bytes ? '' : $bytes;
	}

	public function blame( $id, $path, $options = array() ) {
		$file   = $this->get_file( $id, $path, $options );
		$commit = $this->get_commit( $id, $options['ref'] ?? $this->read_metadata( $id )['default_branch'] );
		$lines  = preg_split( "/\r\n|\n|\r/", $file['content'] );
		if ( array( '' ) === $lines ) {
			$lines = array();
		}
		$blame = array();
		foreach ( $lines as $index => $line ) {
			$blame[] = array(
				'line'       => $index + 1,
				'content'    => $line,
				'commit'     => $commit,
				'commit_sha' => $commit['sha'],
				'path'       => $path,
			);
		}

		return array(
			'path'  => $path,
			'lines' => $blame,
		);
	}

	public function get_commit_diff( $id, $head, $base = null, $options = array() ) {
		if ( ! $head ) {
			throw new ApiError( 'head ref is required', 422 );
		}
		$repo     = $this->get_repo( $id );
		$head_sha = $this->resolve_ref( $repo, $head );
		if ( null === $base ) {
			$commit = $repo->read_object( $head_sha )->as_commit();
			$base_sha = $commit->parents[0] ?? Commit::NULL_HASH;
		} else {
			$base_sha = $this->resolve_ref( $repo, $base );
		}
		if ( Commit::is_null_hash( $base_sha ) ) {
			return array(
				'base'  => $base_sha,
				'head'  => $head_sha,
				'files' => $this->list_files_recursive( $id, array( 'ref' => $head_sha ) ),
			);
		}
		$diff = $repo->diff_commits( $head_sha, $base_sha, $options['path'] ?? '/' );

		return array(
			'base'  => $base_sha,
			'head'  => $head_sha,
			'diff'  => $this->serialize_diff_tree( $diff ),
			'files' => $this->flatten_diff_tree( $diff ),
		);
	}

	public function restore_commit( $id, $sha, $branch = null, $options = array() ) {
		if ( ! $sha ) {
			throw new ApiError( 'commit sha is required', 422 );
		}
		$repo   = $this->get_repo( $id );
		$branch = $branch ?: $this->read_metadata( $id )['default_branch'];
		$target_sha = $this->resolve_ref( $repo, $sha );
		$target = $repo->read_object( $target_sha )->as_commit();
		$current = $this->resolve_ref( $repo, $branch );
		$commit = new Commit(
			array(
				'tree'      => $target->tree,
				'parents'   => Commit::is_null_hash( $current ) ? array() : array( $current ),
				'message'   => $options['commitMessage'] ?? $options['commit_message'] ?? 'Restore commit ' . $target_sha,
				'author'    => $this->format_signature( $options['author'] ?? array() ),
				'committer' => $this->format_signature( $options['committer'] ?? $options['author'] ?? array() ),
			)
		);
		$new_sha = $repo->add_object( 'commit', $commit->get_commit_string() );
		$repo->set_branch_tip( 'refs/heads/' . $branch, $new_sha );

		return array(
			'commitSha'    => $new_sha,
			'restoredSha'  => $target_sha,
			'targetBranch' => $branch,
		);
	}

	public function reset_commits( $id, $sha, $branch = null ) {
		if ( ! $sha ) {
			throw new ApiError( 'commit sha is required', 422 );
		}
		$repo   = $this->get_repo( $id );
		$branch = $branch ?: $this->read_metadata( $id )['default_branch'];
		$sha    = $this->resolve_ref( $repo, $sha );
		$repo->set_branch_tip( 'refs/heads/' . $branch, $sha );

		return array(
			'commitSha'    => $sha,
			'targetBranch' => $branch,
		);
	}

	public function grep( $id, $pattern, $options = array() ) {
		$files   = $this->list_files_recursive( $id, $options );
		$matches = array();
		foreach ( $files as $file ) {
			if ( 'blob' !== $file['type'] ) {
				continue;
			}
			$content = $this->get_file( $id, $file['path'], $options )['content'];
			$lines   = preg_split( "/\r\n|\n|\r/", $content );
			foreach ( $lines as $index => $line ) {
				if ( @preg_match( '/' . str_replace( '/', '\\/', $pattern ) . '/', $line ) ) {
					$matches[] = array(
						'path'   => $file['path'],
						'line'   => $index + 1,
						'match'  => $line,
					);
				}
			}
		}

		return $this->paginate( 'matches', $matches, $options );
	}

	public function merge_branch( $id, $source, $target, $options = array() ) {
		$repo          = $this->get_repo( $id );
		$previous_head = $repo->get_branch_tip( 'HEAD', array( 'follow_symrefs' => false ) );
		$repo->checkout( 'refs/heads/' . $target );
		$result = $repo->merge( 'refs/heads/' . $source, $options );
		$repo->set_branch_tip( 'refs/heads/' . $target, $result['new_head'] );
		$repo->checkout( $previous_head );

		return array(
			'commitSha' => $result['new_head'],
			'conflicts' => $result['conflicts'],
			'source'    => $source,
			'target'    => $target,
		);
	}

	public function create_tag( $id, $name, $sha ) {
		if ( ! $name ) {
			throw new ApiError( 'tag name is required', 422 );
		}
		$repo = $this->get_repo( $id );
		$sha  = $this->resolve_ref( $repo, $sha );
		$fs   = $repo->get_object_storage_filesystem();
		if ( ! $fs->is_dir( 'refs/tags' ) ) {
			$fs->mkdir( 'refs/tags', array( 'recursive' => true ) );
		}
		$fs->put_contents( 'refs/tags/' . $name, $sha );

		return array( 'name' => $name, 'sha' => $sha );
	}

	public function list_tags( $id, $options = array() ) {
		$repo = $this->get_repo( $id );
		$fs   = $repo->get_object_storage_filesystem();
		$tags = array();
		if ( $fs->is_dir( 'refs/tags' ) ) {
			foreach ( $fs->ls( 'refs/tags' ) as $name ) {
				if ( $fs->is_file( 'refs/tags/' . $name ) ) {
					$tags[] = array( 'name' => $name, 'sha' => trim( $fs->get_contents( 'refs/tags/' . $name ) ) );
				}
			}
		}

		return $this->paginate( 'tags', $tags, $options );
	}

	public function delete_tag( $id, $name ) {
		$fs = $this->get_repo( $id )->get_object_storage_filesystem();
		$fs->rm( 'refs/tags/' . $name );

		return array( 'deleted' => true );
	}

	public function note( $id, $sha, $content = null, $append = false ) {
		$metadata = $this->read_metadata( $id );
		if ( null === $content ) {
			return array( 'sha' => $sha, 'note' => $metadata['notes'][ $sha ] ?? null );
		}
		$previous = $append ? ( $metadata['notes'][ $sha ] ?? '' ) : '';
		$metadata['notes'][ $sha ] = $previous . $content;
		$this->write_metadata( $id, $metadata );

		return array( 'sha' => $sha, 'note' => $metadata['notes'][ $sha ] );
	}

	public function delete_note( $id, $sha ) {
		$metadata = $this->read_metadata( $id );
		unset( $metadata['notes'][ $sha ] );
		$this->write_metadata( $id, $metadata );

		return array( 'deleted' => true );
	}

	public function credential( $id, $name, $credential = null ) {
		$metadata = $this->read_metadata( $id );
		if ( null === $credential ) {
			unset( $metadata['credentials'][ $name ] );
			$this->write_metadata( $id, $metadata );
			return array( 'deleted' => true );
		}
		$metadata['credentials'][ $name ] = $credential;
		$this->write_metadata( $id, $metadata );

		return array( 'name' => $name );
	}

	public function lfs_path( $id, $oid ) {
		return $this->root . '/lfs/' . $this->safe_id( $id ) . '/' . substr( $oid, 0, 2 ) . '/' . substr( $oid, 2 );
	}

	public function lfs_batch( $id, $operation, $objects, $base_href ) {
		$result = array();
		foreach ( $objects as $object ) {
			$oid  = $object['oid'];
			$path = $this->lfs_path( $id, $oid );
			$exists = file_exists( $path );
			$actions = array();
			if ( 'upload' === $operation && ! $exists ) {
				$actions['upload'] = array(
					'href'   => rtrim( $base_href, '/' ) . '/objects/' . rawurlencode( $oid ),
					'header' => array( 'Content-Type' => 'application/octet-stream' ),
				);
			}
			if ( 'download' === $operation && $exists ) {
				$actions['download'] = array( 'href' => rtrim( $base_href, '/' ) . '/objects/' . rawurlencode( $oid ) );
			}
			$result[] = array(
				'oid'     => $oid,
				'size'    => $object['size'] ?? ( $exists ? filesize( $path ) : 0 ),
				'actions' => $actions,
			);
		}

		return array( 'transfer' => 'basic', 'objects' => $result );
	}

	public function put_lfs_object( $id, $oid, $bytes ) {
		$path = $this->lfs_path( $id, $oid );
		$this->ensure_dir( dirname( $path ) );
		file_put_contents( $path, $bytes );

		return array( 'oid' => $oid, 'size' => strlen( $bytes ) );
	}

	public function get_lfs_object( $id, $oid ) {
		$path = $this->lfs_path( $id, $oid );
		if ( ! file_exists( $path ) ) {
			throw new ApiError( 'lfs object not found', 404 );
		}

		return file_get_contents( $path );
	}

	private function list_files_recursive( $id, $options ) {
		$queue = array( $options['path'] ?? '' );
		$all   = array();
		while ( $queue ) {
			$path = array_shift( $queue );
			foreach ( $this->list_files( $id, array_merge( $options, array( 'path' => $path ) ) )['files'] as $entry ) {
				$all[] = $entry;
				if ( 'tree' === $entry['type'] ) {
					$queue[] = $entry['path'];
				}
			}
		}

		return $all;
	}

	private function commit_record( GitRepository $repo, $sha ) {
		$commit = $repo->read_object( $sha )->as_commit();

		return array(
			'sha'       => $sha,
			'message'   => $commit->message,
			'author'    => $commit->author,
			'committer' => $commit->committer,
			'parents'   => $commit->parents,
			'tree'      => $commit->tree,
		);
	}

	private function serialize_diff_tree( $diff ) {
		$serialized = array();
		foreach ( $diff as $name => $entry ) {
			if ( 'DELETE_PLACEHOLDER' === $entry ) {
				$serialized[ $name ] = array( 'status' => 'deleted' );
				continue;
			}
			$item = array(
				'name' => $entry->name,
				'mode' => $entry->mode,
				'sha'  => $entry->hash,
				'type' => $entry instanceof TreeEntry ? $this->entry_type( $entry ) : 'unknown',
			);
			if ( isset( $entry->content ) && is_array( $entry->content ) ) {
				$item['content'] = isset( $entry->content['type'] ) ? $entry->content : $this->serialize_diff_tree( $entry->content );
			}
			$serialized[ $name ] = $item;
		}

		return $serialized;
	}

	private function flatten_diff_tree( $diff, $prefix = '' ) {
		$files = array();
		foreach ( $diff as $name => $entry ) {
			$path = '' === $prefix ? $name : $prefix . '/' . $name;
			if ( 'DELETE_PLACEHOLDER' === $entry ) {
				$files[] = array( 'path' => $path, 'status' => 'deleted' );
				continue;
			}
			if ( isset( $entry->content ) && is_array( $entry->content ) && ! isset( $entry->content['type'] ) ) {
				$files = array_merge( $files, $this->flatten_diff_tree( $entry->content, $path ) );
				continue;
			}
			$files[] = array(
				'path'   => $path,
				'status' => 'modified',
				'sha'    => $entry->hash,
				'mode'   => $entry->mode,
			);
		}

		return $files;
	}

	private function apply_unified_diff_to_tree( $id, $base_ref, $diff ) {
		$updates      = array();
		$deletes      = array();
		$current_file = null;
		$old_path     = null;
		$new_path     = null;
		$hunks        = array();
		$lines        = preg_split( "/\r\n|\n|\r/", $diff );

		$flush = function () use ( &$updates, &$deletes, &$current_file, &$old_path, &$new_path, &$hunks, $id, $base_ref ) {
			if ( null === $current_file ) {
				return;
			}
			if ( '/dev/null' === $new_path ) {
				$deletes[] = $old_path;
			} else {
				$updates[] = array(
					'path'    => $new_path,
					'content' => $this->apply_hunks_to_file( $id, $base_ref, '/dev/null' === $old_path ? null : $old_path, $hunks ),
				);
			}
			$current_file = null;
			$old_path     = null;
			$new_path     = null;
			$hunks        = array();
		};

		foreach ( $lines as $line ) {
			if ( 0 === strpos( $line, 'diff --git ' ) ) {
				$flush();
				$current_file = $line;
				continue;
			}
			if ( null === $current_file ) {
				continue;
			}
			if ( 0 === strpos( $line, '--- ' ) ) {
				$old_path = $this->diff_path( substr( $line, 4 ) );
				continue;
			}
			if ( 0 === strpos( $line, '+++ ' ) ) {
				$new_path = $this->diff_path( substr( $line, 4 ) );
				continue;
			}
			if ( preg_match( '/^@@ -(\d+)(?:,\d+)? \+(\d+)(?:,\d+)? @@/', $line, $matches ) ) {
				$hunks[] = array(
					'old_start' => (int) $matches[1],
					'lines'     => array(),
				);
				continue;
			}
			if ( ! empty( $hunks ) ) {
				$hunks[ count( $hunks ) - 1 ]['lines'][] = $line;
			}
		}
		$flush();

		return array(
			'files'   => $updates,
			'deletes' => $deletes,
		);
	}

	private function apply_hunks_to_file( $id, $base_ref, $path, $hunks ) {
		$original = array();
		if ( null !== $path ) {
			try {
				$original = preg_split( "/\n/", $this->get_file( $id, $path, array( 'ref' => $base_ref ) )['content'] );
			} catch ( ApiError $e ) {
				$original = array();
			}
		}
		if ( array( '' ) === $original ) {
			$original = array();
		}

		$output    = array();
		$old_index = 0;
		foreach ( $hunks as $hunk ) {
			$hunk_old_index = max( 0, $hunk['old_start'] - 1 );
			while ( $old_index < $hunk_old_index && $old_index < count( $original ) ) {
				$output[] = $original[ $old_index++ ];
			}
			foreach ( $hunk['lines'] as $line ) {
				if ( '' === $line ) {
					continue;
				}
				$prefix = $line[0];
				$value  = substr( $line, 1 );
				if ( ' ' === $prefix ) {
					$output[] = $old_index < count( $original ) ? $original[ $old_index ] : $value;
					++$old_index;
				} elseif ( '-' === $prefix ) {
					++$old_index;
				} elseif ( '+' === $prefix ) {
					$output[] = $value;
				}
			}
		}
		while ( $old_index < count( $original ) ) {
			$output[] = $original[ $old_index++ ];
		}

		return implode( "\n", $output );
	}

	private function diff_path( $path ) {
		$path = trim( $path );
		if ( '/dev/null' === $path ) {
			return '/dev/null';
		}
		if ( 0 === strpos( $path, 'a/' ) || 0 === strpos( $path, 'b/' ) ) {
			return substr( $path, 2 );
		}

		return $path;
	}

	private function path_allowed_by_globs( $path, $include_globs, $exclude_globs ) {
		$include_globs = is_array( $include_globs ) ? $include_globs : array();
		$exclude_globs = is_array( $exclude_globs ) ? $exclude_globs : array();
		$included      = empty( $include_globs );
		foreach ( $include_globs as $glob ) {
			if ( fnmatch( $glob, $path ) ) {
				$included = true;
				break;
			}
		}
		foreach ( $exclude_globs as $glob ) {
			if ( fnmatch( $glob, $path ) ) {
				return false;
			}
		}

		return $included;
	}

	private function content_type_for_path( $path ) {
		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$types     = array(
			'css'  => 'text/css; charset=utf-8',
			'html' => 'text/html; charset=utf-8',
			'js'   => 'text/javascript; charset=utf-8',
			'json' => 'application/json',
			'md'   => 'text/markdown; charset=utf-8',
			'txt'  => 'text/plain; charset=utf-8',
			'xml'  => 'application/xml',
		);

		return $types[ $extension ] ?? 'application/octet-stream';
	}

	private function resolve_ref( GitRepository $repo, $ref ) {
		if ( preg_match( '/^[0-9a-f]{40}$/', $ref ) ) {
			return $ref;
		}
		try {
			return $repo->get_branch_tip( $ref );
		} catch ( GitException $e ) {
			return $repo->get_branch_tip( 'refs/heads/' . $ref );
		}
	}

	private function format_signature( $signature ) {
		$name  = $signature['name'] ?? 'PHP Git Server';
		$email = $signature['email'] ?? 'php-git-server@example.local';

		return $name . ' <' . $email . '>';
	}

	private function entry_type( TreeEntry $entry ) {
		if ( $entry->is_tree() ) {
			return 'tree';
		}
		if ( $entry->is_file() ) {
			return 'blob';
		}
		if ( TreeEntry::FILE_MODE_SYMBOLIC_LINK === $entry->get_mode_bucket() ) {
			return 'symlink';
		}
		if ( TreeEntry::FILE_MODE_COMMIT === $entry->get_mode_bucket() ) {
			return 'submodule';
		}

		return 'unknown';
	}

	private function paginate( $key, $items, $options ) {
		$limit  = min( 100, max( 1, (int) ( $options['limit'] ?? 20 ) ) );
		$cursor = (int) ( $options['cursor'] ?? 0 );
		$page   = array_slice( $items, $cursor, $limit );
		$next   = $cursor + count( $page );

		return array(
			$key           => $page,
			'items'        => $page,
			'next_cursor'  => $next < count( $items ) ? (string) $next : null,
			'nextCursor'   => $next < count( $items ) ? (string) $next : null,
			'has_more'     => $next < count( $items ),
			'hasMore'      => $next < count( $items ),
		);
	}

	private function read_metadata( $id ) {
		$path = $this->repo_path( $id ) . '/metadata.json';
		if ( ! file_exists( $path ) ) {
			throw new ApiError( 'repository not found', 404 );
		}

		return json_decode( file_get_contents( $path ), true );
	}

	private function write_metadata( $id, $metadata ) {
		file_put_contents( $this->repo_path( $id ) . '/metadata.json', json_encode( $metadata, JSON_PRETTY_PRINT ) );
	}

	private function repo_path( $id ) {
		return $this->root . '/repos/' . $this->safe_id( $id );
	}

	private function safe_id( $id ) {
		return str_replace( array( '/', '\\', '..' ), array( '__', '__', '_' ), trim( $id ) );
	}

	private function ensure_dir( $path ) {
		if ( ! is_dir( $path ) ) {
			mkdir( $path, 0755, true );
		}
	}
}
