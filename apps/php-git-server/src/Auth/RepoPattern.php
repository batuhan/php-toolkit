<?php

declare(strict_types=1);

namespace PhpGitServer\Auth;

use InvalidArgumentException;

final class RepoPattern {
	public static function assertValid(string $pattern): void {
		if ($pattern === '' || strlen($pattern) > 255) {
			throw new InvalidArgumentException('repo_pattern_invalid');
		}
		if (!str_ends_with($pattern, '*')) {
			throw new InvalidArgumentException('repo_pattern_must_end_with_star');
		}
		$prefix = substr($pattern, 0, -1);
		if ($prefix === '' || preg_match('#^[A-Za-z0-9._/-]+$#', $prefix) !== 1) {
			throw new InvalidArgumentException('repo_pattern_prefix_invalid');
		}
	}

	public static function assertRepoId(string $repo): void {
		if ($repo === '' || strlen($repo) > 255 || str_contains($repo, '..') || str_starts_with($repo, '/') || str_ends_with($repo, '/')) {
			throw new InvalidArgumentException('repo_id_invalid');
		}
		if (preg_match('#^[A-Za-z0-9._/-]+$#', $repo) !== 1) {
			throw new InvalidArgumentException('repo_id_invalid');
		}
	}

	public static function matches(string $pattern, string $repo): bool {
		self::assertValid($pattern);
		self::assertRepoId($repo);

		return str_starts_with($repo, substr($pattern, 0, -1));
	}
}
