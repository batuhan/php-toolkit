#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."

app_dir="$(pwd)"
base_url="${PHP_GIT_SERVER_BASE_URL:-http://127.0.0.1:8080}"
repo_id="e2e/git-cli-$(date +%s)-$$"
api_repo_id="e2e/api-$(date +%s)-$$"
tmp_root="$(mktemp -d /tmp/php-git-server-happy-paths.XXXXXX)"
cleanup() {
	rm -rf "$tmp_root"
}
trap cleanup EXIT

status_code() {
	local url="$1"
	shift
	curl -sS -o "$tmp_root/response.txt" -w '%{http_code}' "$@" "$url"
}

health_code() {
	curl -s -o "$tmp_root/response.txt" -w '%{http_code}' "$base_url/health" || true
}

dc() {
	(cd "$app_dir" && docker compose "$@")
}

json_value() {
	local field="$1"
	dc exec -T -e JSON_FIELD="$field" app php -r '
		$value = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
		foreach (explode(".", getenv("JSON_FIELD")) as $part) {
			if ($part === "") {
				continue;
			}
			$key = ctype_digit($part) ? (int) $part : $part;
			$value = $value[$key];
		}
		if (is_bool($value)) {
			echo $value ? "true" : "false";
		} elseif (is_array($value)) {
			echo json_encode($value, JSON_UNESCAPED_SLASHES);
		} else {
			echo $value;
		}
	'
}

dc up -d --build >/dev/null

for _ in $(seq 1 30); do
	if [[ "$(health_code)" == "200" ]]; then
		break
	fi
	sleep 1
done
[[ "$(health_code)" == "200" ]]

key="$(
	dc exec -T app php -r '
		require "vendor/autoload.php";
		$config = PhpGitServer\Config::fromEnvironment();
		$db = new PhpGitServer\Db\Database($config);
		$db->migrate();
		$tokens = new PhpGitServer\Auth\TokenRepository($db);
		$created = $tokens->create("happy path verifier", "e2e/*", ["repo:write", "org:read", "git:read", "git:write"], 3600);
		echo $created["token"], PHP_EOL;
	'
)"

[[ "$(status_code "$base_url/$repo_id/info/refs?service=git-upload-pack")" == "401" ]]
grep -q 'missing_auth' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/not-allowed/repo/info/refs?service=git-upload-pack" -u "auth:$key")" == "403" ]]
grep -q 'repo_not_allowed_by_key_pattern' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/$repo_id/info/refs?service=git-receive-pack" -u "auth:$key")" == "200" ]]
grep -q 'service=git-receive-pack' "$tmp_root/response.txt"

push_repo="$tmp_root/source"
clone_repo="$tmp_root/clone"
mkdir "$push_repo"
cd "$push_repo"
git init -b main >/dev/null
git config user.email codex@example.test
git config user.name Codex
printf 'hello php git server\n' > README.md
git add README.md
git commit -m 'initial commit' >/dev/null
git remote add origin "$base_url/$repo_id"
[[ "$(git remote get-url origin)" == "$base_url/$repo_id" ]]
git remote set-url origin "${base_url/http:\/\//http:\/\/auth:$key@}/$repo_id"
GIT_TERMINAL_PROMPT=0 git push -u origin main >/dev/null

cd "$tmp_root"
GIT_TERMINAL_PROMPT=0 git clone "${base_url/http:\/\//http:\/\/auth:$key@}/$repo_id" "$clone_repo" >/dev/null
grep -q 'hello php git server' "$clone_repo/README.md"

[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$repo_id\",\"scopes\":[\"git:read\",\"git:write\"],\"ttl\":3600,\"refPolicies\":[{\"pattern\":\"main\",\"ops\":[\"no-push\"]}]}")" == "200" ]]
protected_jwt="$(json_value token < "$tmp_root/response.txt")"
cd "$push_repo"
printf 'blocked by policy\n' >> README.md
git add README.md
git commit -m 'blocked policy commit' >/dev/null
git remote add protected "${base_url/http:\/\//http:\/\/t:$protected_jwt@}/$repo_id"
if GIT_TERMINAL_PROMPT=0 git push protected main >"$tmp_root/protected-push.log" 2>&1; then
	echo "protected push unexpectedly succeeded" >&2
	exit 1
