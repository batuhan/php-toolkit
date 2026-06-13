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

	public function generate_jwt( $repo_id = null, $scopes = array( 'git:write', 'git:read' ), $ttl = 31536000, $subject = 'php-toolkit' ) {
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
			$data = $this->request( 'GET', '/repos/' . rawurlencode( $id ), null, $this->generate_jwt( $id, array( 'git:read' ) ) );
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

	public function request_repo( $repo_id, $method, $path, $body = null, $scopes = array( 'git:read' ) ) {
		return $this->request( $method, '/repos/' . rawurlencode( $repo_id ) . $path, $body, $this->generate_jwt( $repo_id, $scopes ) );
	}

	public function remote_url( $repo_id, $permissions = array( 'git:read', 'git:write' ), $ttl = 31536000 ) {
		$token = $this->generate_jwt( $repo_id, $permissions, $ttl );
		$parts = parse_url( preg_replace( '#/api$#', '', $this->base_url ) );
		$scheme = $parts['scheme'] ?? 'http';
		$host = $parts['host'] ?? 'localhost';
		$port = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path = rtrim( $parts['path'] ?? '', '/' );

		return $scheme . '://t:' . rawurlencode( $token ) . '@' . $host . $port . $path . '/' . rawurlencode( $repo_id ) . '.git';
	}

	private function request( $method, $path, $body, $token ) {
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
		$data   = '' === $result ? array() : json_decode( $result, true );
		if ( $status < 200 || $status >= 300 ) {
			throw new ApiError( $data['error'] ?? 'api error', $status, is_array( $data ) ? $data : array() );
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
}
