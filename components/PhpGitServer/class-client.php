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

	public function generateJwt( $repo_id = null, $scopes = array( 'git:write', 'git:read' ), $ttl = 31536000, $subject = 'php-toolkit', $options = array() ) {
		return $this->generate_jwt( $repo_id, $scopes, $ttl, $subject, $options );
	}

	public function create_repo( $options = array() ) {
		$id   = $options['id'] ?? $options['repo'] ?? null;
		if ( null === $id || '' === (string) $id ) {
			$id = $this->new_repo_id();
		}
		$ttl  = $options['ttl'] ?? 3600;
		$body = $this->create_repo_body( $options );
		$data = $this->request( 'POST', '/repos', $body, $this->generate_jwt( $id, array( 'repo:write', 'git:write', 'git:read' ), $ttl ) );
		if ( isset( $data['repo_id'] ) && ! isset( $data['id'] ) ) {
			$data['id'] = $data['repo_id'];
		}
		if ( ! isset( $data['defaultBranch'], $data['default_branch'] ) ) {
			if ( isset( $options['defaultBranch'] ) ) {
				$data['defaultBranch'] = $options['defaultBranch'];
			} elseif ( isset( $options['default_branch'] ) ) {
				$data['default_branch'] = $options['default_branch'];
			}
		}

		return new RemoteRepository( $this, $data );
	}

	public function createRepo( $options = array() ) {
		return $this->create_repo( $options );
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

	public function findOne( $options ) {
		return $this->find_one( $options );
	}

	public function list_repos( $options = array() ) {
		return $this->request( 'GET', '/repos' . $this->query( $options ), null, $this->generate_jwt( null, array( 'org:read' ) ) );
	}

	public function listRepos( $options = array() ) {
		return $this->list_repos( $options );
	}

	public function update_repo( $repo_id, $updates ) {
		return $this->request( 'PATCH', '/repos/' . $this->repo_path_id( $repo_id ), $updates, $this->generate_jwt( $repo_id, array( 'repo:write', 'git:read' ) ) );
	}

	public function updateRepo( $repo_id, $updates ) {
		return $this->update_repo( $repo_id, $updates );
	}

	public function delete_repo( $repo_id ) {
		return $this->request( 'DELETE', '/repos/' . $this->repo_path_id( $repo_id ), null, $this->generate_jwt( $repo_id, array( 'repo:write' ) ) );
	}

	public function deleteRepo( $repo_id ) {
		return $this->delete_repo( $repo_id );
	}

	public function create_git_credential( $options ) {
		$repo_id = $options['repoId'] ?? $options['repo_id'] ?? $options['repo'] ?? null;
		if ( null === $repo_id || '' === (string) $repo_id ) {
			throw new \InvalidArgumentException( 'repoId is required' );
		}
		$body = $options;
		unset( $body['repoId'], $body['repo_id'], $body['repo'], $body['id'] );

		return $this->credential_response(
			$this->request( 'POST', '/repos/' . $this->repo_path_id( $repo_id ) . '/git-credentials', $body, $this->generate_jwt( $repo_id, array( 'repo:write' ) ) )
		);
	}

	public function createGitCredential( $options ) {
		return $this->create_git_credential( $options );
	}

	public function update_git_credential( $options ) {
		$repo_id = $options['repoId'] ?? $options['repo_id'] ?? $options['repo'] ?? null;
		$id      = $options['id'] ?? $options['credentialId'] ?? $options['credential_id'] ?? null;
		if ( null === $repo_id || '' === (string) $repo_id ) {
			throw new \InvalidArgumentException( 'repoId is required' );
		}
		if ( null === $id || '' === (string) $id ) {
			throw new \InvalidArgumentException( 'id is required' );
		}
		$body = $options;
		unset( $body['repoId'], $body['repo_id'], $body['repo'], $body['id'], $body['credentialId'], $body['credential_id'] );

		return $this->credential_response(
			$this->request( 'PUT', '/repos/' . $this->repo_path_id( $repo_id ) . '/git-credentials/' . rawurlencode( $id ), $body, $this->generate_jwt( $repo_id, array( 'repo:write' ) ) )
		);
	}

	public function updateGitCredential( $options ) {
		return $this->update_git_credential( $options );
	}

	public function delete_git_credential( $options ) {
		$repo_id = $options['repoId'] ?? $options['repo_id'] ?? $options['repo'] ?? null;
		$id      = $options['id'] ?? $options['credentialId'] ?? $options['credential_id'] ?? null;
		if ( null === $repo_id || '' === (string) $repo_id ) {
			throw new \InvalidArgumentException( 'repoId is required' );
		}
		if ( null === $id || '' === (string) $id ) {
			throw new \InvalidArgumentException( 'id is required' );
		}

		return $this->request( 'DELETE', '/repos/' . $this->repo_path_id( $repo_id ) . '/git-credentials/' . rawurlencode( $id ), null, $this->generate_jwt( $repo_id, array( 'repo:write' ) ) );
	}

	public function deleteGitCredential( $options ) {
		return $this->delete_git_credential( $options );
	}

	public function request_repo( $repo_id, $method, $path, $body = null, $scopes = array( 'git:read' ) ) {
		return $this->request( $method, '/repos/' . $this->repo_path_id( $repo_id ) . $path, $body, $this->generate_jwt( $repo_id, $scopes ) );
	}

	public function request_repo_ndjson( $repo_id, $method, $path, $lines, $scopes = array( 'git:read' ) ) {
		return $this->request( $method, '/repos/' . $this->repo_path_id( $repo_id ) . $path, $this->encode_ndjson( $lines ), $this->generate_jwt( $repo_id, $scopes ), true, 'application/x-ndjson', true );
	}

	public function request_repo_raw( $repo_id, $method, $path, $body = null, $scopes = array( 'git:read' ) ) {
		return $this->request( $method, '/repos/' . $this->repo_path_id( $repo_id ) . $path, $body, $this->generate_jwt( $repo_id, $scopes ), false );
	}

	public function request_repo_headers( $repo_id, $method, $path, $body = null, $scopes = array( 'git:read' ) ) {
		return $this->request_headers( $method, '/repos/' . $this->repo_path_id( $repo_id ) . $path, $body, $this->generate_jwt( $repo_id, $scopes ) );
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

		return $scheme . '://t:' . rawurlencode( $token ) . '@' . $host . $port . $path . '/' . $this->git_repo_path_id( $repo_id ) . $suffix;
	}

	public function remoteUrl( $repo_id, $permissions = array( 'git:read', 'git:write' ), $ttl = 31536000, $options = array() ) {
		return $this->remote_url( $repo_id, $permissions, $ttl, $options );
	}

	public static function parse_signature_header( $header ) {
		$parts = array();
		foreach ( explode( ',', (string) $header ) as $part ) {
			$pair = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $pair ) || '' === $pair[0] ) {
				continue;
			}
			$parts[ $pair[0] ] = $pair[1];
		}
		if ( ! isset( $parts['t'], $parts['sha256'] ) || ! ctype_digit( (string) $parts['t'] ) || ! preg_match( '/^[0-9a-f]{64}$/i', (string) $parts['sha256'] ) ) {
			return array(
				'valid' => false,
				'error' => 'Invalid signature header format',
			);
		}

		return array(
			'valid'     => true,
			'timestamp' => (int) $parts['t'],
			'sha256'    => strtolower( $parts['sha256'] ),
		);
	}

	public static function parseSignatureHeader( $header ) {
		return self::parse_signature_header( $header );
	}

	public static function validate_webhook_signature( $payload, $signature_header, $secret, $options = array() ) {
		if ( ! is_string( $signature_header ) || '' === trim( $signature_header ) ) {
			return array(
				'valid' => false,
				'error' => 'Missing or invalid X-PHP-Git-Server-Signature header',
			);
		}
		$parsed = self::parse_signature_header( $signature_header );
		if ( empty( $parsed['valid'] ) ) {
			return $parsed;
		}

		$now = $options['now'] ?? time();
		$max_age = $options['max_age_seconds'] ?? $options['maxAgeSeconds'] ?? 300;
		$timestamp = $parsed['timestamp'];
		if ( $max_age > 0 && $timestamp < $now - $max_age ) {
			return array(
				'valid'    => false,
				'error'    => 'Webhook timestamp too old (' . ( $now - $timestamp ) . ' seconds)',
				'timestamp' => $timestamp,
			);
		}
		if ( $max_age > 0 && $timestamp > $now + $max_age ) {
			return array(
				'valid'    => false,
				'error'    => 'Webhook timestamp is in the future',
				'timestamp' => $timestamp,
			);
		}

		$payload = (string) $payload;
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $payload, (string) $secret );
		if ( ! hash_equals( $expected, $parsed['sha256'] ) ) {
			return array(
				'valid'    => false,
				'error'    => 'Invalid signature',
				'timestamp' => $timestamp,
			);
		}

		return array(
			'valid'     => true,
			'timestamp' => $timestamp,
			'signature' => $parsed['sha256'],
		);
	}

	public static function validateWebhookSignature( $payload, $signature_header, $secret, $options = array() ) {
		return self::validate_webhook_signature( $payload, $signature_header, $secret, $options );
	}

	public static function validate_webhook( $payload, $headers, $secret, $options = array() ) {
		$signature_header = self::header_value( $headers, 'x-php-git-server-signature' );
		if ( null === $signature_header ) {
			$signature_header = self::header_value( $headers, 'x-pierre-signature' );
		}
		$result = self::validate_webhook_signature( $payload, $signature_header, $secret, $options );
		$event_type = self::header_value( $headers, 'x-php-git-server-event' );
		if ( null === $event_type ) {
			$event_type = self::header_value( $headers, 'x-pierre-event' );
		}
		if ( $event_type ) {
			$result['eventType'] = $event_type;
			$result['event_type'] = $event_type;
		}
		if ( empty( $result['valid'] ) ) {
			return $result;
		}

		$decoded = json_decode( (string) $payload, true );
		if ( ! is_array( $decoded ) ) {
			return array_merge(
				$result,
				array(
					'valid' => false,
					'error' => 'Invalid JSON payload',
				)
			);
		}
		$result['payload'] = $decoded;

		return $result;
	}

	public static function validateWebhook( $payload, $headers, $secret, $options = array() ) {
		return self::validate_webhook( $payload, $headers, $secret, $options );
	}

	private function request( $method, $path, $body, $token, $decode_json = true, $content_type = 'application/json', $raw_body = false ) {
		$url     = $this->base_url . $path;
		$headers = array(
			'Authorization: Bearer ' . $token,
			'Content-Type: ' . $content_type,
		);
		$content = null === $body ? null : ( $raw_body ? (string) $body : json_encode( $body ) );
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

	private function encode_ndjson( $lines ) {
		$encoded = array();
		foreach ( $lines as $line ) {
			$encoded[] = json_encode( $line );
		}

		return implode( "\n", $encoded ) . "\n";
	}

	private function request_headers( $method, $path, $body, $token ) {
		$url     = $this->base_url . $path;
		$headers = array(
			'Authorization: Bearer ' . $token,
			'Content-Type: application/json',
		);
		$content = null === $body ? null : json_encode( $body );
		$result = file_get_contents(
			$url,
			false,
			stream_context_create(
				array(
					'http' => array(
						'method'        => $method,
						'header'        => implode( "\r\n", $headers ),
						'content'       => $content,
						'ignore_errors' => true,
					),
				)
			)
		);
		$response_headers = $http_response_header ?? array();
		$status = $this->status_code( $response_headers );
		if ( $status < 200 || $status >= 300 ) {
			$body = false === $result ? '' : (string) $result;
			$data = '' === $body ? array() : json_decode( $body, true );
			throw new ApiError( is_array( $data ) ? ( $data['error'] ?? 'api error' ) : 'api error', $status, is_array( $data ) ? $data : array() );
		}

		return $this->header_response( $status, $response_headers );
	}

	private function header_response( $status, $headers ) {
		$response = array(
			'status_code' => $status,
			'headers'     => array(),
		);
		foreach ( $headers as $header ) {
			$parts = explode( ':', $header, 2 );
			if ( 2 !== count( $parts ) ) {
				continue;
			}
			$name  = strtolower( trim( $parts[0] ) );
			$value = trim( $parts[1] );
			$response['headers'][ $name ] = $value;
		}
		foreach ( array( 'etag', 'last-modified', 'content-type', 'content-length', 'accept-ranges' ) as $name ) {
			if ( isset( $response['headers'][ $name ] ) ) {
				$response[ str_replace( '-', '_', $name ) ] = $response['headers'][ $name ];
			}
		}
		if ( isset( $response['content_length'] ) ) {
			$response['size'] = (int) $response['content_length'];
		}

		return $response;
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

	private function create_repo_body( $options ) {
		$body = $options;
		unset( $body['id'], $body['repo'], $body['ttl'] );
		if ( isset( $body['defaultBranch'] ) && ! isset( $body['default_branch'] ) ) {
			$body['default_branch'] = $body['defaultBranch'];
		}
		unset( $body['defaultBranch'] );
		if ( isset( $body['baseRepo'] ) && ! isset( $body['base_repo'] ) ) {
			$body['base_repo'] = $body['baseRepo'];
		}
		unset( $body['baseRepo'] );
		if ( isset( $body['base_repo'] ) && is_array( $body['base_repo'] ) ) {
			$body['base_repo'] = $this->create_repo_base_repo_body( $body['base_repo'] );
		}

		return $body;
	}

	private function new_repo_id() {
		$bytes = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex = bin2hex( $bytes );

		return substr( $hex, 0, 8 ) . '-' .
			substr( $hex, 8, 4 ) . '-' .
			substr( $hex, 12, 4 ) . '-' .
			substr( $hex, 16, 4 ) . '-' .
			substr( $hex, 20 );
	}

	private function create_repo_base_repo_body( $base_repo ) {
		if ( isset( $base_repo['defaultBranch'] ) && ! isset( $base_repo['default_branch'] ) ) {
			$base_repo['default_branch'] = $base_repo['defaultBranch'];
		}
		if ( isset( $base_repo['upstreamHost'] ) && ! isset( $base_repo['upstream_host'] ) ) {
			$base_repo['upstream_host'] = $base_repo['upstreamHost'];
		}
		if ( isset( $base_repo['auth'] ) && is_array( $base_repo['auth'] ) && isset( $base_repo['auth']['authType'] ) && ! isset( $base_repo['auth']['auth_type'] ) ) {
			$base_repo['auth']['auth_type'] = $base_repo['auth']['authType'];
		}
		unset( $base_repo['defaultBranch'], $base_repo['upstreamHost'], $base_repo['auth']['authType'] );
		if ( isset( $base_repo['id'] ) && ! isset( $base_repo['name'] ) ) {
			$source_id                   = trim( (string) $base_repo['id'], '/' );
			$parts                       = explode( '/', $source_id, 2 );
			$base_repo['provider']       = $base_repo['provider'] ?? 'php-git-server';
			$base_repo['owner']          = $base_repo['owner'] ?? ( $parts[0] ?? '' );
			$base_repo['operation']      = $base_repo['operation'] ?? 'fork';
			$base_repo['name']           = $parts[1] ?? $source_id;
			$base_repo['default_branch'] = $base_repo['default_branch'] ?? 'main';
		}
		unset( $base_repo['id'] );

		return $base_repo;
	}

	private function credential_response( $data ) {
		if ( isset( $data['created_at'] ) && ! isset( $data['createdAt'] ) ) {
			$data['createdAt'] = $data['created_at'];
		}

		return $data;
	}

	private function repo_path_id( $repo_id ) {
		return rawurlencode( $repo_id );
	}

	private function git_repo_path_id( $repo_id ) {
		return str_replace( '%2F', '/', rawurlencode( $repo_id ) );
	}

	private function is_assoc( $value ) {
		if ( array() === $value ) {
			return false;
		}

		return array_keys( $value ) !== range( 0, count( $value ) - 1 );
	}

	private static function header_value( $headers, $name ) {
		if ( ! is_array( $headers ) ) {
			return null;
		}
		foreach ( $headers as $key => $value ) {
			if ( strtolower( (string) $key ) !== strtolower( $name ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				return (string) reset( $value );
			}

			return (string) $value;
		}

		return null;
	}
}
