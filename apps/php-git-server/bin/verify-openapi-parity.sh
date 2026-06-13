#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."

expected_file="${PHP_GIT_SERVER_API_PARITY_ROUTES:-api-parity-routes.txt}"
contract_file="${PHP_GIT_SERVER_API_PARITY_CONTRACTS:-api-parity-contracts.json}"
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

jq -S '
	def scrub:
		if type == "object" then
			with_entries(
				select(
					.key as $key
					| [ "description", "example", "examples", "externalDocs", "summary", "tags" ]
					| index($key)
					| not
				)
				| .value |= scrub
			)
		elif type == "array" then
			map(scrub)
		elif type == "string" then
			if test("code[._ -]?storage"; "i") then
				"__legacy_name_redacted__"
			else
				.
			end
		else
			.
		end;

	[
		.paths as $paths
		| ($paths | keys[]) as $path
		| ($paths[$path] // {})
		| to_entries[]
		| select((.value.deprecated // false) == false)
		| {
			method: (.key | ascii_upcase),
			path: $path,
			operationId: (.value.operationId // ""),
			parameters: ([
				((.value.parameters // [])[])
				| {
					in: .in,
					name: .name,
					required: (.required // false),
					schema: ((.schema // {}) | scrub),
					contentTypes: ((.content // {}) | keys | sort)
				}
			] | sort_by(.in, .name)),
			requestBody: (
				if .value.requestBody then
					{
						required: (.value.requestBody.required // false),
						contentTypes: ((.value.requestBody.content // {}) | keys | sort),
						schemaByContentType: (
							(.value.requestBody.content // {})
							| with_entries(.value = ((.value.schema // {}) | scrub))
						)
					}
				else
					null
				end
			),
			responses: (
				(.value.responses // {})
				| to_entries
				| sort_by(.key)
				| map({
					status: .key,
					contentTypes: ((.value.content // {}) | keys | sort),
					headers: ((.value.headers // {}) | keys | sort),
					schemaByContentType: (
						(.value.content // {})
						| with_entries(.value = ((.value.schema // {}) | scrub))
					)
				})
			)
		}
	]
	| sort_by(.method, .path, .operationId)
' "$tmp_root/openapi.json" > "$tmp_root/actual-contracts.json"

if [[ "${PHP_GIT_SERVER_UPDATE_API_PARITY:-0}" == "1" ]]; then
	cp "$tmp_root/actual-contracts.json" "$contract_file"
	echo "Updated PHP Git Server reference API contract manifest: $contract_file"
elif [[ ! -f "$contract_file" ]]; then
	echo "Expected contract manifest not found: $contract_file" >&2
	echo "Run with PHP_GIT_SERVER_UPDATE_API_PARITY=1 to create it." >&2
	exit 2
elif ! diff -u "$contract_file" "$tmp_root/actual-contracts.json"; then
	echo "Reference API non-deprecated contract parity changed." >&2
	exit 1
fi

echo "PHP Git Server reference API route and contract parity verified."
