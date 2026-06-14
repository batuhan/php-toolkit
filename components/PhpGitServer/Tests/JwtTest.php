<?php

use PHPUnit\Framework\TestCase;
use WordPress\PhpGitServer\Jwt;
use WordPress\PhpGitServer\PhpGitServerException;

class PhpGitServerJwtTest extends TestCase {
	public function test_rs256_round_trip() {
		list( $private_key, $public_key ) = $this->rsa_key_pair();

		$token  = Jwt::sign(
			array(
				'iss'    => 'test',
				'repo'   => 'demo/repo',
				'scopes' => array( 'git:read' ),
				'iat'    => time(),
				'exp'    => time() + 60,
			),
			$private_key
		);
		$claims = Jwt::verify( $token, $public_key, array( 'repo' => 'demo/repo', 'scope' => 'git:read' ) );

		$this->assertSame( 'demo/repo', $claims['repo'] );
	}

	public function test_es256_round_trip() {
		list( $private_key, $public_key ) = $this->ec_key_pair();

		$token  = Jwt::sign(
			array(
				'iss'    => 'test',
				'repo'   => 'demo/repo',
				'scopes' => array( 'git:write' ),
				'iat'    => 1000,
				'exp'    => 1060,
			),
			$private_key
		);
		$claims = Jwt::verify( $token, $public_key, array( 'repo' => 'demo/repo', 'scope' => 'git:read', 'now' => 1020 ) );

		$this->assertSame( 'demo/repo', $claims['repo'] );
		$this->assertSame( array( 'git:write' ), $claims['scopes'] );
	}

	public function test_expired_token_is_rejected() {
		list( $private_key, $public_key ) = $this->rsa_key_pair();
		$token = Jwt::sign(
			array(
				'repo'   => 'demo/repo',
				'scopes' => array( 'git:read' ),
				'exp'    => 1000,
			),
			$private_key
		);

		$this->expectException( PhpGitServerException::class );
		$this->expectExceptionMessage( 'JWT has expired' );
		Jwt::verify( $token, $public_key, array( 'repo' => 'demo/repo', 'scope' => 'git:read', 'now' => 1001 ) );
	}

	public function test_not_yet_valid_token_is_rejected() {
		list( $private_key, $public_key ) = $this->rsa_key_pair();
		$token = Jwt::sign(
			array(
				'repo'   => 'demo/repo',
				'scopes' => array( 'git:read' ),
				'nbf'    => 1001,
				'exp'    => 1060,
			),
			$private_key
		);

		$this->expectException( PhpGitServerException::class );
		$this->expectExceptionMessage( 'JWT is not valid yet' );
		Jwt::verify( $token, $public_key, array( 'repo' => 'demo/repo', 'scope' => 'git:read', 'now' => 1000 ) );
	}

	public function test_repo_mismatch_is_rejected() {
		list( $private_key, $public_key ) = $this->rsa_key_pair();
		$token = Jwt::sign(
			array(
				'repo'   => 'demo/repo',
				'scopes' => array( 'git:read' ),
				'exp'    => time() + 60,
			),
			$private_key
		);

		$this->expectException( PhpGitServerException::class );
		$this->expectExceptionMessage( 'JWT repo claim does not match requested repository' );
		Jwt::verify( $token, $public_key, array( 'repo' => 'other/repo', 'scope' => 'git:read' ) );
	}

	public function test_required_scope_is_enforced() {
		list( $private_key, $public_key ) = $this->rsa_key_pair();
		$token = Jwt::sign(
			array(
				'repo'   => 'demo/repo',
				'scopes' => array( 'git:read' ),
				'exp'    => time() + 60,
			),
			$private_key
		);

		$this->expectException( PhpGitServerException::class );
		$this->expectExceptionMessage( 'JWT does not include required scope' );
		Jwt::verify( $token, $public_key, array( 'repo' => 'demo/repo', 'scope' => 'git:write' ) );
	}

	public function test_exp_claim_is_required() {
		list( $private_key, $public_key ) = $this->rsa_key_pair();
		$token = Jwt::sign(
			array(
				'repo'   => 'demo/repo',
				'scopes' => array( 'git:read' ),
			),
			$private_key
		);

		$this->expectException( PhpGitServerException::class );
		$this->expectExceptionMessage( 'JWT exp claim is required' );
		Jwt::verify( $token, $public_key, array( 'repo' => 'demo/repo', 'scope' => 'git:read' ) );
	}

	public function test_scopes_claim_must_be_an_array() {
		list( $private_key, $public_key ) = $this->rsa_key_pair();
		$token = Jwt::sign(
			array(
				'repo'   => 'demo/repo',
				'scopes' => 'git:read',
				'exp'    => 1060,
			),
			$private_key
		);

		$this->expectException( PhpGitServerException::class );
		$this->expectExceptionMessage( 'JWT scopes claim must be an array' );
		Jwt::verify( $token, $public_key, array( 'repo' => 'demo/repo', 'scope' => 'git:read', 'now' => 1020 ) );
	}

	public function test_tampered_payload_is_rejected() {
		list( $private_key, $public_key ) = $this->rsa_key_pair();
		$token = Jwt::sign(
			array(
				'repo'   => 'demo/repo',
				'scopes' => array( 'git:read' ),
			),
			$private_key
		);
		$parts = explode( '.', $token );
		$parts[1] = Jwt::base64url_encode( json_encode( array( 'repo' => 'demo/repo', 'scopes' => array( 'git:write' ) ) ) );

		$this->expectException( PhpGitServerException::class );
		$this->expectExceptionMessage( 'JWT signature verification failed' );
		Jwt::verify( implode( '.', $parts ), $public_key, array( 'repo' => 'demo/repo', 'scope' => 'git:read' ) );
	}

	public function test_unsupported_algorithm_is_rejected() {
		$token = Jwt::base64url_encode( json_encode( array( 'alg' => 'none', 'typ' => 'JWT' ) ) ) . '.' .
			Jwt::base64url_encode( json_encode( array( 'repo' => 'demo/repo', 'scopes' => array( 'git:read' ) ) ) ) . '.';

		$this->expectException( PhpGitServerException::class );
		$this->expectExceptionMessage( 'Unsupported JWT algorithm' );
		Jwt::verify( $token, 'not-a-key', array( 'repo' => 'demo/repo', 'scope' => 'git:read' ) );
	}

	private function rsa_key_pair() {
		$key = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
				'private_key_bits' => 2048,
			)
		);
		openssl_pkey_export( $key, $private_key );
		$details = openssl_pkey_get_details( $key );

		return array( $private_key, $details['key'] );
	}

	private function ec_key_pair() {
		$key = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_EC,
				'curve_name'       => 'prime256v1',
			)
		);
		openssl_pkey_export( $key, $private_key );
		$details = openssl_pkey_get_details( $key );

		return array( $private_key, $details['key'] );
	}
}
