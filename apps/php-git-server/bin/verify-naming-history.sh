#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/../../.."

base_ref="${PHP_GIT_SERVER_HISTORY_BASE:-origin/trunk}"
pattern='code[ ._-]?storage|code''storage'

if ! git rev-parse --verify --quiet "$base_ref" >/dev/null; then
	echo "Base ref not found: $base_ref" >&2
	exit 2
fi

if rg -n -i "$pattern" .; then
	echo "Forbidden product name found in the current tree." >&2
	exit 1
fi

if git ls-files | rg -n -i "$pattern"; then
	echo "Forbidden product name found in tracked file paths." >&2
	exit 1
fi

if git log --regexp-ignore-case --grep="$pattern" --extended-regexp --format='%h %s' "$base_ref..HEAD" | grep -q .; then
	echo "Forbidden product name found in branch-only commit messages." >&2
	git log --regexp-ignore-case --grep="$pattern" --extended-regexp --format='%h %s' "$base_ref..HEAD" >&2
	exit 1
fi

while IFS= read -r commit; do
	if git diff-tree --no-commit-id --name-only -r "$commit" | rg -n -i "$pattern"; then
		echo "Forbidden product name found in paths changed by commit $commit." >&2
		exit 1
	fi

	patch_matches="$(git show --format= -G"$pattern" "$commit" -- .)"
	if [[ -n "$patch_matches" ]]; then
		echo "Forbidden product name found in patch for commit $commit." >&2
		printf '%s\n' "$patch_matches" >&2
		exit 1
	fi
done < <(git rev-list "$base_ref..HEAD")

echo "PHP Git Server naming and branch history verified against $base_ref."
