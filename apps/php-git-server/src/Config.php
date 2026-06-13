<?php

declare(strict_types=1);

namespace PhpGitServer;

final class Config {
	public function __construct(
		public readonly string $dbDsn,
		public readonly string $dbUser,
		public readonly string $dbPassword,
		public readonly string $adminPassword,
		public readonly string $dataDir,
		public readonly string $publicBaseUrl,
		public readonly string $jwtPrivateKeyFile
	) {}

	public static function fromEnvironment(): self {
		$dataDir = rtrim((string) getenv('PHP_GIT_SERVER_DATA_DIR') ?: dirname(__DIR__) . '/var', '/');

		return new self(
			dbDsn: (string) getenv('DB_DSN') ?: 'mysql:host=127.0.0.1;dbname=php_git_server;charset=utf8mb4',
			dbUser: (string) getenv('DB_USER') ?: 'php_git_server',
			dbPassword: (string) getenv('DB_PASSWORD') ?: 'php_git_server',
			adminPassword: (string) getenv('PHP_GIT_SERVER_ADMIN_PASSWORD') ?: 'admin',
			dataDir: $dataDir,
			publicBaseUrl: rtrim((string) getenv('PHP_GIT_SERVER_PUBLIC_BASE_URL') ?: 'http://localhost:8080', '/'),
			jwtPrivateKeyFile: (string) getenv('PHP_GIT_SERVER_JWT_PRIVATE_KEY_FILE') ?: $dataDir . '/jwt-private.pem'
		);
	}
}
