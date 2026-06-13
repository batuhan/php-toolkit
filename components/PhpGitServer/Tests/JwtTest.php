<?php

use PHPUnit\Framework\TestCase;
use WordPress\PhpGitServer\Jwt;

class PhpGitServerJwtTest extends TestCase {
	public function test_rs256_round_trip() {
		$key = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
				'private_key_bits' => 2048,
			)
		);
		openssl_pkey_export( $key, $private_key );
		$details    = openssl_pkey_get_details( $key );
		$public_key = $details['key'];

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
}
