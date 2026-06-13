<?php

declare(strict_types=1);

namespace PhpGitServer\Auth;

use PhpGitServer\Config;
use RuntimeException;
use WordPress\PhpGitServer\Jwt;

final class JwtIssuer {
	public function __construct(private readonly Config $config) {}

	public function repoToken(string $repo, array $scopes, int $ttlSeconds = 3600, array $options = []): string {
		RepoPattern::assertRepoId($repo);
		$now = time();

		$claims = [
			'iss' => 'php-git-server',
			'sub' => 'provisioned-token',
			'repo' => $repo,
			'scopes' => array_values($scopes),
			'iat' => $now,
			'exp' => $now + $ttlSeconds,
		];
		if (isset($options['refPolicies'])) {
			$claims['refPolicies'] = $options['refPolicies'];
		}

		return Jwt::sign($claims, $this->privateKey());
	}

	public function publicKey(): string {
		$details = openssl_pkey_get_details(openssl_pkey_get_private($this->privateKey()));
		if (!is_array($details) || !isset($details['key'])) {
			throw new RuntimeException('jwt_public_key_export_failed');
		}

		return $details['key'];
	}

	private function privateKey(): string {
		$file = $this->config->jwtPrivateKeyFile;
		if (is_file($file)) {
			return (string) file_get_contents($file);
		}
		$dir = dirname($file);
		if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
			throw new RuntimeException('jwt_key_directory_create_failed');
		}
		$key = openssl_pkey_new([
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
			'private_key_bits' => 2048,
		]);
		if ($key === false || !openssl_pkey_export($key, $pem)) {
			throw new RuntimeException('jwt_key_generation_failed');
		}
		file_put_contents($file, $pem, LOCK_EX);
		chmod($file, 0600);

		return $pem;
	}
}
