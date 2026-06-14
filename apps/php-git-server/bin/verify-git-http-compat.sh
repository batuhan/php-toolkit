#!/usr/bin/env bash
set -euo pipefail
trap 'echo "verify-git-http-compat failed at line $LINENO" >&2' ERR

cd "$(dirname "$0")/.."

app_dir="$(pwd)"
base_url="${PHP_GIT_SERVER_BASE_URL:-http://127.0.0.1:8080}"
repo_id="git-http/compat-$(date +%s)-$$"
tmp_root="$(mktemp -d /tmp/php-git-server-git-http.XXXXXX)"

cleanup() {
	rm -rf "$tmp_root"
}
trap cleanup EXIT

dc() {
	(cd "$app_dir" && docker compose "$@")
}

health_code() {
	curl -s -o "$tmp_root/health.txt" -w '%{http_code}' "$base_url/health" || true
}

status_code() {
	local url="$1"
	shift
	: > "$tmp_root/response.txt"
	: > "$tmp_root/headers.txt"
	curl -sS -D "$tmp_root/headers.txt" -o "$tmp_root/response.txt" -w '%{http_code}' "$@" "$url"
}

authenticated_url() {
	local url="$1"
	case "$url" in
		http://*)
			printf 'http://auth:%s@%s' "$key" "${url#http://}"
			;;
		https://*)
			printf 'https://auth:%s@%s' "$key" "${url#https://}"
			;;
		*)
			echo "unsupported base URL for Basic auth: $url" >&2
			exit 2
			;;
	esac
}

assert_trace_has() {
	local pattern="$1"
	local file="$2"
	local message="$3"
	if ! grep -Eiq "$pattern" "$file"; then
		echo "$message" >&2
		echo "Trace file: $file" >&2
		exit 1
	fi
}

if ! command -v git >/dev/null 2>&1; then
	echo "git is required for PHP Git Server HTTP compatibility verification" >&2
	exit 2
fi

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
		$created = $tokens->create("git http compat verifier", "git-http/*", ["repo:write", "git:read", "git:write"], 3600);
		echo $created["token"], PHP_EOL;
	'
)"

[[ "$(status_code "$base_url/$repo_id/info/refs?service=git-upload-pack")" == "401" ]]
grep -qi '^WWW-Authenticate: Basic realm="PHP Git Server"' "$tmp_root/headers.txt"
grep -q 'missing_auth' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/$repo_id/info/refs?service=git-not-real" -u "auth:$key")" == "403" ]]
grep -q 'forbidden service' "$tmp_root/response.txt"

: > "$tmp_root/headers.txt"
[[ "$(status_code "$base_url/$repo_id/info/refs?service=git-upload-pack" -u "auth:$key")" == "200" ]]
grep -qi '^Content-Type: application/x-git-upload-pack-advertisement' "$tmp_root/headers.txt"
grep -qi '^Cache-Control: no-cache' "$tmp_root/headers.txt"
grep -qi '^Git-Protocol: version=2' "$tmp_root/headers.txt"
grep -aq '^001e# service=git-upload-pack' "$tmp_root/response.txt"
grep -aq '000eversion 2' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/$repo_id/info/refs?service=git-receive-pack" -u "auth:$key")" == "200" ]]
grep -qi '^Content-Type: application/x-git-receive-pack-advertisement' "$tmp_root/headers.txt"
grep -qi '^Cache-Control: no-cache' "$tmp_root/headers.txt"
grep -qi '^Git-Protocol: version=2' "$tmp_root/headers.txt"
grep -aq '^001f# service=git-receive-pack' "$tmp_root/response.txt"

source_repo="$tmp_root/source"
clone_repo="$tmp_root/clone"
dot_git_clone_repo="$tmp_root/dot-git-clone"
mkdir "$source_repo"
cd "$source_repo"
git init -b main >/dev/null
git config user.email codex@example.test
git config user.name Codex
printf 'smart http initial\n' > README.md
git add README.md
git commit -m 'smart http initial' >/dev/null
git remote add origin "$(authenticated_url "$base_url/$repo_id")"

