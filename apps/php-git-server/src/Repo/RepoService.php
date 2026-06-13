<?php

declare(strict_types=1);

namespace PhpGitServer\Repo;

use PhpGitServer\Auth\JwtIssuer;
use PhpGitServer\Auth\RepoPattern;
use PhpGitServer\Config;
use PhpGitServer\Db\Database;
use Throwable;
use WordPress\PhpGitServer\RepositoryStore;

final class RepoService {
	private RepositoryStore $store;

	public function __construct(
		private readonly Config $config,
		private readonly Database $db,
		private readonly JwtIssuer $jwt
	) {
		$this->store = new RepositoryStore($this->config->dataDir . '/repositories');
	}

	public function create(string $id, ?string $defaultBranch = null, array $options = []): array {
		RepoPattern::assertRepoId($id);
		if (null !== $defaultBranch) {
			$options += ['default_branch' => $defaultBranch];
		}
		$record = $this->store->create_repo($id, $options);
		$this->remember($id, (string) ($record['default_branch'] ?? $record['defaultBranch'] ?? $defaultBranch ?? 'main'));

		return $this->withRemote($record);
	}

	public function ensure(string $id, string $defaultBranch = 'main'): array {
		RepoPattern::assertRepoId($id);
		if ($this->exists($id)) {
			$record = $this->store->repo_record($id);
			$this->remember($id, (string) ($record['default_branch'] ?? $defaultBranch));

			return $this->withRemote($record);
		}

		return $this->create($id, $defaultBranch);
	}

	public function exists(string $id): bool {
		RepoPattern::assertRepoId($id);
		try {
			$this->store->repo_record($id);

			return true;
		} catch (Throwable) {
			return false;
		}
	}

	public function list(): array {
		return $this->db->pdo()
			->query('SELECT id, default_branch, created_at, updated_at FROM repositories ORDER BY id')
			->fetchAll();
	}

	public function remoteFor(string $repo, array $scopes = ['git:read', 'git:write'], int $ttlSeconds = 3600, array $options = [], ?string $baseUrl = null): array {
		RepoPattern::assertRepoId($repo);
		$token = $this->jwt->repoToken($repo, $scopes, $ttlSeconds, $options);
		$parts = parse_url(rtrim($baseUrl ?? $this->config->publicBaseUrl, '/'));
		$scheme = $parts['scheme'] ?? 'http';
		$host = $parts['host'] ?? 'localhost';
		$port = isset($parts['port']) ? ':' . $parts['port'] : '';
		$basePath = rtrim((string) ($parts['path'] ?? ''), '/');
		$repoPath = $basePath . '/' . str_replace('%2F', '/', rawurlencode($repo));
		$ephemeralRepoPath = $repoPath . '+ephemeral';
		$importRepoPath = $repoPath . '+import';

		return [
			'token' => $token,
			'remote_url' => $scheme . '://' . $host . $port . $repoPath,
			'authenticated_remote_url' => $scheme . '://t:' . rawurlencode($token) . '@' . $host . $port . $repoPath,
			'jwt_remote_url' => $scheme . '://t:' . rawurlencode($token) . '@' . $host . $port . $repoPath,
			'key_remote_url' => $scheme . '://auth@' . $host . $port . $repoPath,
			'ephemeral_remote_url' => $scheme . '://t:' . rawurlencode($token) . '@' . $host . $port . $ephemeralRepoPath . '.git',
			'import_remote_url' => $scheme . '://t:' . rawurlencode($token) . '@' . $host . $port . $importRepoPath . '.git',
		];
	}

	private function withRemote(array $record): array {
		return $record + $this->remoteFor((string) ($record['id'] ?? $record['repo_id']));
	}

	private function remember(string $id, string $defaultBranch): void {
		$this->db->pdo()->prepare(
			'INSERT INTO repositories (id, default_branch, created_at, updated_at)
			 VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
			 ON DUPLICATE KEY UPDATE default_branch = VALUES(default_branch), updated_at = UTC_TIMESTAMP()'
		)->execute([$id, $defaultBranch]);
	}
}
