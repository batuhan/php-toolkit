<?php

namespace WordPress\PhpGitServer;

class Client {
	private $name;
	private $key;
	private $base_url;

	public function __construct( $options ) {
		$this->name     = $options['name'];
		$this->key      = $options['key'];
		$this->base_url = rtrim( $options['baseUrl'] ?? $options['base_url'] ?? 'http://localhost:8080/api', '/' );
	}

	public function generate_jwt( $repo_id = null, $scopes = array( 'git:write', 'git:read' ), $ttl = 31536000, $subject = 'php-toolkit', $options = array() ) {
		$now    = time();
		$claims = array(
			'iss'    => $this->name,
			'sub'    => $subject,
			'scopes' => array_values( $scopes ),
			'iat'    => $now,
			'exp'    => $now + $ttl,
		);
		if ( null !== $repo_id ) {
			$claims['repo'] = $repo_id;
		}
		if ( isset( $options['refPolicies'] ) ) {
			$claims['refPolicies'] = $options['refPolicies'];
		} elseif ( isset( $options['ref_policies'] ) ) {
			$claims['refPolicies'] = $options['ref_policies'];
		}

		return Jwt::sign( $claims, $this->key );
	}

	public function create_repo( $options = array() ) {
		$id   = $options['id'] ?? $options['repo'] ?? null;
		$data = $this->request( 'POST', '/repos', $options, $this->generate_jwt( $id, array( 'repo:write', 'git:write', 'git:read' ) ) );

		return new RemoteRepository( $this, $data );
	}

	public function find_one( $options ) {
		$id = $options['id'];
		try {
			$data = $this->request( 'GET', '/repos/' . $this->repo_path_id( $id ), null, $this->generate_jwt( $id, array( 'git:read' ) ) );
			return new RemoteRepository( $this, $data );
		} catch ( ApiError $e ) {
			if ( 404 === $e->status_code ) {
				return null;
			}
			throw $e;
		}
	}

	public function list_repos( $options = array() ) {
		return $this->request( 'GET', '/repos' . $this->query( $options ), null, $this->generate_jwt( null, array( 'org:read' ) ) );
	}

	public function update_repo( $repo_id, $updates ) {
		return $this->request( 'PATCH', '/repos/' . $this->repo_path_id( $repo_id ), $updates, $this->generate_jwt( $repo_id, array( 'repo:write', 'git:read' ) ) );
	}

	public function delete_repo( $repo_id ) {
		return $this->request( 'DELETE', '/repos/' . $this->repo_path_id( $repo_id ), null, $this->generate_jwt( $repo_id, array( 'repo:write' ) ) );
	}

	public function request_repo( $repo_id, $method, $path, $body = null, $scopes = array( 'git:read' ) ) {
		return $this->request( $method, '/repos/' . $this->repo_path_id( $repo_id ) . $path, $body, $this->generate_jwt( $repo_id, $scopes ) );
	}

	public function request_repo_raw( $repo_id, $method, $path, $body = null, $scopes = array( 'git:read' ) ) {
		return $this->request( $method, '/repos/' . $this->repo_path_id( $repo_id ) . $path, $body, $this->generate_jwt( $repo_id, $scopes ), false );
	}

	public function remote_url( $repo_id, $permissions = array( 'git:read', 'git:write' ), $ttl = 31536000, $options = array() ) {
		if ( is_array( $permissions ) && $this->is_assoc( $permissions ) ) {
			$options     = $permissions;
			$permissions = $options['permissions'] ?? array( 'git:read', 'git:write' );
			$ttl         = $options['ttl'] ?? $ttl;
		}
		$token = $this->generate_jwt( $repo_id, $permissions, $ttl, $options['subject'] ?? 'php-toolkit', $options );
		$parts = parse_url( preg_replace( '#/api$#', '', $this->base_url ) );
		$scheme = $parts['scheme'] ?? 'http';
		$host = $parts['host'] ?? 'localhost';
		$port = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path = rtrim( $parts['path'] ?? '', '/' );
		$suffix = '.git';
		if ( ! empty( $options['ephemeral'] ) || ( isset( $options['namespace'] ) && 'ephemeral' === $options['namespace'] ) ) {
			$suffix = '+ephemeral.git';
		} elseif ( ! empty( $options['import'] ) || ( isset( $options['namespace'] ) && 'import' === $options['namespace'] ) ) {
			$suffix = '+import.git';
		}

		return $scheme . '://t:' . rawurlencode( $token ) . '@' . $host . $port . $path . '/' . $this->repo_path_id( $repo_id ) . $suffix;
	}

	private function request( $method, $path, $body, $token, $decode_json = true ) {
		$url     = $this->base_url . $path;
		$headers = array(
			'Authorization: Bearer ' . $token,
			'Content-Type: application/json',
		);
		$content = null === $body ? null : json_encode( $body );
		$context = stream_context_create(
			array(
				'http' => array(
					'method'        => $method,
					'header'        => implode( "\r\n", $headers ),
					'content'       => $content,
					'ignore_errors' => true,
				),
			)
		);
		$result = file_get_contents( $url, false, $context );
		$status = $this->status_code( $http_response_header ?? array() );
		$result = false === $result ? '' : $result;
		$data   = '' === $result ? array() : json_decode( $result, true );
		if ( $status < 200 || $status >= 300 ) {
			throw new ApiError( $data['error'] ?? 'api error', $status, is_array( $data ) ? $data : array() );
		}
		if ( ! $decode_json ) {
			return $result;
		}

		return is_array( $data ) ? $data : array();
	}

	private function status_code( $headers ) {
		foreach ( $headers as $header ) {
			if ( preg_match( '#^HTTP/\S+\s+(\d+)#', $header, $matches ) ) {
				return (int) $matches[1];
			}
		}

		return 0;
	}

	private function query( $options ) {
		return empty( $options ) ? '' : '?' . http_build_query( $options );
	}

	private function repo_path_id( $repo_id ) {
		return str_replace( '%2F', '/', rawurlencode( $repo_id ) );
	}

	private function is_assoc( $value ) {
		if ( array() === $value ) {
			return false;
		}

		return array_keys( $value ) !== range( 0, count( $value ) - 1 );
	}
}
