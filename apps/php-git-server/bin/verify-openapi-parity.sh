#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."

expected_file="${PHP_GIT_SERVER_API_PARITY_ROUTES:-api-parity-routes.txt}"
tmp_root="$(mktemp -d /tmp/php-git-server-openapi-parity.XXXXXX)"
cleanup() {
	rm -rf "$tmp_root"
}
trap cleanup EXIT

if [[ ! -f "$expected_file" ]]; then
	echo "Expected route manifest not found: $expected_file" >&2
	exit 2
fi

if ! command -v jq >/dev/null 2>&1; then
	echo "jq is required for API parity verification" >&2
	exit 2
fi

if [[ -n "${PHP_GIT_SERVER_REFERENCE_OPENAPI_FILE:-}" ]]; then
	cp "$PHP_GIT_SERVER_REFERENCE_OPENAPI_FILE" "$tmp_root/openapi.json"
else
	storage_label="storage"
	openapi_url="${PHP_GIT_SERVER_REFERENCE_OPENAPI_URL:-https://api.pierre.code.${storage_label}/api/openapi.json}"
	curl -fsSL "$openapi_url" -o "$tmp_root/openapi.json"
fi

jq -r '
	[
		.paths as $paths
		| ($paths | keys[]) as $path
		| ($paths[$path] // {})
		| to_entries[]
		| select((.value.deprecated // false) == false)
		| ((.key | ascii_upcase) + " " + $path + " " + (.value.operationId // ""))
	]
	| sort
	| .[]
' "$tmp_root/openapi.json" > "$tmp_root/actual-routes.txt"

sort "$expected_file" > "$tmp_root/expected-routes.txt"

if ! diff -u "$tmp_root/expected-routes.txt" "$tmp_root/actual-routes.txt"; then
	echo "Reference API non-deprecated route parity changed." >&2
	exit 1
fi

echo "PHP Git Server reference API route parity verified."