fi
grep -q 'ref policy rejected push' "$tmp_root/protected-push.log"

cd "$tmp_root"

[[ "$(status_code "$base_url/api/repos/$api_repo_id")" == "401" ]]
grep -q 'missing token' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"id\":\"$api_repo_id\",\"defaultBranch\":\"main\"}")" == "201" ]]
grep -q "\"id\": \"$api_repo_id\"" "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$api_repo_id\",\"scopes\":[\"repo:write\",\"org:read\",\"git:read\",\"git:write\"],\"ttl\":3600}")" == "200" ]]
jwt="$(json_value token < "$tmp_root/response.txt")"

auth_header="Authorization: Bearer $jwt"
[[ "$(status_code "$base_url/api/repos?q=$api_repo_id" -H "$auth_header")" == "200" ]]
[[ "$(json_value repos.0.id < "$tmp_root/response.txt")" == "$api_repo_id" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id" -H "$auth_header")" == "200" ]]
[[ "$(json_value id < "$tmp_root/response.txt")" == "$api_repo_id" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"commitMessage":"api commit","files":[{"path":"docs/hello.txt","content":"hello api"}],"author":{"name":"Codex","email":"codex@example.test"}}')" == "201" ]]
commit_sha="$(json_value commitSha < "$tmp_root/response.txt")"
[[ "$commit_sha" =~ ^[0-9a-f]{40}$ ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" -H "$auth_header")" == "200" ]]
grep -q "$commit_sha" "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/files?path=docs/hello.txt" -H "$auth_header")" == "200" ]]
grep -q 'hello api' "$tmp_root/response.txt"

curl -sS -H "$auth_header" "$base_url/api/repos/$api_repo_id/file?path=docs/hello.txt" -o "$tmp_root/file-stream.txt"
grep -q 'hello api' "$tmp_root/file-stream.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/file?path=docs/hello.txt" -I -H "$auth_header")" == "200" ]]
grep -qi 'etag:' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/file?path=docs/hello.txt" -H "$auth_header" -H 'Range: bytes=0-4')" == "206" ]]
[[ "$(cat "$tmp_root/response.txt")" == "hello" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/files" -H "$auth_header")" == "200" ]]
grep -q 'docs' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/grep" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"query":"hello"}')" == "200" ]]
grep -q 'hello api' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches/create" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"targetBranch":"feature","baseRef":"main"}')" == "201" ]]
grep -q '"name":"feature"' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches" -H "$auth_header")" == "200" ]]
grep -q 'feature' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commit?ref=$commit_sha" -H "$auth_header")" == "200" ]]
grep -q "$commit_sha" "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/diff?head=$commit_sha" -H "$auth_header")" == "200" ]]
grep -q "$commit_sha" "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches/diff?head=main&base=feature" -H "$auth_header")" == "200" ]]
grep -q '"files"' "$tmp_root/response.txt"

blob_data="$(printf 'packed api' | base64 | tr -d '\n')"
pack_body="$(printf '%s\n%s\n' \
	'{"metadata":{"target_branch":"main","commit_message":"pack commit","author":{"name":"Codex","email":"codex@example.test"},"files":[{"path":"docs/packed.txt","operation":"upsert","content_id":"blob-1"}]}}' \
	"{\"blob_chunk\":{\"content_id\":\"blob-1\",\"data\":\"$blob_data\",\"eof\":true}}")"
[[ "$(status_code "$base_url/api/repos/$api_repo_id/commit-pack" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/x-ndjson' \
	--data-binary "$pack_body")" == "201" ]]