GIT_TERMINAL_PROMPT=0 GIT_TRACE_CURL=true git -c protocol.version=2 push -u origin main >/dev/null 2>"$tmp_root/push.trace"
assert_trace_has '=> Send header: GET .*/info/refs\?service=git-receive-pack HTTP/' "$tmp_root/push.trace" "git push did not advertise git-receive-pack over smart HTTP"
assert_trace_has '<= Recv header: git-protocol: version=2' "$tmp_root/push.trace" "git push did not receive the protocol v2 advertisement header"
assert_trace_has '=> Send header: Content-Type: application/x-git-receive-pack-request' "$tmp_root/push.trace" "git push did not send a receive-pack request body"
assert_trace_has '<= Recv header: content-type: application/x-git-receive-pack-result' "$tmp_root/push.trace" "git push did not receive a receive-pack result"

cd "$tmp_root"
GIT_TERMINAL_PROMPT=0 GIT_TRACE_CURL=true git -c protocol.version=2 clone "$(authenticated_url "$base_url/$repo_id")" "$clone_repo" >/dev/null 2>"$tmp_root/clone.trace"
grep -q 'smart http initial' "$clone_repo/README.md"
assert_trace_has '=> Send header: GET .*/info/refs\?service=git-upload-pack HTTP/' "$tmp_root/clone.trace" "git clone did not advertise git-upload-pack over smart HTTP"
assert_trace_has '=> Send header: Git-Protocol: version=2' "$tmp_root/clone.trace" "git clone did not request protocol v2"
assert_trace_has '=> Send header: Content-Type: application/x-git-upload-pack-request' "$tmp_root/clone.trace" "git clone did not send an upload-pack request body"
assert_trace_has '<= Recv header: content-type: application/x-git-upload-pack-result' "$tmp_root/clone.trace" "git clone did not receive an upload-pack result"

cd "$source_repo"
printf 'smart http update\n' > UPDATE.md
git add UPDATE.md
git commit -m 'smart http update' >/dev/null
GIT_TERMINAL_PROMPT=0 git push origin main >/dev/null

cd "$clone_repo"
GIT_TERMINAL_PROMPT=0 GIT_TRACE_CURL=true git -c protocol.version=2 pull --ff-only origin main >/dev/null 2>"$tmp_root/pull.trace"
grep -q 'smart http update' UPDATE.md
assert_trace_has '=> Send header: GET .*/info/refs\?service=git-upload-pack HTTP/' "$tmp_root/pull.trace" "git pull did not use smart HTTP upload-pack advertisement"
assert_trace_has '<= Recv header: content-type: application/x-git-upload-pack-result' "$tmp_root/pull.trace" "git pull did not receive an upload-pack result"

cd "$tmp_root"
GIT_TERMINAL_PROMPT=0 GIT_TRACE_CURL=true git -c protocol.version=2 clone "$(authenticated_url "$base_url/$repo_id.git")" "$dot_git_clone_repo" >/dev/null 2>"$tmp_root/dot-git-clone.trace"
grep -q 'smart http update' "$dot_git_clone_repo/UPDATE.md"
assert_trace_has '=> Send header: GET .*/info/refs\?service=git-upload-pack HTTP/' "$tmp_root/dot-git-clone.trace" ".git clone did not use smart HTTP upload-pack advertisement"

if GIT_TERMINAL_PROMPT=0 GIT_TRACE_CURL=true git -c protocol.version=2 ls-remote "$base_url/$repo_id" >"$tmp_root/no-auth.out" 2>"$tmp_root/no-auth.trace"; then
	echo "unauthenticated git ls-remote unexpectedly succeeded" >&2
	exit 1
fi
assert_trace_has '<= Recv header: www-authenticate: Basic realm="PHP Git Server"' "$tmp_root/no-auth.trace" "unauthenticated Git request did not receive a Basic auth challenge"

printf 'PHP Git Server Git HTTP compatibility verified for %s\n' "$repo_id"
