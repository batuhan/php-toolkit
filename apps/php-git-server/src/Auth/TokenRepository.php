<?php

declare(strict_types=1);

namespace PhpGitServer\Auth;

use PhpGitServer\Db\Database;
use DateInterval;
use DateTimeImmutable;

final class TokenRepository {
	public const TOKEN_PREFIX = 'pgs_';

	public function __construct(private readonly Database $db) {}

	public function create(string $label, string $repoPattern, array $scopes, ?int $ttlSeconds): array {
		RepoPattern::assertValid($repoPattern);
		$token = self::TOKEN_PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
		$hash = hash('sha256', $token);
		$now = new DateTimeImmutable();
		$expires = $ttlSeconds === null ? null : $now->add(new DateInterval('PT' . $ttlSeconds . 'S'));

		$stmt = $this->db->pdo()->prepare(
			'INSERT INTO provisioning_tokens (label, token_hash, repo_pattern, scopes_json, expires_at, created_at)
			 VALUES (:label, :token_hash, :repo_pattern, :scopes_json, :expires_at, :created_at)'
		);
		$stmt->execute([
			'label' => $label,
			'token_hash' => $hash,
			'repo_pattern' => $repoPattern,
			'scopes_json' => json_encode(array_values($scopes), JSON_THROW_ON_ERROR),
			'expires_at' => $expires?->format('Y-m-d H:i:s'),
			'created_at' => $now->format('Y-m-d H:i:s'),
		]);

		return ['token' => $token, 'record' => $this->findByHash($hash)];
	}

	public function authenticate(string $token): ?array {
		$record = $this->findByHash(hash('sha256', $token));
		if ($record === null || $record['revoked_at'] !== null) {
			return null;
		}
		if ($record['expires_at'] !== null && strtotime($record['expires_at']) < time()) {
			return null;
		}
		$this->db->pdo()
			->prepare('UPDATE provisioning_tokens SET last_used_at = UTC_TIMESTAMP() WHERE id = ?')
			->execute([$record['id']]);

		$record['scopes'] = json_decode($record['scopes_json'], true, flags: JSON_THROW_ON_ERROR);

		return $record;
	}

	public function list(): array {
		return $this->db->pdo()
			->query('SELECT id, label, repo_pattern, scopes_json, expires_at, created_at, last_used_at, revoked_at FROM provisioning_tokens ORDER BY id DESC')
			->fetchAll();
	}

	public function revoke(int $id): void {
		$this->db->pdo()
			->prepare('UPDATE provisioning_tokens SET revoked_at = UTC_TIMESTAMP() WHERE id = ?')
			->execute([$id]);
	}

	private function findByHash(string $hash): ?array {
		$stmt = $this->db->pdo()->prepare('SELECT * FROM provisioning_tokens WHERE token_hash = ?');
		$stmt->execute([$hash]);
		$row = $stmt->fetch();

		return is_array($row) ? $row : null;
	}
}