pack_commit_sha="$(json_value commitSha < "$tmp_root/response.txt")"
[[ "$pack_commit_sha" =~ ^[0-9a-f]{40}$ ]]
curl -sS -H "$auth_header" "$base_url/api/repos/$api_repo_id/file?path=docs/packed.txt" -o "$tmp_root/packed.txt"
grep -q 'packed api' "$tmp_root/packed.txt"

diff_payload='diff --git a/docs/diffed.txt b/docs/diffed.txt
new file mode 100644
--- /dev/null
+++ b/docs/diffed.txt
@@ -0,0 +1 @@
+hello diff
'
diff_data="$(printf '%s' "$diff_payload" | base64 | tr -d '\n')"
diff_body="$(printf '%s\n%s\n' \
	'{"metadata":{"target_branch":"main","commit_message":"diff commit","author":{"name":"Codex","email":"codex@example.test"}}}' \
	"{\"diff_chunk\":{\"data\":\"$diff_data\",\"eof\":true}}")"
[[ "$(status_code "$base_url/api/repos/$api_repo_id/diff-commit" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/x-ndjson' \
	--data-binary "$diff_body")" == "201" ]]
diff_commit_sha="$(json_value commitSha < "$tmp_root/response.txt")"
[[ "$diff_commit_sha" =~ ^[0-9a-f]{40}$ ]]
curl -sS -H "$auth_header" "$base_url/api/repos/$api_repo_id/file?path=docs/diffed.txt" -o "$tmp_root/diffed.txt"
grep -q 'hello diff' "$tmp_root/diffed.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/blame?path=docs/diffed.txt" -H "$auth_header")" == "200" ]]
grep -q 'hello diff' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/archive" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"include_globs":["docs/**"],"archive":{"prefix":"snapshot/"}}')" == "200" ]]
tar -tzf "$tmp_root/response.txt" | grep -q 'snapshot/docs/diffed.txt'

[[ "$(status_code "$base_url/api/repos/$api_repo_id/tags" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"name\":\"v1\",\"sha\":\"$commit_sha\"}")" == "201" ]]
grep -q '"name":"v1"' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/tags" -H "$auth_header")" == "200" ]]
grep -q 'v1' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/notes/$commit_sha" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"content":"reviewed","append":false}')" == "200" ]]
grep -q 'reviewed' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/notes/$commit_sha" -H "$auth_header")" == "200" ]]
grep -q 'reviewed' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/notes?sha=$commit_sha" -H "$auth_header")" == "200" ]]
grep -q 'reviewed' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/git-credentials/test" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"type":"token","token":"secret"}')" == "200" ]]
grep -q '"name":"test"' "$tmp_root/response.txt"

lfs_body='hello lfs object'
lfs_oid="$(printf '%s' "$lfs_body" | sha256sum | awk '{print $1}')"
[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/batch" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d "{\"operation\":\"upload\",\"objects\":[{\"oid\":\"$lfs_oid\",\"size\":${#lfs_body}}]}")" == "200" ]]
grep -q "\"oid\":\"$lfs_oid\"" "$tmp_root/response.txt"

printf '%s' "$lfs_body" > "$tmp_root/lfs-object.txt"
[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/$lfs_oid" \
	-u "auth:$key" \
	-X PUT \
	-H 'Content-Type: application/octet-stream' \
	--data-binary "@$tmp_root/lfs-object.txt")" == "200" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/batch" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d "{\"operation\":\"download\",\"objects\":[{\"oid\":\"$lfs_oid\",\"size\":${#lfs_body}}]}")" == "200" ]]
grep -q 'download' "$tmp_root/response.txt"

curl -sS -u "auth:$key" "$base_url/$api_repo_id/info/lfs/objects/$lfs_oid" -o "$tmp_root/lfs-downloaded.txt"
cmp "$tmp_root/lfs-object.txt" "$tmp_root/lfs-downloaded.txt"

printf 'PHP Git Server happy paths verified for Git repo %s and API repo %s\n' "$repo_id" "$api_repo_id"
