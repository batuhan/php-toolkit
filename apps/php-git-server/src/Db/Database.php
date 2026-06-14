<?php

declare(strict_types=1);

namespace PhpGitServer\Db;

use PhpGitServer\Config;
use PDO;

final class Database {
	private ?PDO $pdo = null;

	public function __construct(private readonly Config $config) {}

	public function pdo(): PDO {
		if ($this->pdo === null) {
			$this->pdo = new PDO(
				$this->config->dbDsn,
				$this->config->dbUser,
				$this->config->dbPassword,
				[
					PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
					PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
				]
			);
		}

		return $this->pdo;
	}

	public function migrate(): void {
		$pdo = $this->pdo();
		$pdo->exec(
			'CREATE TABLE IF NOT EXISTS provisioning_tokens (
				id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
				label VARCHAR(191) NOT NULL,
				token_hash CHAR(64) NOT NULL UNIQUE,
				repo_pattern VARCHAR(255) NOT NULL,
				scopes_json JSON NOT NULL,
				expires_at DATETIME NULL,
				created_at DATETIME NOT NULL,
				last_used_at DATETIME NULL,
				revoked_at DATETIME NULL
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
		);
		$pdo->exec(
			'CREATE TABLE IF NOT EXISTS repositories (
				id VARCHAR(255) PRIMARY KEY,
				default_branch VARCHAR(191) NOT NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
		);
		$pdo->exec(
			'CREATE TABLE IF NOT EXISTS signing_keys (
				id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
				label VARCHAR(191) NOT NULL,
				key_type VARCHAR(32) NOT NULL,
				public_key TEXT NOT NULL,
				fingerprint CHAR(64) NOT NULL UNIQUE,
				created_at DATETIME NOT NULL,
				revoked_at DATETIME NULL
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
		);
	}
}
