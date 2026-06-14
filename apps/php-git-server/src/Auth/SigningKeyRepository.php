<?php

declare(strict_types=1);

namespace PhpGitServer\Auth;

use InvalidArgumentException;
use PDO;
use PhpGitServer\Db\Database;

final class SigningKeyRepository {
	public function __construct(private readonly Database $db) {}

	public function create(string $label, string $publicKey): array {
		$label = trim($label);
		$publicKey = trim($publicKey);
		if ($label === '') {
			throw new InvalidArgumentException('signing_key_label_required');
		}
		if ($publicKey === '') {
			throw new InvalidArgumentException('signing_key_required');
		}
		$type = $this->detectType($publicKey);
		$now = gmdate('Y-m-d H:i:s');
		$statement = $this->db->pdo()->prepare(
			'INSERT INTO signing_keys (label, key_type, public_key, fingerprint, created_at)
			 VALUES (:label, :key_type, :public_key, :fingerprint, :created_at)'
		);
		$statement->execute([
			':label' => $label,
			':key_type' => $type,
			':public_key' => $publicKey,
			':fingerprint' => hash('sha256', $publicKey),
			':created_at' => $now,
		]);

		return [
			'id' => (int) $this->db->pdo()->lastInsertId(),
			'label' => $label,
			'key_type' => $type,
			'public_key' => $publicKey,
			'created_at' => $now,
		];
	}

	public function revoke(int $id): void {
		$statement = $this->db->pdo()->prepare('UPDATE signing_keys SET revoked_at = :revoked_at WHERE id = :id');
		$statement->execute([
			':id' => $id,
			':revoked_at' => gmdate('Y-m-d H:i:s'),
		]);
	}

	public function list(): array {
		return $this->db->pdo()
			->query('SELECT id, label, key_type, fingerprint, created_at, revoked_at FROM signing_keys ORDER BY id DESC')
			->fetchAll(PDO::FETCH_ASSOC);
	}

	public function activePublicKeys(): array {
		$statement = $this->db->pdo()->query('SELECT key_type, public_key FROM signing_keys WHERE revoked_at IS NULL ORDER BY id ASC');
		$keys = [];
		foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$keys[] = [
				'type' => (string) $row['key_type'],
				'public_key' => (string) $row['public_key'],
			];
		}

		return $keys;
	}

	private function detectType(string $publicKey): string {
		if (preg_match('/^(ssh-ed25519|ssh-rsa|ecdsa-sha2-|sk-ssh-|sk-ecdsa-)/', $publicKey)) {
			return 'ssh';
		}
		if (str_contains($publicKey, '-----BEGIN PGP PUBLIC KEY BLOCK-----')) {
			return 'openpgp';
		}

		throw new InvalidArgumentException('signing_key_type_unsupported');
	}
}
