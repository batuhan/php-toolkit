#!/usr/bin/env bash
set -euo pipefail
trap 'echo "verify-happy-paths failed at line $LINENO" >&2' ERR

cd "$(dirname "$0")/.."

app_dir="$(pwd)"
base_url="${PHP_GIT_SERVER_BASE_URL:-http://127.0.0.1:8080}"
sdk_base_url="${PHP_GIT_SERVER_SDK_BASE_URL:-http://127.0.0.1/api}"
repo_id="e2e/git-cli-$(date +%s)-$$"
api_repo_id="e2e/api-$(date +%s)-$$"
fork_repo_id="e2e/fork-$(date +%s)-$$"
inherit_repo_id="e2e/inherit-source-$(date +%s)-$$"
inherit_fork_repo_id="e2e/inherit-fork-$(date +%s)-$$"
tag_fork_repo_id="e2e/tag-fork-$(date +%s)-$$"
http_fork_repo_id="e2e/http-fork-$(date +%s)-$$"
retry_repo_id="e2e/retry-$(date +%s)-$$"
upstream_repo_id="e2e/upstream-$(date +%s)-$$"
mirror_repo_id="e2e/mirror-$(date +%s)-$$"
encoded_repo_id="e2e/files/$(date +%s)-$$"
sdk_create_repo_id="e2e/sdk-create-$(date +%s)-$$"
sdk_fork_repo_id="e2e/sdk-fork-$(date +%s)-$$"
jwt_create_repo_id="e2e/jwt-create-$(date +%s)-$$"
forwarded_repo_id="e2e/forwarded-$(date +%s)-$$"
rfc_forwarded_repo_id="e2e/rfc-forwarded-$(date +%s)-$$"
tmp_root="$(mktemp -d /tmp/php-git-server-happy-paths.XXXXXX)"
api_coverage_file="$tmp_root/api-coverage.txt"
api_response_file="$tmp_root/api-responses.txt"
api_response_body_file="$tmp_root/api-response-bodies.ndjson"
api_response_header_file="$tmp_root/api-response-headers.txt"
cleanup() {
	rm -rf "$tmp_root"
}
trap cleanup EXIT

status_code() {
	local url="$1"
	shift
	local args=("$@")
	local method
	method="$(curl_method "${args[@]}")"
	record_api_route "$method" "$url"
	: > "$tmp_root/response.txt"
	local header_file
	header_file="$(curl_header_file "${args[@]}")"
	if [[ -z "$header_file" || "$header_file" == "-" ]]; then
		header_file="$tmp_root/status-headers.txt"
		args=(-D "$header_file" "${args[@]}")
	fi
	: > "$header_file"
	local code
	code="$(curl -sS -o "$tmp_root/response.txt" -w '%{http_code}' "${args[@]}" "$url")"
	record_api_response "$method" "$url" "$code" "$header_file"
	printf '%s' "$code"
}

assert_no_admin_cookie_header() {
	local file="$1"
	local message="$2"
	if grep -qi '^Set-Cookie: PHPGITADMINSESSID=' "$file"; then
		echo "$message" >&2
		exit 1
	fi
}

curl_method() {
	local method="GET"
	local index
	for (( index = 1; index <= $#; index++ )); do
		case "${!index}" in
			-X|--request)
				local next=$((index + 1))
				method="${!next:-$method}"
				;;
			-I|--head)
				method="HEAD"
				;;
		esac
	done
	printf '%s' "${method^^}"
}

curl_header_file() {
	local index
	for (( index = 1; index <= $#; index++ )); do
		case "${!index}" in
			-D|--dump-header)
				local next=$((index + 1))
				printf '%s' "${!next:-}"
				return
				;;
		esac
	done
}

api_route_for_url() {
	local url="$1"
	local path="${url#"$base_url"}"
	path="${path%%\?*}"
	if [[ "$path" != /api/repos && "$path" != /api/repos/* ]]; then
		return
	fi
	local route=""
	case "$path" in
		/api/repos)
			route="/api/repos"
			;;
		/api/repos/*/git-credentials/*)
			route="/api/repos/{repo_name}/git-credentials/{git_credential_id}"
			;;
		/api/repos/*/tags/*)
			route="/api/repos/{repo_name}/tags/{tag_name}"
			;;
		/api/repos/*/files/metadata)
			route="/api/repos/{repo_name}/files/metadata"
			;;
		/api/repos/*/branches/create)
			route="/api/repos/{repo_name}/branches/create"
			;;
		/api/repos/*/branches/diff)
			route="/api/repos/{repo_name}/branches/diff"
			;;
		/api/repos/*/base)
			route="/api/repos/{repo_name}/base"
			;;
		/api/repos/*/branches)
			route="/api/repos/{repo_name}/branches"
			;;
		/api/repos/*/commit-pack)
			route="/api/repos/{repo_name}/commit-pack"
			;;
		/api/repos/*/diff-commit)
			route="/api/repos/{repo_name}/diff-commit"
			;;
		/api/repos/*/pull-upstream)
			route="/api/repos/{repo_name}/pull-upstream"
			;;
		/api/repos/*/reset-commits)
			route="/api/repos/{repo_name}/reset-commits"
			;;
		/api/repos/*/restore-commit)
			route="/api/repos/{repo_name}/restore-commit"
			;;
		/api/repos/*/git-credentials)
			route="/api/repos/{repo_name}/git-credentials"
			;;
		/api/repos/*/archive)
			route="/api/repos/{repo_name}/archive"
			;;
		/api/repos/*/blame)
			route="/api/repos/{repo_name}/blame"
			;;
		/api/repos/*/commit)
			route="/api/repos/{repo_name}/commit"
			;;
		/api/repos/*/commits)
			route="/api/repos/{repo_name}/commits"
			;;
		/api/repos/*/diff)
			route="/api/repos/{repo_name}/diff"
			;;
		/api/repos/*/file)
			route="/api/repos/{repo_name}/file"
			;;
		/api/repos/*/files)
			route="/api/repos/{repo_name}/files"
			;;
		/api/repos/*/grep)
			route="/api/repos/{repo_name}/grep"
			;;
		/api/repos/*/merge)
			route="/api/repos/{repo_name}/merge"
			;;
		/api/repos/*/notes)
			route="/api/repos/{repo_name}/notes"
			;;
		/api/repos/*/tags)
			route="/api/repos/{repo_name}/tags"
			;;
		/api/repos/*)
			route="/api/repos/{repo_name}"
			;;
	esac
	printf '%s' "$route"
}

record_api_route() {
	local method="$1"
	local url="$2"
	local route
	route="$(api_route_for_url "$url")"
	if [[ -n "$route" ]]; then
		printf '%s %s\n' "$method" "$route" >> "$api_coverage_file"
	fi
}

record_api_response() {
	local method="$1"
	local url="$2"
	local status="$3"
	local header_file="$4"
	local route
	route="$(api_route_for_url "$url")"
	if [[ -z "$route" ]]; then
		return
	fi
	local content_type=""
	content_type="$(awk 'BEGIN{IGNORECASE=1} /^Content-Type:/ { sub(/\r$/, ""); sub(/^[^:]*:[[:space:]]*/, ""); sub(/;.*/, ""); print tolower($0); exit }' "$header_file")"
	printf '%s\t%s\t%s\t%s\n' "$method" "$route" "$status" "$content_type" >> "$api_response_file"
	awk -v method="$method" -v route="$route" -v status="$status" '
		/^[[:alnum:]-]+:/ {
			name = $0
			sub(/\r$/, "", name)
			sub(/:.*/, "", name)
			print method "\t" route "\t" status "\t" tolower(name)
		}
	' "$header_file" >> "$api_response_header_file"
	if [[ "$method" != "HEAD" && ( "$content_type" == "application/json" || "$content_type" == *+json ) && -n "$(tr -d '[:space:]' < "$tmp_root/response.txt")" ]]; then
		jq -cn \
			--arg method "$method" \
			--arg route "$route" \
			--arg status "$status" \
			--arg contentType "$content_type" \
			--rawfile body "$tmp_root/response.txt" \
			'{method:$method,route:$route,status:$status,contentType:$contentType,body:$body}' >> "$api_response_body_file"
	fi
}

verify_api_route_coverage() {
	local expected="$tmp_root/api-expected-routes.txt"
	local actual="$tmp_root/api-actual-routes.txt"
	local missing="$tmp_root/api-missing-routes.txt"
	awk '{ print $1 " " $2 }' "$app_dir/api-parity-routes.txt" | sort -u > "$expected"
	sort -u "$api_coverage_file" > "$actual"
	comm -23 "$expected" "$actual" > "$missing"
	if [[ -s "$missing" ]]; then
		echo "Happy-path verifier did not exercise every non-deprecated API route:" >&2
		cat "$missing" >&2
		exit 1
	fi

	verify_api_response_contracts
	verify_api_response_headers
	verify_api_response_body_contracts
}

verify_api_response_contracts() {
	local expected="$tmp_root/api-expected-responses.txt"
	local actual="$tmp_root/api-actual-responses.txt"
	local invalid="$tmp_root/api-invalid-responses.txt"
	jq -r '
		.[] as $operation
		| $operation.responses[]
		| .status as $status
		| if ((.contentTypes // []) | length) == 0 then
			[$operation.method, $operation.path, $status, ""]
		else
			(.contentTypes // [])[]
			| [$operation.method, $operation.path, $status, (split(";")[0] | ascii_downcase)]
		end
		| @tsv
	' "$app_dir/api-parity-contracts.json" | sort -u > "$expected"
	sort -u "$api_response_file" > "$actual"
	awk -F '\t' '
		NR == FNR {
			method_route = $1 FS $2
			status_key = method_route FS $3
			expected_method_route[method_route] = 1
			expected_response[status_key FS $4] = 1
			if ($4 == "") {
				wildcard_content_type[status_key] = 1
			}
			next
		}
		{
			method_route = $1 FS $2
			status_key = method_route FS $3
			if (!(method_route in expected_method_route)) {
				next
			}
			if ((status_key in wildcard_content_type) || (status_key FS $4 in expected_response)) {
				next
			}
			print
		}
	' "$expected" "$actual" > "$invalid"
	if [[ -s "$invalid" ]]; then
		echo "Happy-path verifier observed API responses outside the reference contract:" >&2
		cat "$invalid" >&2
		exit 1
	fi
}

verify_api_response_headers() {
	if [[ ! -s "$api_response_file" ]]; then
		return
	fi
	local expected="$tmp_root/api-expected-response-headers.txt"
	local observed="$tmp_root/api-observed-response-headers.txt"
	local missing="$tmp_root/api-missing-response-headers.txt"
	jq -r '
		.[] as $operation
		| $operation.responses[]
		| .status as $status
		| (.headers // [])[]
		| [$operation.method, $operation.path, $status, ascii_downcase]
		| @tsv
	' "$app_dir/api-parity-contracts.json" | sort -u > "$expected"
	sort -u "$api_response_header_file" > "$observed"
	awk -F '\t' '
		NR == FNR {
			observed[$1 FS $2 FS $3 FS $4] = 1
			observed_status[$1 FS $2 FS $3] = 1
			next
		}
		{
			status_key = $1 FS $2 FS $3
			header_key = status_key FS $4
			if ((status_key in observed_status) && !(header_key in observed)) {
				print
			}
		}
	' "$observed" "$expected" > "$missing"
	if [[ -s "$missing" ]]; then
		echo "Happy-path verifier observed API responses missing reference headers:" >&2
		cat "$missing" >&2
		exit 1
	fi
}

verify_api_response_body_contracts() {
	if [[ ! -s "$api_response_body_file" ]]; then
		return
	fi
	dc exec -T app php -r '
		$contracts = json_decode(file_get_contents("/workspace/apps/php-git-server/api-parity-contracts.json"), true, 512, JSON_THROW_ON_ERROR);
		$schemas = array();
		foreach ($contracts as $operation) {
			foreach (($operation["responses"] ?? array()) as $response) {
				$status = (string) ($response["status"] ?? "");
				if ($status === "" || !is_array($response["schemaByContentType"] ?? null)) {
					continue;
				}
				foreach ($response["schemaByContentType"] as $contentType => $schema) {
					if ($schema === null) {
						continue;
					}
					$key = strtoupper((string) $operation["method"]) . "\t" . (string) $operation["path"] . "\t" . $status . "\t" . strtolower((string) $contentType);
					$schemas[$key] = $schema;
				}
			}
		}
		$excluded = array();

		$failures = array();
		$selfTestErrors = validate_schema(
			array(),
			array(
				"type" => "object",
				"required" => array("id"),
				"properties" => array(
					"id" => array("type" => "string"),
				),
			),
			"$"
		);
		if (!in_array("$.id is required", $selfTestErrors, true)) {
			$failures[] = "response schema validator self-test failed to reject an empty object missing a required field";
		}

		$lineNumber = 0;
		while (($line = fgets(STDIN)) !== false) {
			++$lineNumber;
			$entry = json_decode($line, true);
			if (!is_array($entry)) {
				$failures[] = "line $lineNumber: invalid response manifest entry";
				continue;
			}
			$key = strtoupper((string) $entry["method"]) . "\t" . (string) $entry["route"] . "\t" . (string) $entry["status"] . "\t" . strtolower((string) ($entry["contentType"] ?? "application/json"));
			if (!isset($schemas[$key]) || isset($excluded[$key])) {
				continue;
			}
			try {
				$body = json_decode((string) $entry["body"], true, 512, JSON_THROW_ON_ERROR);
			} catch (Throwable $e) {
				$failures[] = $key . ": response body is not valid JSON";
				continue;
			}
			$errors = validate_schema($body, $schemas[$key], "$");
			foreach ($errors as $error) {
				$failures[] = $key . ": " . $error;
			}
		}

		if ($failures) {
			fwrite(STDERR, "Happy-path verifier observed API JSON bodies outside the reference contract:\n");
			foreach ($failures as $failure) {
				fwrite(STDERR, $failure . "\n");
			}
			exit(1);
		}

		function validate_schema($value, $schema, $path) {
			if (!is_array($schema)) {
				return array();
			}

			$errors = array();
			$type = $schema["type"] ?? null;
			if ($type !== null && !schema_type_matches($value, $type)) {
				$errors[] = $path . " expected " . schema_type_label($type) . ", got " . value_type_label($value);
				return $errors;
			}
			if (array_key_exists("enum", $schema) && is_array($schema["enum"]) && !in_array($value, $schema["enum"], true)) {
				$errors[] = $path . " is not one of the allowed enum values";
			}
			if (is_int($value) || is_float($value)) {
				if (array_key_exists("minimum", $schema) && $value < $schema["minimum"]) {
					$errors[] = $path . " is below minimum " . $schema["minimum"];
				}
				if (array_key_exists("maximum", $schema) && $value > $schema["maximum"]) {
					$errors[] = $path . " is above maximum " . $schema["maximum"];
				}
			}
			if (is_string($value) && isset($schema["pattern"]) && is_string($schema["pattern"])) {
				$pattern = "/" . str_replace("/", "\\/", $schema["pattern"]) . "/";
				if (@preg_match($pattern, "") !== false && !preg_match($pattern, $value)) {
					$errors[] = $path . " does not match pattern";
				}
			}
			$isObjectSchema = $type === "object" || (is_array($type) && in_array("object", $type, true));
			if (is_array($value) && array_is_list($value) && !$isObjectSchema) {
				$itemSchema = $schema["items"] ?? null;
				if (is_array($itemSchema)) {
					foreach ($value as $index => $item) {
						$errors = array_merge($errors, validate_schema($item, $itemSchema, $path . "[" . $index . "]"));
					}
				}
				return $errors;
			}
			if (is_array($value)) {
				$properties = is_array($schema["properties"] ?? null) ? $schema["properties"] : array();
				foreach (($schema["required"] ?? array()) as $required) {
					if (!array_key_exists($required, $value)) {
						$errors[] = $path . "." . $required . " is required";
					}
					if (!array_key_exists($required, $properties)) {
						$properties[$required] = array();
					}
				}
				foreach ($value as $key => $child) {
					if (array_key_exists($key, $properties)) {
						$errors = array_merge($errors, validate_schema($child, $properties[$key], $path . "." . $key));
						continue;
					}
					$additional = $schema["additionalProperties"] ?? true;
					if ($additional === false) {
						$errors[] = $path . "." . $key . " is not allowed";
					} elseif (is_array($additional)) {
						$errors = array_merge($errors, validate_schema($child, $additional, $path . "." . $key));
					}
				}
			}

			return $errors;
		}

		function schema_type_matches($value, $type) {
			if (is_array($type)) {
				foreach ($type as $candidate) {
					if (schema_type_matches($value, $candidate)) {
						return true;
					}
				}
				return false;
			}
			if (!is_string($type)) {
				return true;
			}
			return match ($type) {
				"array" => is_array($value) && array_is_list($value),
				"boolean" => is_bool($value),
				"integer" => is_int($value),
				"null" => $value === null,
				"number" => is_int($value) || is_float($value),
				"object" => is_array($value) && (!array_is_list($value) || count($value) === 0),
				"string" => is_string($value),
				default => true,
			};
		}

		function schema_type_label($type) {
			return is_array($type) ? implode("|", array_map("strval", $type)) : (string) $type;
		}

		function value_type_label($value) {
			if (is_array($value)) {
				return array_is_list($value) ? "array" : "object";
			}
			return get_debug_type($value);
		}
	' < "$api_response_body_file"
}

health_code() {
	: > "$tmp_root/response.txt"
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

json_array_length() {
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
		echo is_array($value) ? count($value) : 0;
	'
}

register_signing_key() {
	local label="$1"
	local public_key="$2"
	dc exec -T -e SIGNING_KEY_LABEL="$label" -e SIGNING_PUBLIC_KEY="$public_key" app sh -lc 'cd /workspace/apps/php-git-server && php -r '\''
		require "vendor/autoload.php";
		$config = \PhpGitServer\Config::fromEnvironment();
		$db = new \PhpGitServer\Db\Database($config);
		$db->migrate();
		$keys = new \PhpGitServer\Auth\SigningKeyRepository($db);
		try {
			$keys->create((string) getenv("SIGNING_KEY_LABEL"), (string) getenv("SIGNING_PUBLIC_KEY"));
		} catch (\PDOException $e) {
			if ($e->getCode() !== "23000") {
				throw $e;
			}
		}
	'\'''
}

repo_metadata_value() {
	local repo="$1"
	local field="$2"
	dc exec -T -e PHP_GIT_SERVER_REPO="$repo" -e JSON_FIELD="$field" app php -r '
		$safe = str_replace(array("/", "\\", ".."), array("__", "__", "_"), trim(getenv("PHP_GIT_SERVER_REPO")));
		$value = json_decode(file_get_contents("/data/repositories/repos/" . $safe . "/metadata.json"), true, 512, JSON_THROW_ON_ERROR);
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

json_entry_value() {
	local collection="$1"
	local path="$2"
	local field="$3"
	dc exec -T -e JSON_COLLECTION="$collection" -e JSON_PATH="$path" -e JSON_FIELD="$field" app php -r '
		$value = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
		foreach (($value[getenv("JSON_COLLECTION")] ?? array()) as $entry) {
			if (($entry["path"] ?? null) !== getenv("JSON_PATH")) {
				continue;
			}
			$result = $entry[getenv("JSON_FIELD")] ?? null;
			if (is_bool($result)) {
				echo $result ? "true" : "false";
			} elseif (is_array($result)) {
				echo json_encode($result, JSON_UNESCAPED_SLASHES);
			} else {
				echo $result;
			}
			exit(0);
		}
		exit(1);
	'
}

json_entry_has_field() {
	local collection="$1"
	local path="$2"
	local field="$3"
	dc exec -T -e JSON_COLLECTION="$collection" -e JSON_PATH="$path" -e JSON_FIELD="$field" app php -r '
		$value = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
		foreach (($value[getenv("JSON_COLLECTION")] ?? array()) as $entry) {
			if (($entry["path"] ?? null) !== getenv("JSON_PATH")) {
				continue;
			}
			echo array_key_exists(getenv("JSON_FIELD"), $entry) ? "true" : "false";
			exit(0);
		}
		exit(1);
	'
}

json_has_field() {
	local field="$1"
	dc exec -T -e JSON_FIELD="$field" app php -r '
		$value = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
		echo array_key_exists(getenv("JSON_FIELD"), $value) ? "true" : "false";
	'
}

json_path_has_field() {
	local path="$1"
	local field="$2"
	dc exec -T -e JSON_PATH="$path" -e JSON_FIELD="$field" app php -r '
		$value = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
		foreach (explode(".", getenv("JSON_PATH")) as $segment) {
			if (is_array($value) && array_key_exists($segment, $value)) {
				$value = $value[$segment];
				continue;
			}
			echo "false";
			exit(0);
		}
		echo is_array($value) && array_key_exists(getenv("JSON_FIELD"), $value) ? "true" : "false";
	'
}

json_array_contains() {
	local field="$1"
	local expected="$2"
	dc exec -T -e JSON_FIELD="$field" -e JSON_EXPECTED="$expected" app php -r '
		$value = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
		foreach (explode(".", getenv("JSON_FIELD")) as $part) {
			if ($part === "") {
				continue;
			}
			$key = ctype_digit($part) ? (int) $part : $part;
			$value = $value[$key];
		}
		echo in_array(getenv("JSON_EXPECTED"), is_array($value) ? $value : array(), true) ? "true" : "false";
	'
}

html_attr_value() {
	local field="$1"
	dc exec -T -e HTML_FIELD="$field" app php -r '
		$html = stream_get_contents(STDIN);
		$field = preg_quote(getenv("HTML_FIELD"), "/");
		if (!preg_match("/name=\"" . $field . "\" value=\"([^\"]*)\"/", $html, $matches)) {
			exit(1);
		}
		echo html_entity_decode($matches[1], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
	'
}

if ! git lfs version >/dev/null 2>&1; then
	echo "git-lfs is required for PHP Git Server happy-path verification" >&2
	exit 1
fi

dc up -d --build >/dev/null

for _ in $(seq 1 30); do
	if [[ "$(health_code)" == "200" ]]; then
		break
	fi
	sleep 1
done
[[ "$(health_code)" == "200" ]]

admin_cookie="$tmp_root/admin-cookie.txt"
admin_headers="$tmp_root/admin-headers.txt"
git_headers="$tmp_root/git-headers.txt"
problem_headers="$tmp_root/problem-headers.txt"
[[ "$(status_code "$base_url/administrator")" == "404" ]]
grep -q 'not_found' "$tmp_root/response.txt"
[[ "$(curl -sS -D "$admin_headers" -c "$admin_cookie" -o "$tmp_root/response.txt" -w '%{http_code}' "$base_url/admin")" == "200" ]]
grep -q 'PHP Git Server Admin' "$tmp_root/response.txt"
grep -qi 'Set-Cookie: PHPGITADMINSESSID=.*Path=/admin' "$admin_headers"
grep -qi 'HttpOnly' "$admin_headers"
grep -qi 'SameSite=Lax' "$admin_headers"
grep -qi 'X-Frame-Options: DENY' "$admin_headers"
grep -qi "^Content-Security-Policy: default-src 'none'" "$admin_headers"
grep -qi '^Permissions-Policy: .*camera=()' "$admin_headers"
admin_csrf="$(html_attr_value _csrf < "$tmp_root/response.txt")"
[[ "$(status_code "$base_url/admin/login")" == "404" ]]
grep -q 'admin_not_found' "$tmp_root/response.txt"
: > "$admin_headers"
[[ "$(curl -sS -D "$admin_headers" -o "$tmp_root/admin-forwarded.txt" -w '%{http_code}' -H 'X-Forwarded-Proto: https' "$base_url/admin")" == "200" ]]
grep -qi 'Set-Cookie: PHPGITADMINSESSID=.*Secure' "$admin_headers"
: > "$admin_headers"
[[ "$(curl -sS -D "$admin_headers" -o "$tmp_root/admin-forwarded-standard.txt" -w '%{http_code}' -H 'Forwarded: for=127.0.0.1; proto=https; host=git.example.test' "$base_url/admin")" == "200" ]]
grep -qi 'Set-Cookie: PHPGITADMINSESSID=.*Secure' "$admin_headers"
[[ -n "$admin_csrf" ]]
[[ "$(status_code "$base_url/admin/login" -b "$admin_cookie" -c "$admin_cookie" -X POST -d 'password=admin')" == "400" ]]
grep -q 'admin_csrf_invalid' "$tmp_root/response.txt"
[[ "$(curl -sS -D "$admin_headers" -b "$admin_cookie" -c "$admin_cookie" -o "$tmp_root/response.txt" -w '%{http_code}' "$base_url/admin/login" -X POST --data-urlencode "_csrf=$admin_csrf" --data-urlencode 'password=admin')" == "303" ]]
grep -qi 'Location: /admin' "$admin_headers"
[[ "$(curl -sS -b "$admin_cookie" -c "$admin_cookie" -o "$tmp_root/response.txt" -w '%{http_code}' "$base_url/admin")" == "200" ]]
grep -q 'Create Git key' "$tmp_root/response.txt"
grep -q 'Add signing key' "$tmp_root/response.txt"
admin_csrf="$(html_attr_value _csrf < "$tmp_root/response.txt")"
: > "$admin_headers"
[[ "$(curl -sS -D "$admin_headers" -b "$admin_cookie" -c "$admin_cookie" -o "$tmp_root/response.txt" -w '%{http_code}' "$base_url/admin/unknown")" == "404" ]]
grep -q 'admin_not_found' "$tmp_root/response.txt"
grep -qi "^Content-Security-Policy: default-src 'none'" "$admin_headers"
if grep -q 'Create Git key' "$tmp_root/response.txt"; then
	echo "unknown admin route rendered dashboard" >&2
	exit 1
fi
[[ "$(status_code "$base_url/admin/tokens" -b "$admin_cookie")" == "404" ]]
grep -q 'admin_not_found' "$tmp_root/response.txt"
[[ "$(status_code "$base_url/admin/signing-keys" -b "$admin_cookie")" == "404" ]]
grep -q 'admin_not_found' "$tmp_root/response.txt"
[[ "$(status_code "$base_url/admin/tokens" -b "$admin_cookie" -c "$admin_cookie" -X POST -d 'label=blocked&repo_pattern=e2e/*&scopes=git:read&ttl_hours=1')" == "400" ]]
grep -q 'admin_csrf_invalid' "$tmp_root/response.txt"
[[ "$(status_code "$base_url/admin/signing-keys" -b "$admin_cookie" -c "$admin_cookie" -X POST -d 'label=blocked&public_key=ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIEbogus blocked')" == "400" ]]
grep -q 'admin_csrf_invalid' "$tmp_root/response.txt"
[[ "$(curl -sS -D "$admin_headers" -b "$admin_cookie" -c "$admin_cookie" -o "$tmp_root/response.txt" -w '%{http_code}' "$base_url/admin/tokens" -X POST --data-urlencode "_csrf=$admin_csrf" --data-urlencode 'label=admin verifier' --data-urlencode 'repo_pattern=e2e/*' --data-urlencode 'scopes=git:read' --data-urlencode 'ttl_hours=1')" == "303" ]]
grep -qi 'Location: /admin' "$admin_headers"
: > "$tmp_root/response.txt"
[[ "$(curl -sS -D "$problem_headers" -o "$tmp_root/response.txt" -w '%{http_code}' "$base_url/api/repos" -b "$admin_cookie")" == "401" ]]
grep -qi '^Content-Type: application/problem+json' "$problem_headers"
assert_no_admin_cookie_header "$problem_headers" "API route issued an admin session cookie"
[[ "$(json_value type < "$tmp_root/response.txt")" == "about:blank" ]]
[[ "$(json_value title < "$tmp_root/response.txt")" == "Unauthorized" ]]
[[ "$(json_value status < "$tmp_root/response.txt")" == "401" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "missing token" ]]
[[ "$(json_value error < "$tmp_root/response.txt")" == "missing token" ]]
[[ "$(status_code "$base_url/admin/logout" -b "$admin_cookie")" == "405" ]]
grep -q 'method_not_allowed' "$tmp_root/response.txt"
[[ "$(curl -sS -D "$admin_headers" -b "$admin_cookie" -c "$admin_cookie" -o "$tmp_root/response.txt" -w '%{http_code}' "$base_url/admin/logout" -X POST --data-urlencode "_csrf=$admin_csrf")" == "303" ]]
grep -qi 'Location: /admin' "$admin_headers"
grep -qi 'Set-Cookie: PHPGITADMINSESSID=' "$admin_headers"
grep -qi 'expires=' "$admin_headers"
[[ "$(curl -sS -b "$admin_cookie" -c "$admin_cookie" -o "$tmp_root/response.txt" -w '%{http_code}' "$base_url/admin")" == "200" ]]
grep -q 'action="/admin/login"' "$tmp_root/response.txt"
if grep -q 'Create Git key' "$tmp_root/response.txt"; then
	echo "admin dashboard remained accessible after logout" >&2
	exit 1
fi

jwt_create_token="$(
	dc exec -T -e PHP_GIT_SERVER_CREATE_REPO="$jwt_create_repo_id" app php -r '
		require "vendor/autoload.php";
		$config = PhpGitServer\Config::fromEnvironment();
		$client = new WordPress\PhpGitServer\Client([
			"name" => "php-git-server",
			"key" => (string) file_get_contents($config->jwtPrivateKeyFile),
			"baseUrl" => "http://127.0.0.1/api",
		]);
		echo $client->generate_jwt(getenv("PHP_GIT_SERVER_CREATE_REPO"), ["repo:write", "git:read"], 3600), PHP_EOL;
	'
)"
[[ "$(status_code "$base_url/api/repos?default_branch=trunk" \
	-X POST \
	-H "Authorization: Bearer $jwt_create_token" \
	-H 'Content-Type: application/json' \
	-d '{}')" == "200" ]]
[[ "$(json_value repo_id < "$tmp_root/response.txt")" == "$jwt_create_repo_id" ]]
[[ "$(json_value http_url < "$tmp_root/response.txt")" == "$base_url/$jwt_create_repo_id" ]]
[[ "$(json_value message < "$tmp_root/response.txt")" == "repository created" ]]
[[ "$(status_code "$base_url/api/repos/$jwt_create_repo_id" -H "Authorization: Bearer $jwt_create_token")" == "200" ]]
[[ "$(json_value default_branch < "$tmp_root/response.txt")" == "trunk" ]]
[[ "$(json_has_field id < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field defaultBranch < "$tmp_root/response.txt")" == "false" ]]
[[ "$(status_code "$base_url/api/repos/$jwt_create_repo_id" -X DELETE -H "Authorization: Bearer $jwt_create_token")" == "200" ]]
[[ "$(json_value repo_id < "$tmp_root/response.txt")" == "$jwt_create_repo_id" ]]
[[ "$(json_value message < "$tmp_root/response.txt")" == "Repository $jwt_create_repo_id deletion initiated. Physical storage cleanup will complete asynchronously." ]]
[[ "$(status_code "$base_url/api/repos/$jwt_create_repo_id" -H "Authorization: Bearer $jwt_create_token")" == "404" ]]
[[ "$(status_code "$base_url/api/repos/$jwt_create_repo_id" -X DELETE -H "Authorization: Bearer $jwt_create_token")" == "409" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "repository already deleted" ]]

forwarded_create_token="$(
	dc exec -T -e PHP_GIT_SERVER_CREATE_REPO="$forwarded_repo_id" app php -r '
		require "vendor/autoload.php";
		$config = PhpGitServer\Config::fromEnvironment();
		$client = new WordPress\PhpGitServer\Client([
			"name" => "php-git-server",
			"key" => (string) file_get_contents($config->jwtPrivateKeyFile),
			"baseUrl" => "http://127.0.0.1/api",
		]);
		echo $client->generate_jwt(getenv("PHP_GIT_SERVER_CREATE_REPO"), ["repo:write", "git:read"], 3600), PHP_EOL;
	'
)"
[[ "$(status_code "$base_url/api/repos" \
	-X POST \
	-H "Authorization: Bearer $forwarded_create_token" \
	-H 'Content-Type: application/json' \
	-d '{"unexpected":true}')" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "request body does not match API contract: body.unexpected is not allowed" ]]
[[ "$(status_code "$base_url/api/repos" \
	-X POST \
	-H "Authorization: Bearer $forwarded_create_token" \
	-H 'Content-Type: application/json' \
	-H 'X-Forwarded-Proto: https' \
	-H 'X-Forwarded-Host: git.example.test' \
	-H 'X-Forwarded-Port: 8443' \
	-H 'X-Forwarded-Prefix: /git' \
	-d '{"default_branch":"main"}')" == "200" ]]
[[ "$(json_value repo_id < "$tmp_root/response.txt")" == "$forwarded_repo_id" ]]
[[ "$(json_value http_url < "$tmp_root/response.txt")" == "https://git.example.test:8443/git/$forwarded_repo_id" ]]
[[ "$(status_code "$base_url/api/repos/$forwarded_repo_id" -X DELETE -H "Authorization: Bearer $forwarded_create_token")" == "200" ]]

rfc_forwarded_create_token="$(
	dc exec -T -e PHP_GIT_SERVER_CREATE_REPO="$rfc_forwarded_repo_id" app php -r '
		require "vendor/autoload.php";
		$config = PhpGitServer\Config::fromEnvironment();
		$client = new WordPress\PhpGitServer\Client([
			"name" => "php-git-server",
			"key" => (string) file_get_contents($config->jwtPrivateKeyFile),
			"baseUrl" => "http://127.0.0.1/api",
		]);
		echo $client->generate_jwt(getenv("PHP_GIT_SERVER_CREATE_REPO"), ["repo:write", "git:read"], 3600), PHP_EOL;
	'
)"
[[ "$(status_code "$base_url/api/repos" \
	-X POST \
	-H "Authorization: Bearer $rfc_forwarded_create_token" \
	-H 'Content-Type: application/json' \
	-H 'Forwarded: for=127.0.0.1; proto=https; host=git.example.test:8443' \
	-H 'X-Forwarded-Prefix: /git' \
	-d '{"default_branch":"main"}')" == "200" ]]
[[ "$(json_value repo_id < "$tmp_root/response.txt")" == "$rfc_forwarded_repo_id" ]]
[[ "$(json_value http_url < "$tmp_root/response.txt")" == "https://git.example.test:8443/git/$rfc_forwarded_repo_id" ]]
[[ "$(status_code "$base_url/api/repos/$rfc_forwarded_repo_id" -X DELETE -H "Authorization: Bearer $rfc_forwarded_create_token")" == "200" ]]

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

read -r revoked_key revoked_key_id revoked_key_hash < <(
	dc exec -T app php -r '
		require "vendor/autoload.php";
		$config = PhpGitServer\Config::fromEnvironment();
		$db = new PhpGitServer\Db\Database($config);
		$db->migrate();
		$tokens = new PhpGitServer\Auth\TokenRepository($db);
		$created = $tokens->create("revoked verifier", "e2e/revoked-*", ["repo:write", "git:read"], 3600);
		$record = $created["record"];
		$tokens->revoke((int) $record["id"]);
		echo $created["token"], " ", $record["id"], " ", $record["token_hash"], PHP_EOL;
	'
)
[[ "$revoked_key" == pgs_* ]]
[[ "$revoked_key_hash" =~ ^[0-9a-f]{64}$ ]]
[[ "$revoked_key_hash" == "$(printf '%s' "$revoked_key" | sha256sum | awk '{print $1}')" ]]
[[ "$revoked_key_hash" != "$revoked_key" ]]
dc exec -T -e PHP_GIT_SERVER_TOKEN_ID="$revoked_key_id" -e PHP_GIT_SERVER_TOKEN="$revoked_key" app php -r '
	require "vendor/autoload.php";
	$config = PhpGitServer\Config::fromEnvironment();
	$db = new PhpGitServer\Db\Database($config);
	$stmt = $db->pdo()->prepare("SELECT token_hash, revoked_at FROM provisioning_tokens WHERE id = ?");
	$stmt->execute([(int) getenv("PHP_GIT_SERVER_TOKEN_ID")]);
	$row = $stmt->fetch();
	if (!is_array($row) || $row["token_hash"] === getenv("PHP_GIT_SERVER_TOKEN") || $row["revoked_at"] === null) {
		exit(1);
	}
'
[[ "$(status_code "$base_url/api/repos" \
	-X POST \
	-H "Authorization: Bearer $revoked_key" \
	-H 'Content-Type: application/json' \
	-d '{"id":"e2e/revoked-should-not-create"}')" == "401" ]]
[[ "$(json_value error < "$tmp_root/response.txt")" == "invalid_token" ]]

[[ "$(status_code "$base_url/$repo_id/info/refs?service=git-upload-pack")" == "401" ]]
grep -q 'missing_auth' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/$repo_id/info/lfs/objects/batch" \
	-D "$git_headers" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d '{"operation":"download","objects":[]}' )" == "401" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
grep -qi '^LFS-Authenticate: Basic realm="Git LFS"' "$git_headers"
[[ "$(json_value message < "$tmp_root/response.txt")" == "missing_auth" ]]

[[ "$(status_code "$base_url/$repo_id/info/lfs/objects/batch" \
	-D "$git_headers" \
	-u 'auth:not-a-real-key' \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d '{"operation":"download","objects":[]}' )" == "401" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
grep -qi '^LFS-Authenticate: Basic realm="Git LFS"' "$git_headers"
[[ "$(json_value message < "$tmp_root/response.txt")" == "invalid_key" ]]

[[ "$(status_code "$base_url/$repo_id/info/lfs/objects/batch" \
	-D "$git_headers" \
	-u "git:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d '{"operation":"download","objects":[]}' )" == "401" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
grep -qi '^LFS-Authenticate: Basic realm="Git LFS"' "$git_headers"
[[ "$(json_value message < "$tmp_root/response.txt")" == "missing token" ]]

[[ "$(status_code "$base_url/not-allowed/repo/info/refs?service=git-upload-pack" -u "auth:$key")" == "403" ]]
grep -q 'repo_not_allowed_by_key_pattern' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/not-allowed/repo/info/lfs/objects/batch" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d '{"operation":"download","objects":[]}' )" == "403" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value message < "$tmp_root/response.txt")" == "repo_not_allowed_by_key_pattern" ]]

no_exp_token="$(
	dc exec -T -e PHP_GIT_SERVER_REPO="$repo_id" app php -r '
		require "vendor/autoload.php";
		$config = PhpGitServer\Config::fromEnvironment();
		echo WordPress\PhpGitServer\Jwt::sign([
			"iss" => "php-git-server",
			"sub" => "no-exp-verifier",
			"repo" => getenv("PHP_GIT_SERVER_REPO"),
			"scopes" => ["git:read"],
			"iat" => time(),
		], (string) file_get_contents($config->jwtPrivateKeyFile)), PHP_EOL;
	'
)"
[[ "$(status_code "$base_url/api/repos/$repo_id" -H "Authorization: Bearer $no_exp_token")" == "401" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "JWT exp claim is required" ]]

: > "$git_headers"
[[ "$(status_code "$base_url/$repo_id/info/refs?service=git-upload-pack" -D "$git_headers" -u "auth:$key")" == "200" ]]
assert_no_admin_cookie_header "$git_headers" "Git upload-pack advertisement issued an admin session cookie"
grep -qi '^Content-Type: application/x-git-upload-pack-advertisement' "$git_headers"
grep -qi '^Cache-Control: no-cache' "$git_headers"
grep -qi '^Git-Protocol: version=2' "$git_headers"
grep -aq '^001e# service=git-upload-pack' "$tmp_root/response.txt"
grep -aq '000eversion 2' "$tmp_root/response.txt"

: > "$git_headers"
[[ "$(status_code "$base_url/$repo_id/info/refs?service=git-receive-pack" -D "$git_headers" -u "auth:$key")" == "200" ]]
grep -qi '^Content-Type: application/x-git-receive-pack-advertisement' "$git_headers"
grep -qi '^Cache-Control: no-cache' "$git_headers"
grep -qi '^Git-Protocol: version=2' "$git_headers"
grep -aq '^001f# service=git-receive-pack' "$tmp_root/response.txt"

push_repo="$tmp_root/source"
clone_repo="$tmp_root/clone"
shallow_clone_repo="$tmp_root/shallow-clone"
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
printf 'second commit\n' > HISTORY.md
git add HISTORY.md
git commit -m 'second commit' >/dev/null
GIT_TERMINAL_PROMPT=0 git push origin main >/dev/null
latest_commit_sha="$(git rev-parse HEAD)"

cd "$tmp_root"
GIT_TERMINAL_PROMPT=0 git clone "${base_url/http:\/\//http:\/\/auth:$key@}/$repo_id" "$clone_repo" >/dev/null
grep -q 'hello php git server' "$clone_repo/README.md"
grep -q 'second commit' "$clone_repo/HISTORY.md"

GIT_TERMINAL_PROMPT=0 git clone --depth 1 "${base_url/http:\/\//http:\/\/auth:$key@}/$repo_id" "$shallow_clone_repo" >/dev/null
[[ "$(git -C "$shallow_clone_repo" rev-list --count HEAD)" == "1" ]]
grep -q "$latest_commit_sha" "$shallow_clone_repo/.git/shallow"
grep -q 'second commit' "$shallow_clone_repo/HISTORY.md"

cd "$push_repo"
git switch -c multi-one main >/dev/null
printf 'multi one\n' > MULTI_ONE.md
git add MULTI_ONE.md
git commit -m 'multi one' >/dev/null
git switch -c multi-two main >/dev/null
printf 'multi two\n' > MULTI_TWO.md
git add MULTI_TWO.md
git commit -m 'multi two' >/dev/null
GIT_TERMINAL_PROMPT=0 git push -o ci.skip origin multi-one:refs/heads/multi-one multi-two:refs/heads/multi-two >/dev/null
GIT_TERMINAL_PROMPT=0 git ls-remote origin refs/heads/multi-one refs/heads/multi-two > "$tmp_root/multi-push-refs.txt"
grep -q 'refs/heads/multi-one' "$tmp_root/multi-push-refs.txt"
grep -q 'refs/heads/multi-two' "$tmp_root/multi-push-refs.txt"
git switch main >/dev/null
cd "$tmp_root"

[[ "$(status_code "$base_url/$repo_id/info/refs" -D "$git_headers" -u "auth:$key")" == "200" ]]
grep -qi '^Content-Type: text/plain; charset=utf-8' "$git_headers"
grep -qi '^Cache-Control: no-cache' "$git_headers"
grep -q "${latest_commit_sha}[[:space:]]refs/heads/main" "$tmp_root/response.txt"
if grep -q 'HEAD' "$tmp_root/response.txt"; then
	echo "dumb Git info/refs included HEAD" >&2
	exit 1
fi
if grep -qi '^Content-Type: application/x-git-' "$git_headers"; then
	echo "dumb Git info/refs used a smart Git content type" >&2
	exit 1
fi

[[ "$(status_code "$base_url/$repo_id/HEAD" -D "$git_headers" -u "auth:$key")" == "200" ]]
grep -qi '^Content-Type: text/plain; charset=utf-8' "$git_headers"
grep -qi '^Cache-Control: no-cache' "$git_headers"
grep -qx 'ref: refs/heads/main' "$tmp_root/response.txt"
if grep -qi '^Content-Type: application/x-git-' "$git_headers"; then
	echo "dumb Git HEAD used a smart Git content type" >&2
	exit 1
fi

[[ "$(status_code "$base_url/$repo_id.git/HEAD" -D "$git_headers" -u "auth:$key")" == "200" ]]
grep -qi '^Content-Type: text/plain; charset=utf-8' "$git_headers"
grep -qx 'ref: refs/heads/main' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/$repo_id/info/refs?service=git-not-real" -D "$git_headers" -u "auth:$key")" == "403" ]]
grep -qi '^Content-Type: text/plain; charset=utf-8' "$git_headers"
grep -q 'forbidden service' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$repo_id\",\"scopes\":[\"git:read\",\"git:write\"],\"ttl\":3600,\"refPolicies\":[{\"pattern\":\"main\",\"ops\":[\"no-push\"]}]}")" == "200" ]]
protected_remote_url="$(json_value authenticated_remote_url < "$tmp_root/response.txt")"
cd "$push_repo"
printf 'blocked by policy\n' >> README.md
git add README.md
git commit -m 'blocked policy commit' >/dev/null
git remote add protected "$protected_remote_url"
if GIT_TERMINAL_PROMPT=0 git push protected main >"$tmp_root/protected-push.log" 2>&1; then
	echo "protected push unexpectedly succeeded" >&2
	exit 1
fi
grep -q 'ref policy rejected push' "$tmp_root/protected-push.log"

git fetch origin main >/dev/null
git reset --hard origin/main >/dev/null
git switch -C agents/worker main >/dev/null
printf 'allowed agent branch\n' > AGENT_POLICY.md
git add AGENT_POLICY.md
git commit -m 'allowed agent policy branch' >/dev/null
[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$repo_id\",\"scopes\":[\"git:read\",\"git:write\"],\"ttl\":3600,\"refPolicies\":[{\"pattern\":\"agents/*\"},{\"pattern\":\"*\",\"ops\":[\"no-push\"]}]}")" == "200" ]]
agent_allow_remote_url="$(json_value authenticated_remote_url < "$tmp_root/response.txt")"
git remote add agent-allow "$agent_allow_remote_url"
GIT_TERMINAL_PROMPT=0 git push agent-allow HEAD:refs/heads/agents/worker >/dev/null
GIT_TERMINAL_PROMPT=0 git ls-remote agent-allow refs/heads/agents/worker > "$tmp_root/agent-allow-refs.txt"
grep -q 'refs/heads/agents/worker' "$tmp_root/agent-allow-refs.txt"
git switch main >/dev/null
printf 'blocked by catch all\n' > BLOCKED_AGENT_POLICY.md
git add BLOCKED_AGENT_POLICY.md
git commit -m 'blocked by catch all policy' >/dev/null
if GIT_TERMINAL_PROMPT=0 git push agent-allow main >"$tmp_root/agent-catchall-push.log" 2>&1; then
	echo "catch-all ref policy unexpectedly allowed main" >&2
	exit 1
fi
grep -q 'ref policy rejected push' "$tmp_root/agent-catchall-push.log"

[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$repo_id\",\"scopes\":[\"git:read\",\"git:write\"],\"ttl\":3600,\"refPolicies\":[{\"pattern\":\"main\",\"ops\":[\"verify-sig\"]}]}")" == "200" ]]
verify_sig_jwt="$(json_value token < "$tmp_root/response.txt")"
verify_sig_remote_url="$(json_value authenticated_remote_url < "$tmp_root/response.txt")"
git remote add verify-sig "$verify_sig_remote_url"
if GIT_TERMINAL_PROMPT=0 git push verify-sig main >"$tmp_root/verify-sig-push.log" 2>&1; then
	echo "verify-sig push unexpectedly accepted an unsigned commit" >&2
	exit 1
fi
grep -q 'signature verification failed' "$tmp_root/verify-sig-push.log"
ssh-keygen -q -t ed25519 -N '' -C "verify-sig-$repo_id" -f "$tmp_root/verify-sig-key"
register_signing_key "happy path verify-sig" "$(cat "$tmp_root/verify-sig-key.pub")"
git fetch origin main >/dev/null
git reset --hard origin/main >/dev/null
git config gpg.format ssh
git config user.signingkey "$tmp_root/verify-sig-key"
printf 'signed policy ok\n' > SIGNED_POLICY.md
git add SIGNED_POLICY.md
git commit -S -m 'signed policy commit' >/dev/null
GIT_TERMINAL_PROMPT=0 git push verify-sig main >/dev/null
verify_sig_commit_sha="$(git rev-parse HEAD)"
GIT_TERMINAL_PROMPT=0 git ls-remote origin refs/heads/main > "$tmp_root/verify-sig-refs.txt"
grep -q "$verify_sig_commit_sha[[:space:]]refs/heads/main" "$tmp_root/verify-sig-refs.txt"
[[ "$(status_code "$base_url/api/repos/$repo_id/commit?sha=$verify_sig_commit_sha" -H "Authorization: Bearer $verify_sig_jwt")" == "200" ]]
json_value commit.signature < "$tmp_root/response.txt" | grep -q -- '-----BEGIN SSH SIGNATURE-----'
json_value commit.payload < "$tmp_root/response.txt" | grep -q 'signed policy commit'
if json_value commit.payload < "$tmp_root/response.txt" | grep -q '^gpgsig '; then
	echo "signed commit payload included gpgsig header" >&2
	exit 1
fi

git remote add ephemeral "${base_url/http:\/\//http:\/\/auth:$key@}/$repo_id+ephemeral.git"
GIT_TERMINAL_PROMPT=0 git push ephemeral HEAD:refs/heads/scratch-git >/dev/null
GIT_TERMINAL_PROMPT=0 git ls-remote ephemeral refs/heads/scratch-git > "$tmp_root/ephemeral-refs.txt"
grep -q 'refs/heads/scratch-git' "$tmp_root/ephemeral-refs.txt"
if GIT_TERMINAL_PROMPT=0 git ls-remote origin refs/heads/scratch-git | grep -q 'refs/heads/scratch-git'; then
	echo "ephemeral branch leaked into default namespace" >&2
	exit 1
fi
[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$repo_id\",\"scopes\":[\"git:read\",\"git:write\"],\"ttl\":3600,\"refPolicies\":[{\"pattern\":\"refs/namespaces/ephemeral/*\",\"ops\":[\"no-push\"]}]}")" == "200" ]]
ephemeral_block_remote_url="$(json_value ephemeral_remote_url < "$tmp_root/response.txt")"
git remote add ephemeral-block "$ephemeral_block_remote_url"
if GIT_TERMINAL_PROMPT=0 git push ephemeral-block HEAD:refs/heads/policy-blocked >"$tmp_root/ephemeral-policy-push.log" 2>&1; then
	echo "ephemeral namespace ref policy unexpectedly allowed push" >&2
	exit 1
fi
grep -q 'ref policy rejected push' "$tmp_root/ephemeral-policy-push.log"

cd "$tmp_root"

[[ "$(status_code "$base_url/api/repos/$api_repo_id")" == "401" ]]
grep -q 'missing token' "$tmp_root/response.txt"

webhook_capture_port=$((19000 + $$ % 1000))
webhook_capture_dir="$(dc exec -T app mktemp -d /tmp/pgs-webhook-capture.XXXXXX | tr -d '\r')"
webhook_capture_file="$webhook_capture_dir/request.json"
dc exec -T -e CAPTURE_DIR="$webhook_capture_dir" app sh -lc 'printf %s "PD9waHAKJGhlYWRlcnMgPSBmdW5jdGlvbl9leGlzdHMoImdldGFsbGhlYWRlcnMiKSA/IGdldGFsbGhlYWRlcnMoKSA6IGFycmF5KCk7CiRib2R5ID0gZmlsZV9nZXRfY29udGVudHMoInBocDovL2lucHV0Iik7CmZpbGVfcHV0X2NvbnRlbnRzKGdldGVudigiUEdTX1dFQkhPT0tfQ0FQVFVSRV9GSUxFIiksIGpzb25fZW5jb2RlKGFycmF5KAogICAgIm1ldGhvZCIgPT4gJF9TRVJWRVJbIlJFUVVFU1RfTUVUSE9EIl0gPz8gIiIsCiAgICAidXJpIiA9PiAkX1NFUlZFUlsiUkVRVUVTVF9VUkkiXSA/PyAiIiwKICAgICJoZWFkZXJzIiA9PiAkaGVhZGVycywKICAgICJib2R5IiA9PiAkYm9keSwKKSwgSlNPTl9VTkVTQ0FQRURfU0xBU0hFUyB8IEpTT05fUFJFVFRZX1BSSU5UKSk7Cmh0dHBfcmVzcG9uc2VfY29kZSgyMDQpOwo=" | base64 -d > "$CAPTURE_DIR/index.php"'
dc exec -T -e CAPTURE_DIR="$webhook_capture_dir" -e CAPTURE_PORT="$webhook_capture_port" -e PGS_WEBHOOK_CAPTURE_FILE="$webhook_capture_file" app sh -lc 'nohup php -S 127.0.0.1:"$CAPTURE_PORT" -t "$CAPTURE_DIR" >/tmp/pgs-webhook-capture.log 2>&1 & echo $! > "$CAPTURE_DIR/pid"'
sleep 1

[[ "$(status_code "$base_url/api/repos" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"id\":\"$api_repo_id\",\"defaultBranch\":\"main\",\"webhooks\":[{\"id\":\"capture\",\"url\":\"http://127.0.0.1:$webhook_capture_port\",\"secret\":\"happy-path-webhook-secret\",\"events\":[\"push\"]}]}")" == "200" ]]
[[ "$(json_value repo_id < "$tmp_root/response.txt")" == "$api_repo_id" ]]
[[ "$(json_value http_url < "$tmp_root/response.txt")" == "$base_url/$api_repo_id" ]]
[[ "$(json_value message < "$tmp_root/response.txt")" == "repository created" ]]

[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$api_repo_id\",\"scopes\":[\"repo:write\",\"org:read\",\"git:read\",\"git:write\"],\"ttl\":3600}")" == "200" ]]
jwt="$(json_value token < "$tmp_root/response.txt")"
grep -q "\"ephemeral_remote_url\"" "$tmp_root/response.txt"
grep -q "\"import_remote_url\"" "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-H 'Forwarded: for=127.0.0.1; proto=https; host=git.example.test:8443' \
	-H 'X-Forwarded-Prefix: /git' \
	-d "{\"repo\":\"$api_repo_id\",\"scopes\":[\"git:read\",\"git:write\"],\"ttl\":3600}")" == "200" ]]
proxy_remote_url="$(json_value remote_url < "$tmp_root/response.txt")"
proxy_authenticated_remote_url="$(json_value authenticated_remote_url < "$tmp_root/response.txt")"
proxy_ephemeral_remote_url="$(json_value ephemeral_remote_url < "$tmp_root/response.txt")"
proxy_import_remote_url="$(json_value import_remote_url < "$tmp_root/response.txt")"
[[ "$proxy_remote_url" == "https://git.example.test:8443/git/$api_repo_id" ]]
[[ "$proxy_authenticated_remote_url" == https://t:*"@git.example.test:8443/git/$api_repo_id" ]]
[[ "$proxy_ephemeral_remote_url" == https://t:*"@git.example.test:8443/git/$api_repo_id+ephemeral.git" ]]
[[ "$proxy_import_remote_url" == https://t:*"@git.example.test:8443/git/$api_repo_id+import.git" ]]

[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-H 'X-Forwarded-Proto: https' \
	-H 'X-Forwarded-Host: git.example.test' \
	-H 'X-Forwarded-Port: 443' \
	-H 'X-Forwarded-Prefix: /git' \
	-d "{\"repo\":\"$api_repo_id\",\"scopes\":[\"git:read\",\"git:write\"],\"ttl\":3600}")" == "200" ]]
[[ "$(json_value remote_url < "$tmp_root/response.txt")" == "https://git.example.test/git/$api_repo_id" ]]

[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-H 'X-Forwarded-Proto: http' \
	-H 'X-Forwarded-Host: git.example.test' \
	-H 'X-Forwarded-Port: 80' \
	-H 'X-Forwarded-Prefix: /git' \
	-d "{\"repo\":\"$api_repo_id\",\"scopes\":[\"git:read\",\"git:write\"],\"ttl\":3600}")" == "200" ]]
[[ "$(json_value remote_url < "$tmp_root/response.txt")" == "http://git.example.test/git/$api_repo_id" ]]

auth_header="Authorization: Bearer $jwt"
[[ "$(status_code "$base_url/api/repos?q=$api_repo_id" -H "$auth_header")" == "200" ]]
[[ "$(json_value repos.0.repo_id < "$tmp_root/response.txt")" == "$api_repo_id" ]]
[[ "$(json_value repos.0.url < "$tmp_root/response.txt")" == "$api_repo_id" ]]
[[ "$(json_value repos.0.default_branch < "$tmp_root/response.txt")" == "main" ]]
[[ -n "$(json_value repos.0.created_at < "$tmp_root/response.txt")" ]]
[[ "$(json_path_has_field repos.0 id < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field repos.0 defaultBranch < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field repos.0 baseRepo < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field items < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field next_cursor < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field nextCursor < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field hasMore < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos?q=e2e%2F&limit=1" -H "$auth_header")" == "200" ]]
repo_next_cursor="$(json_value next_cursor < "$tmp_root/response.txt")"
[[ "$repo_next_cursor" =~ ^[A-Za-z0-9_-]+$ ]]
if [[ "$repo_next_cursor" =~ ^[0-9]+$ ]]; then
	echo "repo list next_cursor should be opaque, not a numeric offset" >&2
	exit 1
fi
[[ "$(status_code "$base_url/api/repos?q=e2e%2F&limit=1&cursor=$repo_next_cursor" -H "$auth_header")" == "200" ]]
[[ "$(json_array_length repos < "$tmp_root/response.txt")" == "1" ]]
[[ "$(status_code "$base_url/api/repos?q=e2e%2F&limit=0" -H "$auth_header")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "limit is below minimum 1" ]]
[[ "$(status_code "$base_url/api/repos?q=e2e%2F&limit=101" -H "$auth_header")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "limit is above maximum 100" ]]
[[ "$(status_code "$base_url/api/repos?cursor=not-a-valid-cursor" -H "$auth_header")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "invalid cursor" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id" -H "$auth_header")" == "200" ]]
[[ "$(json_value repo_id < "$tmp_root/response.txt")" == "$api_repo_id" ]]
[[ "$(json_value url < "$tmp_root/response.txt")" == "$api_repo_id" ]]
[[ "$(json_value default_branch < "$tmp_root/response.txt")" == "main" ]]
[[ -n "$(json_value created_at < "$tmp_root/response.txt")" ]]
[[ "$(json_has_field id < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field defaultBranch < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field baseRepo < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field webhooks < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field webhookDeliveries < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field webhookRetries < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field importArchival < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field upstreamPush < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field createdAt < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field updatedAt < "$tmp_root/response.txt")" == "false" ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id" \
	-X PATCH \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"default_branch":"main"}')" == "200" ]]
[[ "$(json_value id < "$tmp_root/response.txt")" == "$api_repo_id" ]]
[[ "$(json_value url < "$tmp_root/response.txt")" == "$api_repo_id" ]]
[[ "$(json_value default_branch < "$tmp_root/response.txt")" == "main" ]]

[[ "$(status_code "$base_url/api/v1/repos?q=$api_repo_id" -H "$auth_header")" == "200" ]]
[[ "$(json_value repos.0.repo_id < "$tmp_root/response.txt")" == "$api_repo_id" ]]
[[ "$(status_code "$base_url/api/v1/repo" -H "$auth_header")" == "200" ]]
[[ "$(json_value repo_id < "$tmp_root/response.txt")" == "$api_repo_id" ]]
[[ "$(json_value default_branch < "$tmp_root/response.txt")" == "main" ]]
[[ "$(status_code "$base_url/api/v1/repo" \
	-X PATCH \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"default_branch":"main"}')" == "200" ]]
[[ "$(json_value id < "$tmp_root/response.txt")" == "$api_repo_id" ]]
[[ "$(json_value default_branch < "$tmp_root/response.txt")" == "main" ]]

[[ "$(status_code "$base_url/api/repos" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"id\":\"$inherit_repo_id\",\"defaultBranch\":\"develop\"}")" == "200" ]]
[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$inherit_repo_id\",\"scopes\":[\"repo:write\",\"git:read\",\"git:write\"],\"ttl\":3600}")" == "200" ]]
inherit_jwt="$(json_value token < "$tmp_root/response.txt")"
inherit_auth_header="Authorization: Bearer $inherit_jwt"
[[ "$(status_code "$base_url/api/repos/$inherit_repo_id/commits" \
	-X POST \
	-H "$inherit_auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"targetBranch":"develop","commitMessage":"develop source","files":[{"path":"docs/inherited.txt","content":"hello inherited develop"}],"author":{"name":"Codex","email":"codex@example.test"}}')" == "201" ]]
[[ "$(status_code "$base_url/api/repos" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"id\":\"$inherit_fork_repo_id\",\"base_repo\":{\"operation\":\"fork\",\"id\":\"$inherit_repo_id\"}}")" == "200" ]]
[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$inherit_fork_repo_id\",\"scopes\":[\"git:read\"],\"ttl\":3600}")" == "200" ]]
inherit_fork_jwt="$(json_value token < "$tmp_root/response.txt")"
[[ "$(status_code "$base_url/api/repos/$inherit_fork_repo_id" -H "Authorization: Bearer $inherit_fork_jwt")" == "200" ]]
[[ "$(json_value default_branch < "$tmp_root/response.txt")" == "develop" ]]
[[ "$(json_has_field defaultBranch < "$tmp_root/response.txt")" == "false" ]]
[[ "$(status_code "$base_url/api/repos/$inherit_fork_repo_id/file?path=docs/inherited.txt" -H "Authorization: Bearer $inherit_fork_jwt")" == "200" ]]
grep -q 'hello inherited develop' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"id\":\"$encoded_repo_id\",\"defaultBranch\":\"main\"}")" == "200" ]]
encoded_repo_path="${encoded_repo_id//\//%2F}"
[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$encoded_repo_id\",\"scopes\":[\"repo:write\",\"git:read\",\"git:write\"],\"ttl\":3600}")" == "200" ]]
encoded_jwt="$(json_value token < "$tmp_root/response.txt")"
encoded_auth_header="Authorization: Bearer $encoded_jwt"
[[ "$(status_code "$base_url/api/repos/$encoded_repo_path" -H "$encoded_auth_header")" == "200" ]]
[[ "$(json_value repo_id < "$tmp_root/response.txt")" == "$encoded_repo_id" ]]
[[ "$(status_code "$base_url/api/repos/$encoded_repo_path/commits" \
	-X POST \
	-H "$encoded_auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"commitMessage":"encoded repo path","files":[{"path":"docs/encoded.txt","content":"hello encoded repo"}],"author":{"name":"Codex","email":"codex@example.test"}}')" == "201" ]]
[[ "$(status_code "$base_url/api/repos/$encoded_repo_path/file?path=docs/encoded.txt" -H "$encoded_auth_header")" == "200" ]]
grep -q 'hello encoded repo' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"commitMessage":"api commit","files":[{"path":"docs/hello.txt","content":"hello api"}],"author":{"name":"Codex","email":"codex@example.test"}}')" == "201" ]]
commit_sha="$(json_value commitSha < "$tmp_root/response.txt")"
[[ "$commit_sha" =~ ^[0-9a-f]{40}$ ]]
for _ in $(seq 1 10); do
	if dc exec -T -e CAPTURE_FILE="$webhook_capture_file" app sh -lc 'test -s "$CAPTURE_FILE"'; then
		break
	fi
	sleep 1
done
dc exec -T -e CAPTURE_FILE="$webhook_capture_file" app sh -lc 'cat "$CAPTURE_FILE"' > "$tmp_root/webhook-capture.json"
dc exec -T -e CAPTURE_FILE="$webhook_capture_file" -e WEBHOOK_SECRET='happy-path-webhook-secret' -e EXPECTED_REPO="$api_repo_id" -e EXPECTED_AFTER="$commit_sha" app php -r '
	$capture = json_decode(file_get_contents(getenv("CAPTURE_FILE")), true, 512, JSON_THROW_ON_ERROR);
	$headers = array_change_key_case($capture["headers"] ?? array(), CASE_LOWER);
	$body = (string) ($capture["body"] ?? "");
	$payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
	$signature = (string) ($headers["x-php-git-server-signature"] ?? "");
	if (($capture["method"] ?? "") !== "POST") {
		fwrite(STDERR, "webhook method was not POST\n");
		exit(1);
	}
	if (($headers["x-php-git-server-event"] ?? "") !== "push") {
		fwrite(STDERR, "webhook event header was not push\n");
		exit(1);
	}
	if (($headers["user-agent"] ?? "") !== "PHP-Git-Server-Webhook/1.0") {
		fwrite(STDERR, "webhook user agent mismatch\n");
		exit(1);
	}
	if (!preg_match("/^t=(\d+),sha256=([0-9a-f]{64})$/", $signature, $matches)) {
		fwrite(STDERR, "webhook signature header format mismatch\n");
		exit(1);
	}
	$expected = hash_hmac("sha256", $matches[1] . "." . $body, (string) getenv("WEBHOOK_SECRET"));
	if (!hash_equals($expected, $matches[2])) {
		fwrite(STDERR, "webhook signature mismatch\n");
		exit(1);
	}
	if (($payload["repository"]["id"] ?? "") !== getenv("EXPECTED_REPO") || ($payload["after"] ?? "") !== getenv("EXPECTED_AFTER")) {
		fwrite(STDERR, "webhook payload did not describe the pushed commit\n");
		exit(1);
	}
'

[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$http_fork_repo_id\",\"scopes\":[\"repo:write\",\"git:read\",\"git:write\"],\"ttl\":3600}")" == "200" ]]
http_fork_jwt="$(json_value token < "$tmp_root/response.txt")"
http_fork_auth_header="Authorization: Bearer $http_fork_jwt"
legacy_provider="$(printf 'code.%s' 'storage')"
source_owner="${api_repo_id%%/*}"
source_name="${api_repo_id#*/}"
[[ "$(status_code "$base_url/api/repos" \
	-X POST \
	-H "$http_fork_auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"default_branch\":\"main\",\"base_repo\":{\"provider\":\"$legacy_provider\",\"owner\":\"$source_owner\",\"name\":\"$source_name\",\"default_branch\":\"main\",\"operation\":\"fork\",\"ref\":\"main\"}}")" == "200" ]]
[[ "$(json_value repo_id < "$tmp_root/response.txt")" == "$http_fork_repo_id" ]]
[[ "$(status_code "$base_url/api/repos/$http_fork_repo_id/file?path=docs/hello.txt" -H "$http_fork_auth_header")" == "200" ]]
grep -q 'hello api' "$tmp_root/response.txt"
[[ "$(status_code "$base_url/api/repos/$http_fork_repo_id" -X DELETE -H "$http_fork_auth_header")" == "200" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"targetBranch":"main","commitMessage":"blocked by request policy","files":[{"path":"blocked-request-policy.txt","content":"no"}],"author":{"name":"Codex","email":"codex@example.test"},"refPolicies":[{"pattern":"main","ops":["no-push"]}]}')" == "403" ]]
grep -q 'ref policy rejected push' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"targetBranch":"main","commitMessage":"blocked by unsigned policy","files":[{"path":"blocked-unsigned-policy.txt","content":"no"}],"author":{"name":"Codex","email":"codex@example.test"},"refPolicies":[{"pattern":"main","ops":["verify-sig"]}]}')" == "403" ]]
grep -q 'signature verification failed' "$tmp_root/response.txt"

file_header_branch="file-header-parity"
[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$api_repo_id\",\"scopes\":[\"git:read\",\"git:write\"],\"ttl\":3600,\"refPolicies\":[{\"pattern\":\"$file_header_branch\",\"ops\":[\"no-push\"]}]}")" == "200" ]]
branch_policy_auth_header="Authorization: Bearer $(json_value token < "$tmp_root/response.txt")"
[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches/create" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"base_ref":"main"}')" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "request body does not match API contract: body.target_branch is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches/create" \
	-X POST \
	-H "$branch_policy_auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"target_branch\":\"$file_header_branch\",\"base_ref\":\"main\"}")" == "403" ]]
grep -q 'ref policy rejected push' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches/create" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"target_branch\":\"$file_header_branch\",\"base_ref\":\"main\"}")" == "200" ]]
[[ "$(json_value target_branch < "$tmp_root/response.txt")" == "$file_header_branch" ]]
[[ "$(json_value commit_sha < "$tmp_root/response.txt")" == "$commit_sha" ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"targetBranch\":\"$file_header_branch\",\"commitMessage\":\"file header branch tip\",\"files\":[{\"path\":\"docs/header-only.txt\",\"content\":\"new branch tip\"}],\"author\":{\"name\":\"Codex\",\"email\":\"codex@example.test\"}}")" == "201" ]]
file_header_head_sha="$(json_value commitSha < "$tmp_root/response.txt")"
[[ "$file_header_head_sha" =~ ^[0-9a-f]{40}$ ]]
[[ "$file_header_head_sha" != "$commit_sha" ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches/create" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"target_branch\":\"preferred-base-branch\",\"preferred_base\":\"$file_header_branch\"}")" == "200" ]]
[[ "$(json_value target_branch < "$tmp_root/response.txt")" == "preferred-base-branch" ]]
[[ "$(json_value commit_sha < "$tmp_root/response.txt")" == "$file_header_head_sha" ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches/create" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"target_branch\":\"preferred-base-branch\",\"base_ref\":\"main\"}")" == "409" ]]
grep -q 'branch already exists' "$tmp_root/response.txt"
[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches/create" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"target_branch\":\"preferred-base-branch\",\"base_ref\":\"main\",\"force\":true}")" == "200" ]]
[[ "$(json_value target_branch < "$tmp_root/response.txt")" == "preferred-base-branch" ]]
[[ "$(json_value commit_sha < "$tmp_root/response.txt")" == "$commit_sha" ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/commit?sha=preferred-base-branch" -H "$auth_header")" == "200" ]]
[[ "$(json_value commit.sha < "$tmp_root/response.txt")" == "$commit_sha" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches/create" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"target_branch":"api-reset","base_ref":"main"}')" == "200" ]]
[[ "$(json_value target_branch < "$tmp_root/response.txt")" == "api-reset" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches?limit=1" -H "$auth_header")" == "200" ]]
[[ "$(json_value has_more < "$tmp_root/response.txt")" == "true" ]]
branch_first_name="$(json_value branches.0.name < "$tmp_root/response.txt")"
branch_first_cursor="$(json_value branches.0.cursor < "$tmp_root/response.txt")"
branch_next_cursor="$(json_value next_cursor < "$tmp_root/response.txt")"
[[ "$branch_first_cursor" =~ ^b_[0-9a-f]{12}$ ]]
[[ "$branch_next_cursor" == "$branch_first_cursor" ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches?limit=1&cursor=$branch_next_cursor" -H "$auth_header")" == "200" ]]
branch_second_name="$(json_value branches.0.name < "$tmp_root/response.txt")"
branch_second_cursor="$(json_value branches.0.cursor < "$tmp_root/response.txt")"
[[ "$branch_second_cursor" =~ ^b_[0-9a-f]{12}$ ]]
[[ "$branch_second_name" != "$branch_first_name" ]]

restore_body="$(printf '{"metadata":{"sha":"%s","target_branch":"api-reset","commit_message":"api restore commit"}}\n' "$commit_sha")"
[[ "$(status_code "$base_url/api/repos/$api_repo_id/restore-commit" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/x-ndjson' \
	--data-binary "$restore_body")" == "201" ]]
[[ "$(json_value result.branch < "$tmp_root/response.txt")" == "api-reset" ]]
[[ "$(json_value commit.commit_sha < "$tmp_root/response.txt")" =~ ^[0-9a-f]{40}$ ]]
[[ "$(json_has_field commitSha < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/reset-commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"sha\":\"$commit_sha\",\"target_branch\":\"api-reset\"}")" == "200" ]]
[[ "$(json_value result.branch < "$tmp_root/response.txt")" == "api-reset" ]]
[[ "$(json_value result.new_sha < "$tmp_root/response.txt")" == "$commit_sha" ]]
[[ "$(json_value commit.commit_sha < "$tmp_root/response.txt")" == "$commit_sha" ]]
[[ "$(json_has_field commitSha < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/v1/repos/file?path=docs/hello.txt" -H "$auth_header")" == "200" ]]
grep -q 'hello api' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/v1/repos/branches/create" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"target_branch":"legacy-v1","base_ref":"main"}')" == "200" ]]
[[ "$(json_value target_branch < "$tmp_root/response.txt")" == "legacy-v1" ]]
[[ "$(json_value commit_sha < "$tmp_root/response.txt")" == "$commit_sha" ]]

[[ "$(status_code "$base_url/api/v1/repos/grep" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"rev":"main","query":{"pattern":"hello","case_sensitive":true},"pagination":{"limit":10}}')" == "200" ]]
[[ "$(json_value matches.0.path < "$tmp_root/response.txt")" == "docs/hello.txt" ]]
[[ "$(json_value matches.0.lines.0.text < "$tmp_root/response.txt")" == "hello api" ]]

[[ "$(status_code "$base_url/api/v1/repos/tags" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"name\":\"legacy-v1\",\"target\":\"$commit_sha\"}")" == "200" ]]
[[ "$(json_value name < "$tmp_root/response.txt")" == "legacy-v1" ]]
[[ "$(json_value sha < "$tmp_root/response.txt")" == "$commit_sha" ]]

[[ "$(status_code "$base_url/api/v1/repos/tags" -H "$auth_header")" == "200" ]]
grep -q 'legacy-v1' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/v1/repos/tags" \
	-X DELETE \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"name":"legacy-v1"}')" == "200" ]]
[[ "$(json_value name < "$tmp_root/response.txt")" == "legacy-v1" ]]
[[ "$(json_value message < "$tmp_root/response.txt")" == "tag deleted" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/tags" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"name\":\"fork-snapshot\",\"target\":\"$commit_sha\"}")" == "200" ]]
[[ "$(json_value name < "$tmp_root/response.txt")" == "fork-snapshot" ]]
[[ "$(json_value sha < "$tmp_root/response.txt")" == "$commit_sha" ]]
[[ "$(json_value message < "$tmp_root/response.txt")" == "tag created" ]]
[[ "$(status_code "$base_url/api/repos" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"id\":\"$tag_fork_repo_id\",\"defaultBranch\":\"main\",\"base_repo\":{\"operation\":\"fork\",\"id\":\"$api_repo_id\",\"ref\":\"fork-snapshot\"}}")" == "200" ]]
[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$tag_fork_repo_id\",\"scopes\":[\"git:read\"],\"ttl\":3600}")" == "200" ]]
tag_fork_jwt="$(json_value token < "$tmp_root/response.txt")"
[[ "$(status_code "$base_url/api/repos/$tag_fork_repo_id/file?path=docs/hello.txt" -H "Authorization: Bearer $tag_fork_jwt")" == "200" ]]
grep -q 'hello api' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"id\":\"$upstream_repo_id\",\"defaultBranch\":\"main\"}")" == "200" ]]
[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$upstream_repo_id\",\"scopes\":[\"git:read\",\"git:write\"],\"ttl\":3600}")" == "200" ]]
upstream_jwt="$(json_value token < "$tmp_root/response.txt")"
upstream_internal_url="http://auth:$key@127.0.0.1/$upstream_repo_id"
[[ "$(status_code "$base_url/api/repos" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"id\":\"$mirror_repo_id\",\"defaultBranch\":\"main\",\"base_repo\":{\"url\":\"$upstream_internal_url\",\"default_branch\":\"main\",\"pushOnWrite\":true}}")" == "200" ]]
if grep -q "$key" "$tmp_root/response.txt"; then
	echo "repo metadata exposed upstream credentials" >&2
	exit 1
fi
[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$mirror_repo_id\",\"scopes\":[\"repo:write\",\"git:read\",\"git:write\"],\"ttl\":3600}")" == "200" ]]
mirror_jwt="$(json_value token < "$tmp_root/response.txt")"
mirror_auth_header="Authorization: Bearer $mirror_jwt"
[[ "$(status_code "$base_url/api/repos/$mirror_repo_id/commits" \
	-X POST \
	-H "$mirror_auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"targetBranch":"main","commitMessage":"mirror write-through","files":[{"path":"docs/mirrored.txt","content":"hello upstream mirror"}],"author":{"name":"Codex","email":"codex@example.test"}}')" == "201" ]]
[[ "$(json_value upstreamPush.status < "$tmp_root/response.txt")" == "pushed" ]]
[[ "$(status_code "$base_url/api/repos/$upstream_repo_id/file?path=docs/mirrored.txt" -H "Authorization: Bearer $upstream_jwt")" == "200" ]]
grep -q 'hello upstream mirror' "$tmp_root/response.txt"
[[ "$(status_code "$base_url/api/repos/$mirror_repo_id" -H "$mirror_auth_header")" == "200" ]]
[[ "$(json_has_field upstreamPush < "$tmp_root/response.txt")" == "false" ]]
mirror_client="$tmp_root/mirror-client"
GIT_TERMINAL_PROMPT=0 git clone "${base_url/http:\/\//http:\/\/t:$mirror_jwt@}/$mirror_repo_id.git" "$mirror_client" >/dev/null
cd "$mirror_client"
git config user.email codex@example.test
git config user.name Codex
printf 'hello upstream from git\n' > docs/git-mirrored.txt
git add docs/git-mirrored.txt
git commit -m 'mirror git write-through' >/dev/null
GIT_TERMINAL_PROMPT=0 git push origin HEAD:main >/dev/null
cd "$tmp_root"
git_forwarded="0"
for _ in $(seq 1 10); do
	if [[ "$(status_code "$base_url/api/repos/$upstream_repo_id/file?path=docs/git-mirrored.txt" -H "Authorization: Bearer $upstream_jwt")" == "200" ]] && grep -q 'hello upstream from git' "$tmp_root/response.txt"; then
		git_forwarded="1"
		break
	fi
	sleep 1
done
[[ "$git_forwarded" == "1" ]]
[[ "$(status_code "$base_url/api/repos/$mirror_repo_id" -H "$mirror_auth_header")" == "200" ]]
[[ "$(json_has_field upstreamPush < "$tmp_root/response.txt")" == "false" ]]
[[ "$(status_code "$base_url/api/repos/$mirror_repo_id/base" -X DELETE -H "$mirror_auth_header")" == "200" ]]
[[ "$(json_value message < "$tmp_root/response.txt")" == "repository detached" ]]

[[ "$(status_code "$base_url/api/repos" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"id\":\"$retry_repo_id\",\"defaultBranch\":\"main\",\"webhooks\":[{\"id\":\"retry-me\",\"url\":\"http://127.0.0.1:1/unreachable\",\"secret\":\"retry-secret\",\"events\":[\"push\"],\"retryDelay\":0,\"maxAttempts\":2,\"timeout\":0.2}]}")" == "200" ]]
[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$retry_repo_id\",\"scopes\":[\"repo:write\",\"git:read\",\"git:write\"],\"ttl\":3600}")" == "200" ]]
retry_jwt="$(json_value token < "$tmp_root/response.txt")"
retry_auth_header="Authorization: Bearer $retry_jwt"
[[ "$(status_code "$base_url/api/repos/$retry_repo_id/commits" \
	-X POST \
	-H "$retry_auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"commitMessage":"retry one","files":[{"path":"retry.txt","content":"one"}],"author":{"name":"Codex","email":"codex@example.test"}}')" == "201" ]]
[[ "$(status_code "$base_url/api/repos/$retry_repo_id" -H "$retry_auth_header")" == "200" ]]
[[ "$(json_has_field webhooks < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field webhookDeliveries < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field webhookRetries < "$tmp_root/response.txt")" == "false" ]]
[[ "$(repo_metadata_value "$retry_repo_id" webhook_deliveries.0.ok)" == "false" ]]
[[ "$(repo_metadata_value "$retry_repo_id" webhook_deliveries.0.attempt)" == "1" ]]
[[ "$(repo_metadata_value "$retry_repo_id" webhook_retries.0.webhookId)" == "retry-me" ]]
[[ "$(repo_metadata_value "$retry_repo_id" webhook_retries.0.attempt)" == "1" ]]
[[ "$(status_code "$base_url/api/repos/$retry_repo_id/commits" \
	-X POST \
	-H "$retry_auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"commitMessage":"retry two","files":[{"path":"retry.txt","content":"two"}],"author":{"name":"Codex","email":"codex@example.test"}}')" == "201" ]]
[[ "$(status_code "$base_url/api/repos/$retry_repo_id" -H "$retry_auth_header")" == "200" ]]
[[ "$(repo_metadata_value "$retry_repo_id" webhook_deliveries.0.attempt)" == "1" ]]
[[ "$(repo_metadata_value "$retry_repo_id" webhook_deliveries.1.attempt)" == "2" ]]
[[ "$(repo_metadata_value "$retry_repo_id" webhook_deliveries.1.webhookId)" == "retry-me" ]]
[[ "$(repo_metadata_value "$retry_repo_id" webhook_retries.0.webhookId)" == "retry-me" ]]
[[ "$(repo_metadata_value "$retry_repo_id" webhook_retries.0.attempt)" == "1" ]]
if grep -q 'retry-secret' "$tmp_root/response.txt"; then
	echo "repo metadata exposed retry webhook secret" >&2
	exit 1
fi

[[ "$(status_code "$base_url/api/repos/$api_repo_id" -H "$auth_header")" == "200" ]]
[[ "$(json_has_field webhooks < "$tmp_root/response.txt")" == "false" ]]
[[ "$(repo_metadata_value "$api_repo_id" webhooks.0.id)" == "capture" ]]
if grep -q 'happy-path-webhook-secret' "$tmp_root/response.txt"; then
	echo "repo metadata exposed webhook secret" >&2
	exit 1
fi
[[ "$(repo_metadata_value "$api_repo_id" webhook_deliveries.0.event)" == "push" ]]
[[ "$(repo_metadata_value "$api_repo_id" webhook_deliveries.0.statusCode)" == "204" ]]
[[ "$(repo_metadata_value "$api_repo_id" webhook_deliveries.0.ok)" == "true" ]]
dc exec -T -e CAPTURE_DIR="$webhook_capture_dir" app sh -lc 'if [ -f "$CAPTURE_DIR/pid" ]; then kill "$(cat "$CAPTURE_DIR/pid")" 2>/dev/null || true; fi; rm -rf "$CAPTURE_DIR"'

cd "$push_repo"
git remote add import "${base_url/http:\/\//http:\/\/auth:$key@}/$api_repo_id+import.git"
GIT_TERMINAL_PROMPT=0 git push import HEAD:refs/heads/imported-cli >/dev/null
cd "$tmp_root"
[[ "$(status_code "$base_url/api/repos/$api_repo_id" -H "$auth_header")" == "200" ]]
[[ "$(json_has_field importArchival < "$tmp_root/response.txt")" == "false" ]]
[[ "$(repo_metadata_value "$api_repo_id" import_archival.status)" == "queued" ]]
[[ "$(repo_metadata_value "$api_repo_id" import_archival.ref)" == "refs/heads/imported-cli" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"commitMessage":"blame base","files":[{"path":"docs/blame.txt","content":"line one\nline two"}],"author":{"name":"Alpha Author","email":"alpha@example.test"}}')" == "201" ]]
blame_base_sha="$(json_value commitSha < "$tmp_root/response.txt")"
[[ "$blame_base_sha" =~ ^[0-9a-f]{40}$ ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"commitMessage":"blame update","files":[{"path":"docs/blame.txt","content":"line one\nline two changed\nline three"}],"author":{"name":"Beta Author","email":"beta@example.test"}}')" == "201" ]]
blame_update_sha="$(json_value commitSha < "$tmp_root/response.txt")"
[[ "$blame_update_sha" =~ ^[0-9a-f]{40}$ ]]

bulk_payload="$tmp_root/bulk-files.json"
{
	printf '{"commitMessage":"bulk file pagination","files":['
	first=1
	for index in $(seq -w 1 105); do
		if [[ "$first" == "1" ]]; then
			first=0
		else
			printf ','
		fi
		printf '{"path":"docs/bulk-%s.txt","content":"bulk %s"}' "$index" "$index"
	done
	printf '],"author":{"name":"Codex","email":"codex@example.test"}}'
} > "$bulk_payload"
[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	--data-binary "@$bulk_payload")" == "201" ]]
bulk_commit_sha="$(json_value commitSha < "$tmp_root/response.txt")"
[[ "$bulk_commit_sha" =~ ^[0-9a-f]{40}$ ]]

[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$api_repo_id\",\"scopes\":[\"git:read\",\"git:write\"],\"ttl\":3600,\"refPolicies\":[{\"pattern\":\"main\",\"ops\":[\"no-push\"]}]}")" == "200" ]]
protected_api_jwt="$(json_value token < "$tmp_root/response.txt")"
[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "Authorization: Bearer $protected_api_jwt" \
	-H 'Content-Type: application/json' \
	-d '{"targetBranch":"main","commitMessage":"blocked rest commit","files":[{"path":"blocked.txt","content":"no"}],"author":{"name":"Codex","email":"codex@example.test"}}')" == "403" ]]
grep -q 'ref policy rejected push' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"id\":\"$fork_repo_id\",\"defaultBranch\":\"main\",\"base_repo\":{\"operation\":\"fork\",\"id\":\"$api_repo_id\",\"ref\":\"main\"},\"webhooks\":[{\"id\":\"sync-health\",\"url\":\"http://127.0.0.1/health\",\"secret\":\"happy-path-webhook-secret\",\"events\":[\"repo.sync.*\"]}]}")" == "200" ]]

[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$fork_repo_id\",\"scopes\":[\"repo:write\",\"git:read\",\"git:write\"],\"ttl\":3600}")" == "200" ]]
fork_jwt="$(json_value token < "$tmp_root/response.txt")"
fork_auth_header="Authorization: Bearer $fork_jwt"
[[ "$(status_code "$base_url/api/repos/$fork_repo_id/file?path=docs/hello.txt" -H "$fork_auth_header")" == "200" ]]
grep -q 'hello api' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" -H "$auth_header")" == "200" ]]
grep -q "$commit_sha" "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/file" -H "$auth_header")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "file path is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/file?path=docs/hello.txt" -H "$auth_header")" == "200" ]]
grep -q 'hello api' "$tmp_root/response.txt"

file_url="$base_url/api/repos/$api_repo_id/file?path=docs/hello.txt&ref=$file_header_branch"

curl -sS -H "$auth_header" "$file_url" -o "$tmp_root/file-stream.txt"
grep -q 'hello api' "$tmp_root/file-stream.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/file" -I -H "$auth_header")" == "400" ]]

[[ "$(status_code "$file_url" -I -H "$auth_header")" == "200" ]]
grep -qi 'etag:' "$tmp_root/response.txt"
grep -qi 'x-blob-sha:' "$tmp_root/response.txt"
grep -qi 'x-last-commit-sha:' "$tmp_root/response.txt"
file_etag="$(awk 'tolower($0) ~ /^etag:/ { sub(/\r$/, ""); sub(/^[^:]+:[[:space:]]*/, ""); print; exit }' "$tmp_root/response.txt")"
file_last_modified="$(awk 'tolower($0) ~ /^last-modified:/ { sub(/\r$/, ""); sub(/^[^:]+:[[:space:]]*/, ""); print; exit }' "$tmp_root/response.txt")"
file_blob_sha="$(awk 'tolower($0) ~ /^x-blob-sha:/ { sub(/\r$/, ""); sub(/^[^:]+:[[:space:]]*/, ""); print; exit }' "$tmp_root/response.txt")"
file_last_commit_sha="$(awk 'tolower($0) ~ /^x-last-commit-sha:/ { sub(/\r$/, ""); sub(/^[^:]+:[[:space:]]*/, ""); print; exit }' "$tmp_root/response.txt")"
[[ -n "$file_etag" ]]
[[ -n "$file_last_modified" ]]
[[ -n "$file_blob_sha" ]]
file_etag_sha="${file_etag#\"}"
file_etag_sha="${file_etag_sha%\"}"
[[ "$file_blob_sha" == "$file_etag_sha" ]]
[[ "$file_last_commit_sha" == "$commit_sha" ]]

file_headers="$tmp_root/file-headers.txt"

[[ "$(status_code "$file_url" -D "$file_headers" -H "$auth_header" -H "If-None-Match: $file_etag")" == "304" ]]
[[ ! -s "$tmp_root/response.txt" ]]
grep -qi "x-blob-sha: $file_blob_sha" "$file_headers"
grep -qi "x-last-commit-sha: $commit_sha" "$file_headers"

[[ "$(status_code "$file_url" -D "$file_headers" -H "$auth_header" -H "If-Modified-Since: $file_last_modified")" == "304" ]]
[[ ! -s "$tmp_root/response.txt" ]]
grep -qi "x-blob-sha: $file_blob_sha" "$file_headers"
grep -qi "x-last-commit-sha: $commit_sha" "$file_headers"

[[ "$(status_code "$file_url" -H "$auth_header" -H "If-Match: $file_etag")" == "200" ]]
grep -q 'hello api' "$tmp_root/response.txt"

[[ "$(status_code "$file_url" -H "$auth_header" -H 'If-Match: "not-current"')" == "412" ]]
grep -q 'precondition failed' "$tmp_root/response.txt"

[[ "$(status_code "$file_url" -H "$auth_header" -H 'If-Unmodified-Since: Sat, 01 Jan 2000 00:00:00 GMT')" == "412" ]]
grep -q 'precondition failed' "$tmp_root/response.txt"

[[ "$(status_code "$file_url" -H "$auth_header" -H 'Range: bytes=0-4')" == "206" ]]
[[ "$(cat "$tmp_root/response.txt")" == "hello" ]]

[[ "$(status_code "$file_url" -H "$auth_header" -H 'Range: bytes=0-4' -H "If-Range: $file_etag")" == "206" ]]
[[ "$(cat "$tmp_root/response.txt")" == "hello" ]]

[[ "$(status_code "$file_url" -H "$auth_header" -H 'Range: bytes=0-4' -H 'If-Range: "not-current"')" == "200" ]]
grep -q 'hello api' "$tmp_root/response.txt"

[[ "$(status_code "$file_url" -H "$auth_header" -H 'Range: bytes=999-1000')" == "416" ]]
grep -q 'range not satisfiable' "$tmp_root/response.txt"

[[ "$(status_code "$file_url" -I -H "$auth_header" -H 'Range: bytes=0-4')" == "206" ]]
grep -qi 'content-range: bytes 0-4/' "$tmp_root/response.txt"
grep -qi "x-blob-sha: $file_blob_sha" "$tmp_root/response.txt"
grep -qi "x-last-commit-sha: $commit_sha" "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/files?path=docs" -H "$auth_header")" == "200" ]]
[[ "$(json_value ref < "$tmp_root/response.txt")" == "main" ]]
[[ "$(json_entry_value entries docs/hello.txt type < "$tmp_root/response.txt")" == "blob" ]]
[[ "$(json_array_contains paths docs/hello.txt < "$tmp_root/response.txt")" == "true" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/files?path=docs&limit=101" -H "$auth_header")" == "200" ]]
[[ "$(json_array_length entries < "$tmp_root/response.txt")" == "101" ]]
[[ "$(json_value has_more < "$tmp_root/response.txt")" == "true" ]]
[[ "$(json_value next_cursor < "$tmp_root/response.txt")" == "101" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/files?path=docs&limit=0" -H "$auth_header")" == "200" ]]
[[ "$(json_array_length entries < "$tmp_root/response.txt")" == "0" ]]
[[ "$(json_value has_more < "$tmp_root/response.txt")" == "true" ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/files?path=docs&limit=5001" -H "$auth_header")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "limit is above maximum 5000" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/files/metadata?path=docs" -H "$auth_header")" == "200" ]]
[[ "$(json_value ref < "$tmp_root/response.txt")" == "main" ]]
[[ "$(json_entry_value files docs/hello.txt last_commit_sha < "$tmp_root/response.txt")" == "$commit_sha" ]]
[[ "$(json_entry_value files docs/hello.txt size < "$tmp_root/response.txt")" == "9" ]]
[[ "$(json_entry_has_field files docs/hello.txt commit < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_entry_value files docs/blame.txt last_commit_sha < "$tmp_root/response.txt")" == "$blame_update_sha" ]]
[[ -n "$(json_value commits.$commit_sha.message < "$tmp_root/response.txt")" ]]
[[ "$(json_value commits.$blame_update_sha.message < "$tmp_root/response.txt")" == "blame update" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/files/metadata?path=docs&limit=101" -H "$auth_header")" == "200" ]]
[[ "$(json_array_length files < "$tmp_root/response.txt")" == "101" ]]
[[ "$(json_value has_more < "$tmp_root/response.txt")" == "true" ]]
[[ "$(json_value next_cursor < "$tmp_root/response.txt")" == "101" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/files/metadata?path=docs&limit=0" -H "$auth_header")" == "200" ]]
[[ "$(json_array_length files < "$tmp_root/response.txt")" == "0" ]]
[[ "$(json_value has_more < "$tmp_root/response.txt")" == "true" ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/files/metadata?path=docs&limit=1001" -H "$auth_header")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "limit is above maximum 1000" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/grep" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"query":{"pattern":"hello"}}')" == "400" ]]
[[ "$(json_value status < "$tmp_root/response.txt")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "request body does not match API contract: body.rev is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/grep" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"rev":"main","query":{}}')" == "400" ]]
[[ "$(json_value status < "$tmp_root/response.txt")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "request body does not match API contract: body.query.pattern is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/grep" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"rev":"main","query":{"pattern":"hello","case_sensitive":true},"context":{"before":0,"after":0},"paths":["docs"],"file_filters":{"include_globs":["docs/**"],"extension_filters":[".txt"]},"pagination":{"limit":10}}')" == "200" ]]
[[ "$(json_value query.pattern < "$tmp_root/response.txt")" == "hello" ]]
[[ "$(json_value query.case_sensitive < "$tmp_root/response.txt")" == "true" ]]
[[ "$(json_value repo.ref < "$tmp_root/response.txt")" == "main" ]]
[[ "$(json_value repo.commit < "$tmp_root/response.txt")" =~ ^[0-9a-f]{40}$ ]]
[[ "$(json_value matches.0.path < "$tmp_root/response.txt")" == "docs/hello.txt" ]]
[[ "$(json_value matches.0.lines.0.line_number < "$tmp_root/response.txt")" == "1" ]]
[[ "$(json_value matches.0.lines.0.text < "$tmp_root/response.txt")" == "hello api" ]]
[[ "$(json_value matches.0.lines.0.type < "$tmp_root/response.txt")" == "match" ]]
[[ "$(json_has_field next_cursor < "$tmp_root/response.txt")" == "true" ]]
[[ "$(json_value has_more < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field items < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field nextCursor < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field hasMore < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field matches.0 line < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field matches.0 match < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches/create" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"target_branch":"feature","base_ref":"main"}')" == "200" ]]
[[ "$(json_value message < "$tmp_root/response.txt")" == "branch created" ]]
[[ "$(json_value target_branch < "$tmp_root/response.txt")" == "feature" ]]
[[ "$(json_value target_is_ephemeral < "$tmp_root/response.txt")" == "false" ]]
feature_branch_sha="$(json_value commit_sha < "$tmp_root/response.txt")"
[[ "$feature_branch_sha" =~ ^[0-9a-f]{40}$ ]]
[[ "$(json_has_field name < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field sha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field ref < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches/create" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"target_branch":"delete-me","base_ref":"main"}')" == "200" ]]
[[ "$(json_value message < "$tmp_root/response.txt")" == "branch created" ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches" \
	-X DELETE \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"ephemeral":false}')" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "request body does not match API contract: body.name is required" ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches" \
	-X DELETE \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"name":"delete-me","ephemeral":false}')" == "200" ]]
[[ "$(json_value name < "$tmp_root/response.txt")" == "delete-me" ]]
[[ "$(json_value ephemeral < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_value message < "$tmp_root/response.txt")" == "branch deleted" ]]
[[ "$(json_has_field deleted < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field target_branch < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field target_is_ephemeral < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"targetBranch":"refs/heads/policy-blocked-rest","target_is_ephemeral":true,"baseBranch":"main","commitMessage":"blocked ephemeral api policy","files":[{"path":"docs/blocked-ephemeral.txt","content":"no"}],"author":{"name":"Codex","email":"codex@example.test"},"refPolicies":[{"pattern":"refs/namespaces/ephemeral/*","ops":["no-push"]}]}')" == "403" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "ref policy rejected push" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"targetBranch":"refs/heads/scratch-qualified","target_is_ephemeral":true,"baseBranch":"main","commitMessage":"qualified ephemeral api commit","files":[{"path":"docs/ephemeral-qualified.txt","content":"hello qualified ephemeral"}],"author":{"name":"Codex","email":"codex@example.test"}}')" == "201" ]]
qualified_ephemeral_commit_sha="$(json_value commitSha < "$tmp_root/response.txt")"
[[ "$qualified_ephemeral_commit_sha" =~ ^[0-9a-f]{40}$ ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/file?path=docs/ephemeral-qualified.txt&ref=scratch-qualified&ephemeral=true" -H "$auth_header")" == "200" ]]
grep -q 'hello qualified ephemeral' "$tmp_root/response.txt"
[[ "$(status_code "$base_url/api/repos/$api_repo_id/file?path=docs/ephemeral-qualified.txt&ref=scratch-qualified" -H "$auth_header")" == "404" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "ref not found" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"targetBranch":"scratch","target_is_ephemeral":true,"baseBranch":"main","commitMessage":"ephemeral api commit","files":[{"path":"docs/ephemeral.txt","content":"hello ephemeral"}],"author":{"name":"Codex","email":"codex@example.test"}}')" == "201" ]]
ephemeral_commit_sha="$(json_value commitSha < "$tmp_root/response.txt")"
[[ "$ephemeral_commit_sha" =~ ^[0-9a-f]{40}$ ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/file?path=docs/ephemeral.txt&ref=scratch&ephemeral=true" -H "$auth_header")" == "200" ]]
grep -q 'hello ephemeral' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches?ephemeral=true" -H "$auth_header")" == "200" ]]
grep -q 'scratch' "$tmp_root/response.txt"
[[ "$(json_value branches.0.head_sha < "$tmp_root/response.txt")" =~ ^[0-9a-f]{40}$ ]]
[[ -n "$(json_value branches.0.cursor < "$tmp_root/response.txt")" ]]
[[ -n "$(json_value branches.0.created_at < "$tmp_root/response.txt")" ]]
[[ "$(json_path_has_field branches.0 sha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field branches.0 ref < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field branches.0 target_is_ephemeral < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field items < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field next_cursor < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field nextCursor < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field hasMore < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches" -H "$auth_header")" == "200" ]]
if grep -q 'scratch' "$tmp_root/response.txt"; then
	echo "REST ephemeral branch leaked into default branch list" >&2
	exit 1
fi
[[ "$(json_value branches.0.head_sha < "$tmp_root/response.txt")" =~ ^[0-9a-f]{40}$ ]]
[[ -n "$(json_value branches.0.cursor < "$tmp_root/response.txt")" ]]
[[ -n "$(json_value branches.0.created_at < "$tmp_root/response.txt")" ]]
[[ "$(json_path_has_field branches.0 sha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field branches.0 ref < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field branches.0 target_is_ephemeral < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field items < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field next_cursor < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field nextCursor < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field hasMore < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/promote-ephemeral-branch" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"source_branch":"scratch","target_branch":"scratch-promoted"}')" == "200" ]]
grep -q 'scratch-promoted' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/file?path=docs/ephemeral.txt&ref=scratch-promoted" -H "$auth_header")" == "200" ]]
grep -q 'hello ephemeral' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches" -H "$auth_header")" == "200" ]]
grep -q 'feature' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commit" -H "$auth_header")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "commit sha is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commit?sha=$commit_sha" -H "$auth_header")" == "200" ]]
[[ "$(json_value commit.sha < "$tmp_root/response.txt")" == "$commit_sha" ]]
[[ "$(json_path_has_field commit commit_sha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_value commit.author_name < "$tmp_root/response.txt")" == "Codex" ]]
[[ "$(json_value commit.author_email < "$tmp_root/response.txt")" == "codex@example.test" ]]
[[ -n "$(json_value commit.date < "$tmp_root/response.txt")" ]]
[[ "$(json_path_has_field commit signature < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field commit payload < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field sha < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/diff" -H "$auth_header")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "diff sha is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/diff?sha=$commit_sha" -H "$auth_header")" == "200" ]]
[[ "$(json_value sha < "$tmp_root/response.txt")" == "$commit_sha" ]]
[[ "$(json_value stats.files < "$tmp_root/response.txt")" == "1" ]]
[[ "$(json_value stats.additions < "$tmp_root/response.txt")" == "1" ]]
[[ "$(json_value files.0.path < "$tmp_root/response.txt")" == "docs/hello.txt" ]]
[[ "$(json_value files.0.state < "$tmp_root/response.txt")" == "A" ]]
json_value files.0.raw < "$tmp_root/response.txt" | grep -q 'diff --git a/docs/hello.txt b/docs/hello.txt'
[[ "$(json_value filtered_files < "$tmp_root/response.txt")" == "[]" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches/diff" -H "$auth_header")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "branch query parameter is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches/diff?branch=main&base=feature" -H "$auth_header")" == "200" ]]
[[ "$(json_value branch < "$tmp_root/response.txt")" == "main" ]]
[[ "$(json_value base < "$tmp_root/response.txt")" == "feature" ]]
[[ "$(json_value stats.files < "$tmp_root/response.txt")" == "0" ]]
[[ "$(json_value filtered_files < "$tmp_root/response.txt")" == "[]" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"targetBranch":"feature","commitMessage":"feature merge source","files":[{"path":"docs/merged.txt","content":"hello merge"}],"author":{"name":"Codex","email":"codex@example.test"}}')" == "201" ]]
merge_source_sha="$(json_value commitSha < "$tmp_root/response.txt")"
[[ "$merge_source_sha" =~ ^[0-9a-f]{40}$ ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/merge" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"target_branch":"main","strategy":"merge"}')" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "request body does not match API contract: body.source_branch is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/merge" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"source_branch":"feature","strategy":"merge"}')" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "request body does not match API contract: body.target_branch is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/merge" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"source_branch":"feature","target_branch":"main"}')" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "request body does not match API contract: body.strategy is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/merge" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"source_branch":"feature","target_branch":"main","strategy":"merge","commit_message":"Merge feature"}')" == "200" ]]
merge_commit_sha="$(json_value commit_sha < "$tmp_root/response.txt")"
[[ "$merge_commit_sha" =~ ^[0-9a-f]{40}$ ]]
[[ "$(json_value result < "$tmp_root/response.txt")" == "fast_forward" ]]
[[ "$(json_value tree_sha < "$tmp_root/response.txt")" =~ ^[0-9a-f]{40}$ ]]
[[ "$(json_value merge_base_sha < "$tmp_root/response.txt")" == "$feature_branch_sha" ]]
[[ "$(json_value source.branch < "$tmp_root/response.txt")" == "feature" ]]
[[ "$(json_value source.ephemeral < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_value source.sha < "$tmp_root/response.txt")" == "$merge_source_sha" ]]
[[ "$(json_value target.branch < "$tmp_root/response.txt")" == "main" ]]
[[ "$(json_value target.ephemeral < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_value target.old_sha < "$tmp_root/response.txt")" == "$feature_branch_sha" ]]
[[ "$(json_value target.new_sha < "$tmp_root/response.txt")" == "$merge_commit_sha" ]]
[[ "$(json_value promoted_commits < "$tmp_root/response.txt")" == "1" ]]
[[ "$(json_has_field commitSha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field conflicts < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field target previous_sha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field target sha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/file?path=docs/merged.txt" -H "$auth_header")" == "200" ]]
grep -q 'hello merge' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches/create" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"target_branch":"ff-only-target","base_ref":"main"}')" == "200" ]]
[[ "$(json_value commit_sha < "$tmp_root/response.txt")" == "$merge_commit_sha" ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/branches/create" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"target_branch":"ff-only-source","base_ref":"main"}')" == "200" ]]
[[ "$(json_value commit_sha < "$tmp_root/response.txt")" == "$merge_commit_sha" ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"targetBranch":"ff-only-target","commitMessage":"target divergence","files":[{"path":"docs/ff-target.txt","content":"target side"}],"author":{"name":"Codex","email":"codex@example.test"}}')" == "201" ]]
ff_only_target_sha="$(json_value commitSha < "$tmp_root/response.txt")"
[[ "$ff_only_target_sha" =~ ^[0-9a-f]{40}$ ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"targetBranch":"ff-only-source","commitMessage":"source divergence","files":[{"path":"docs/ff-source.txt","content":"source side"}],"author":{"name":"Codex","email":"codex@example.test"}}')" == "201" ]]
ff_only_source_sha="$(json_value commitSha < "$tmp_root/response.txt")"
[[ "$ff_only_source_sha" =~ ^[0-9a-f]{40}$ ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/merge" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"source_branch":"ff-only-source","target_branch":"ff-only-target","strategy":"ff_only"}')" == "409" ]]
grep -q 'merge is not a fast-forward' "$tmp_root/response.txt"
[[ "$(status_code "$base_url/api/repos/$api_repo_id/merge" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"source_branch":"ff-only-source","target_branch":"ff-only-target","strategy":"ff_only","squash":true}')" == "400" ]]
grep -q 'squash is incompatible with ff_only strategy' "$tmp_root/response.txt"
[[ "$(status_code "$base_url/api/repos/$api_repo_id/merge" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"source_branch":"ff-only-source","target_branch":"ff-only-target","strategy":"ff_prefer","commit_message":"Merge divergent ff-prefer"}')" == "200" ]]
ff_prefer_merge_sha="$(json_value commit_sha < "$tmp_root/response.txt")"
[[ "$ff_prefer_merge_sha" =~ ^[0-9a-f]{40}$ ]]
[[ "$ff_prefer_merge_sha" != "$ff_only_source_sha" ]]
[[ "$(json_value result < "$tmp_root/response.txt")" == "merge_commit" ]]
[[ "$(json_value merge_base_sha < "$tmp_root/response.txt")" == "$merge_commit_sha" ]]
[[ "$(json_value source.sha < "$tmp_root/response.txt")" == "$ff_only_source_sha" ]]
[[ "$(json_value target.old_sha < "$tmp_root/response.txt")" == "$ff_only_target_sha" ]]
[[ "$(json_value target.new_sha < "$tmp_root/response.txt")" == "$ff_prefer_merge_sha" ]]
[[ "$(json_value promoted_commits < "$tmp_root/response.txt")" == "1" ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/file?path=docs/ff-source.txt&ref=ff-only-target" -H "$auth_header")" == "200" ]]
grep -q 'source side' "$tmp_root/response.txt"
[[ "$(status_code "$base_url/api/repos/$api_repo_id/file?path=docs/ff-target.txt&ref=ff-only-target" -H "$auth_header")" == "200" ]]
grep -q 'target side' "$tmp_root/response.txt"

blob_data="$(printf 'packed api' | base64 | tr -d '\n')"
pack_body="$(printf '%s\n%s\n' \
	'{"metadata":{"target_branch":"main","commit_message":"pack commit","author":{"name":"Codex","email":"codex@example.test"},"files":[{"path":"docs/packed.txt","operation":"upsert","content_id":"blob-1"}]}}' \
	"{\"blob_chunk\":{\"content_id\":\"blob-1\",\"data\":\"$blob_data\",\"eof\":true}}")"
[[ "$(status_code "$base_url/api/repos/$api_repo_id/commit-pack" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/x-ndjson' \
	--data-binary "$pack_body")" == "201" ]]
pack_commit_sha="$(json_value commit.commit_sha < "$tmp_root/response.txt")"
[[ "$pack_commit_sha" =~ ^[0-9a-f]{40}$ ]]
[[ "$(json_value commit.target_branch < "$tmp_root/response.txt")" == "main" ]]
[[ "$(json_value commit.blob_count < "$tmp_root/response.txt")" == "1" ]]
[[ "$(json_value commit.pack_bytes < "$tmp_root/response.txt")" == "10" ]]
[[ "$(json_value commit.tree_sha < "$tmp_root/response.txt")" =~ ^[0-9a-f]{40}$ ]]
[[ "$(json_value result.branch < "$tmp_root/response.txt")" == "main" ]]
[[ "$(json_value result.old_sha < "$tmp_root/response.txt")" == "$merge_commit_sha" ]]
[[ "$(json_value result.new_sha < "$tmp_root/response.txt")" == "$pack_commit_sha" ]]
[[ "$(json_value result.success < "$tmp_root/response.txt")" == "true" ]]
[[ "$(json_value result.status < "$tmp_root/response.txt")" == "ok" ]]
[[ "$(json_has_field commitSha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field targetBranch < "$tmp_root/response.txt")" == "false" ]]
curl -sS -H "$auth_header" "$base_url/api/repos/$api_repo_id/file?path=docs/packed.txt" -o "$tmp_root/packed.txt"
grep -q 'packed api' "$tmp_root/packed.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"commitMessage":"multi path diff commit","files":[{"path":"docs/filter-a.txt","content":"filter a"},{"path":"docs/filter-b.txt","content":"filter b"},{"path":"docs/filter-c.txt","content":"filter c"}],"author":{"name":"Codex","email":"codex@example.test"}}')" == "201" ]]
multi_path_diff_sha="$(json_value commitSha < "$tmp_root/response.txt")"
[[ "$multi_path_diff_sha" =~ ^[0-9a-f]{40}$ ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commits?path=docs/filter-a.txt" -H "$auth_header")" == "200" ]]
grep -q "$multi_path_diff_sha" "$tmp_root/response.txt"
if grep -q "$commit_sha" "$tmp_root/response.txt"; then
	echo "path-filtered commit history included an unrelated commit" >&2
	exit 1
fi

[[ "$(status_code "$base_url/api/repos/$api_repo_id/diff?sha=$multi_path_diff_sha&path=docs/filter-a.txt&path=docs/filter-b.txt" -H "$auth_header")" == "200" ]]
[[ "$(json_value stats.files < "$tmp_root/response.txt")" == "2" ]]
[[ "$(json_value files.0.path < "$tmp_root/response.txt")" == "docs/filter-a.txt" ]]
[[ "$(json_value files.1.path < "$tmp_root/response.txt")" == "docs/filter-b.txt" ]]
[[ "$(json_value files.0.state < "$tmp_root/response.txt")" == "A" ]]
if grep -q 'filter-c.txt' "$tmp_root/response.txt"; then
	echo "repeated diff path filter included an unrequested file" >&2
	exit 1
fi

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
diff_commit_sha="$(json_value commit.commit_sha < "$tmp_root/response.txt")"
[[ "$diff_commit_sha" =~ ^[0-9a-f]{40}$ ]]
[[ "$(json_value commit.target_branch < "$tmp_root/response.txt")" == "main" ]]
[[ "$(json_value commit.blob_count < "$tmp_root/response.txt")" == "1" ]]
[[ "$(json_value commit.pack_bytes < "$tmp_root/response.txt")" == "${#diff_payload}" ]]
[[ "$(json_value commit.tree_sha < "$tmp_root/response.txt")" =~ ^[0-9a-f]{40}$ ]]
[[ "$(json_value result.branch < "$tmp_root/response.txt")" == "main" ]]
[[ "$(json_value result.old_sha < "$tmp_root/response.txt")" == "$multi_path_diff_sha" ]]
[[ "$(json_value result.new_sha < "$tmp_root/response.txt")" == "$diff_commit_sha" ]]
[[ "$(json_value result.success < "$tmp_root/response.txt")" == "true" ]]
[[ "$(json_value result.status < "$tmp_root/response.txt")" == "ok" ]]
[[ "$(json_has_field commitSha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field targetBranch < "$tmp_root/response.txt")" == "false" ]]
curl -sS -H "$auth_header" "$base_url/api/repos/$api_repo_id/file?path=docs/diffed.txt" -o "$tmp_root/diffed.txt"
grep -q 'hello diff' "$tmp_root/diffed.txt"

[[ "$(status_code "$base_url/api/repos/$fork_repo_id/pull-upstream" \
	-X POST \
	-H "$fork_auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"ref":"main"}')" == "202" ]]
[[ "$(json_value message < "$tmp_root/response.txt")" == "Repository sync initiated successfully" ]]

[[ "$(status_code "$base_url/api/repos/$fork_repo_id" -H "$fork_auth_header")" == "200" ]]
[[ "$(json_has_field webhookDeliveries < "$tmp_root/response.txt")" == "false" ]]
[[ "$(repo_metadata_value "$fork_repo_id" webhook_deliveries.0.event)" == "repo.sync.succeeded" ]]
[[ "$(repo_metadata_value "$fork_repo_id" webhook_deliveries.0.statusCode)" == "200" ]]
[[ "$(repo_metadata_value "$fork_repo_id" webhook_deliveries.1.event)" == "repo.sync.started" ]]
[[ "$(repo_metadata_value "$fork_repo_id" webhook_deliveries.1.statusCode)" == "200" ]]

[[ "$(status_code "$base_url/api/repos/$fork_repo_id/file?path=docs/diffed.txt" -H "$fork_auth_header")" == "200" ]]
grep -q 'hello diff' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/blame" -H "$auth_header")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "blame path is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/blame?path=docs/blame.txt" -H "$auth_header")" == "200" ]]
[[ "$(json_value commit_sha < "$tmp_root/response.txt")" == "$diff_commit_sha" ]]
[[ "$(json_value lines.0.commit_sha < "$tmp_root/response.txt")" == "$blame_base_sha" ]]
[[ "$(json_value lines.0.author_name < "$tmp_root/response.txt")" == "Alpha Author" ]]
[[ "$(json_value lines.0.summary < "$tmp_root/response.txt")" == "blame base" ]]
[[ "$(json_value lines.1.commit_sha < "$tmp_root/response.txt")" == "$blame_update_sha" ]]
[[ "$(json_value lines.1.author_name < "$tmp_root/response.txt")" == "Beta Author" ]]
[[ "$(json_value lines.1.summary < "$tmp_root/response.txt")" == "blame update" ]]
[[ "$(json_value lines.2.line_number < "$tmp_root/response.txt")" == "3" ]]
[[ "$(json_has_field commitSha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field lines.0 commitSha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field lines.0 lineNumber < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field lines.0 originalLineNumber < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field lines.0 originalPath < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field lines.0 authorName < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field lines.0 authorEmail < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field lines.0 authorTime < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field lines.0 committerName < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field lines.0 committerEmail < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field lines.0 committerTime < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field lines.0 previousCommitSha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field lines.0 rawAuthorTime < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field lines.0 rawCommitterTime < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/blame?path=docs/blame.txt&range=2,%2B2" -H "$auth_header")" == "200" ]]
[[ "$(json_value lines.0.line_number < "$tmp_root/response.txt")" == "2" ]]
[[ "$(json_value lines.1.line_number < "$tmp_root/response.txt")" == "3" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/archive" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"include_globs":["docs/**"],"archive":{"prefix":"snapshot/"}}')" == "400" ]]
[[ "$(json_value status < "$tmp_root/response.txt")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "request body does not match API contract: body.ref is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/archive" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"ref\":\"$diff_commit_sha\",\"include_globs\":[\"docs/**\"],\"archive\":{\"prefix\":\"snapshot/\"}}")" == "200" ]]
tar -tzf "$tmp_root/response.txt" | grep -q 'snapshot/docs/diffed.txt'

archive_headers="$tmp_root/archive-headers.txt"
curl -sS -D "$archive_headers" -H "$auth_header" "$base_url/api/repos/$api_repo_id/archive" \
	-H 'Content-Type: application/json' \
	-X POST \
	-d "{\"ref\":\"$diff_commit_sha\",\"include_globs\":[\"docs/**\"],\"max_blob_size\":9,\"archive\":{\"prefix\":\"limited/\"}}" \
	-o "$tmp_root/archive-limited.tar.gz"
grep -qi '^Cache-Control: no-store' "$archive_headers"
grep -qi "Content-Disposition: attachment; filename=\"${api_repo_id//\//-}-${diff_commit_sha:0:12}.tar.gz\"" "$archive_headers"
tar -tzf "$tmp_root/archive-limited.tar.gz" | grep -q 'limited/docs/hello.txt'
if tar -tzf "$tmp_root/archive-limited.tar.gz" | grep -q 'limited/docs/diffed.txt'; then
	echo "archive max_blob_size included an oversized diff blob" >&2
	exit 1
fi
if tar -tzf "$tmp_root/archive-limited.tar.gz" | grep -q 'limited/docs/packed.txt'; then
	echo "archive max_blob_size included an oversized blob" >&2
	exit 1
fi

dc exec -T \
	-e PHP_GIT_SERVER_SDK_BASE="$sdk_base_url" \
	-e PHP_GIT_SERVER_SDK_REPO="$api_repo_id" \
	-e PHP_GIT_SERVER_SDK_FORK="$fork_repo_id" \
	-e PHP_GIT_SERVER_SDK_ENCODED_REPO="$encoded_repo_id" \
	-e PHP_GIT_SERVER_SDK_CREATE_REPO="$sdk_create_repo_id" \
	-e PHP_GIT_SERVER_SDK_FORK_CREATE_REPO="$sdk_fork_repo_id" \
	-e PHP_GIT_SERVER_SDK_BASE_COMMIT="$commit_sha" \
	-e PHP_GIT_SERVER_SDK_BLAME_COMMIT="$blame_update_sha" \
	-e PHP_GIT_SERVER_SDK_PATH_COMMIT="$multi_path_diff_sha" \
	app php <<'PHP'
<?php
require 'vendor/autoload.php';

use PhpGitServer\Config;
use WordPress\PhpGitServer\Client;

$assert = static function ( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, $message . PHP_EOL );
		exit( 1 );
	}
};

$config = Config::fromEnvironment();
$client = new Client(
	array(
		'name'    => 'php-git-server',
		'key'     => (string) file_get_contents( $config->jwtPrivateKeyFile ),
		'baseUrl' => getenv( 'PHP_GIT_SERVER_SDK_BASE' ),
	)
);
$client_methods = array( 'generateJwt', 'createRepo', 'findOne', 'listRepos', 'updateRepo', 'deleteRepo', 'createGitCredential', 'updateGitCredential', 'deleteGitCredential', 'remoteUrl' );
foreach ( $client_methods as $method ) {
	$assert( method_exists( $client, $method ), 'SDK client missing documented method ' . $method );
}
$sdk_created = $client->createRepo(
	array(
		'id'            => getenv( 'PHP_GIT_SERVER_SDK_CREATE_REPO' ),
		'defaultBranch' => 'develop',
		'ttl'           => 3600,
	)
);
$assert( $sdk_created->id === getenv( 'PHP_GIT_SERVER_SDK_CREATE_REPO' ), 'SDK createRepo did not preserve custom repository ID' );
$assert( $sdk_created->defaultBranch === 'develop', 'SDK createRepo did not preserve custom default branch' );
$sdk_created_lookup = $client->findOne( array( 'id' => getenv( 'PHP_GIT_SERVER_SDK_CREATE_REPO' ) ) );
$assert( null !== $sdk_created_lookup && $sdk_created_lookup->defaultBranch === 'develop', 'SDK findOne did not read createRepo repository' );
$sdk_created->deleteRepo();
$webhook_secret = 'happy-path-webhook-secret';
$webhook_now = 1700000000;
$webhook_payload = json_encode(
	array(
		'repository' => array(
			'id'  => getenv( 'PHP_GIT_SERVER_SDK_REPO' ),
			'url' => getenv( 'PHP_GIT_SERVER_SDK_REPO' ),
		),
		'ref'       => 'refs/heads/main',
		'before'    => str_repeat( '0', 40 ),
		'after'     => str_repeat( '1', 40 ),
		'pushed_at' => '2026-06-13T00:00:00Z',
	)
);
$webhook_signature = hash_hmac( 'sha256', $webhook_now . '.' . $webhook_payload, $webhook_secret );
$webhook_headers = array(
	'X-PHP-Git-Server-Event'     => 'push',
	'X-PHP-Git-Server-Signature' => 't=' . $webhook_now . ',sha256=' . $webhook_signature,
);
$webhook = Client::validateWebhook( $webhook_payload, $webhook_headers, $webhook_secret, array( 'now' => $webhook_now ) );
$assert( ( $webhook['valid'] ?? false ) === true, 'SDK webhook validation rejected a valid payload' );
$assert( ( $webhook['eventType'] ?? '' ) === 'push', 'SDK webhook validation did not expose event type' );
$assert( ( $webhook['payload']['ref'] ?? '' ) === 'refs/heads/main', 'SDK webhook validation did not decode payload' );
$legacy_webhook_headers = array(
	'X-Pierre-Event'     => 'push',
	'X-Pierre-Signature' => $webhook_headers['X-PHP-Git-Server-Signature'],
);
$legacy_webhook = Client::validateWebhook( $webhook_payload, $legacy_webhook_headers, $webhook_secret, array( 'now' => $webhook_now ) );
$assert( ( $legacy_webhook['valid'] ?? false ) === true, 'SDK webhook validation rejected legacy header aliases' );
$signature_only = Client::validateWebhookSignature( $webhook_payload, $webhook_headers['X-PHP-Git-Server-Signature'], $webhook_secret, array( 'now' => $webhook_now ) );
$assert( ( $signature_only['valid'] ?? false ) === true, 'SDK webhook signature-only validation failed' );
$parsed_signature = Client::parseSignatureHeader( $webhook_headers['X-PHP-Git-Server-Signature'] );
$assert( ( $parsed_signature['timestamp'] ?? 0 ) === $webhook_now, 'SDK webhook signature parser returned wrong timestamp' );
$expired = Client::validateWebhookSignature( $webhook_payload, $webhook_headers['X-PHP-Git-Server-Signature'], $webhook_secret, array( 'now' => $webhook_now + 301 ) );
$assert( ( $expired['valid'] ?? true ) === false && str_contains( $expired['error'] ?? '', 'too old' ), 'SDK webhook validation did not reject an old timestamp' );
$bad_signature = Client::validateWebhookSignature( $webhook_payload, 't=' . $webhook_now . ',sha256=' . str_repeat( '0', 64 ), $webhook_secret, array( 'now' => $webhook_now ) );
$assert( ( $bad_signature['valid'] ?? true ) === false && ( $bad_signature['error'] ?? '' ) === 'Invalid signature', 'SDK webhook validation did not reject a bad signature' );
$bad_json_payload = '{';
$bad_json_headers = array(
	'X-PHP-Git-Server-Event'     => 'push',
	'X-PHP-Git-Server-Signature' => 't=' . $webhook_now . ',sha256=' . hash_hmac( 'sha256', $webhook_now . '.' . $bad_json_payload, $webhook_secret ),
);
$bad_json = Client::validateWebhook( $bad_json_payload, $bad_json_headers, $webhook_secret, array( 'now' => $webhook_now ) );
$assert( ( $bad_json['valid'] ?? true ) === false && ( $bad_json['error'] ?? '' ) === 'Invalid JSON payload', 'SDK webhook validation did not reject invalid JSON' );
$missing_signature = Client::validateWebhook( $webhook_payload, array( 'X-PHP-Git-Server-Event' => 'push' ), $webhook_secret, array( 'now' => $webhook_now ) );
$assert( ( $missing_signature['valid'] ?? true ) === false && str_contains( $missing_signature['error'] ?? '', 'Missing' ), 'SDK webhook validation did not reject a missing signature' );

$repo = $client->findOne( array( 'id' => getenv( 'PHP_GIT_SERVER_SDK_REPO' ) ) );
$assert( null !== $repo, 'SDK findOne did not return repository' );
$repository_methods = array(
	'getRemoteURL',
	'getImportRemoteURL',
	'getEphemeralRemoteURL',
	'updateRepo',
	'deleteRepo',
	'unsetBaseRepo',
	'createCommit',
	'createCommitFromFiles',
	'createCommitFromDiff',
	'createCommitFromPack',
	'listBranches',
	'createBranch',
	'deleteBranch',
	'promoteEphemeralBranch',
	'getBranchDiff',
	'listCommits',
	'getCommit',
	'getCommitDiff',
	'restoreCommit',
	'resetCommits',
	'listFiles',
	'listFilesWithMetadata',
	'getFile',
	'getFileStream',
	'headFile',
	'getArchiveStream',
	'getBlame',
	'createTag',
	'listTags',
	'deleteTag',
	'getNote',
	'createNote',
	'appendNote',
	'deleteNote',
	'createGitCredential',
	'updateGitCredential',
	'deleteGitCredential',
	'pullUpstream',
);
foreach ( $repository_methods as $method ) {
	$assert( method_exists( $repo, $method ), 'SDK repository missing documented method ' . $method );
}
$builder = $repo->createCommit(
	array(
		'commitMessage' => 'sdk builder alias commit',
		'author'        => array( 'name' => 'Codex', 'email' => 'codex@example.test' ),
	)
);
$assert( method_exists( $builder, 'addFileFromString' ), 'SDK commit builder missing documented addFileFromString method' );
$assert( method_exists( $builder, 'deleteFile' ), 'SDK commit builder missing documented deleteFile method' );
$builder_commit = $builder->addFileFromString( 'docs/sdk-builder.txt', 'hello sdk builder' )->send();
$assert( preg_match( '/^[0-9a-f]{40}$/', $builder_commit['commitSha'] ?? '' ) === 1, 'SDK builder alias commit did not return a SHA' );
$assert( ( $repo->getFile( 'docs/sdk-builder.txt' )['content'] ?? '' ) === 'hello sdk builder', 'SDK builder alias file read failed' );
$listed_repos = $client->listRepos( array( 'q' => getenv( 'PHP_GIT_SERVER_SDK_REPO' ) ) );
$assert( ! empty( $listed_repos['repos'] ?? array() ), 'SDK listRepos returned no matching repositories' );
$sdk_fork = $client->createRepo(
	array(
		'id'            => getenv( 'PHP_GIT_SERVER_SDK_FORK_CREATE_REPO' ),
		'defaultBranch' => 'main',
		'baseRepo'      => array(
			'id'  => getenv( 'PHP_GIT_SERVER_SDK_REPO' ),
			'ref' => 'main',
		),
	)
);
$assert( $sdk_fork->id === getenv( 'PHP_GIT_SERVER_SDK_FORK_CREATE_REPO' ), 'SDK createRepo fork did not preserve target repository ID' );
$assert( ( $sdk_fork->getFile( 'docs/hello.txt' )['content'] ?? '' ) === 'hello api', 'SDK createRepo fork did not copy source repository content' );
$sdk_fork->deleteRepo();
$assert( str_contains( $repo->get_import_remote_url(), '+import.git' ), 'SDK import URL missing namespace suffix' );
$assert( str_contains( $repo->get_ephemeral_remote_url(), '+ephemeral.git' ), 'SDK ephemeral URL missing namespace suffix' );
$assert( str_contains( $repo->getRemoteURL( array( 'refPolicies' => array( array( 'pattern' => 'main', 'ops' => array( 'no-push' ) ) ) ) ), '.git' ), 'SDK remote URL was not generated' );

$top_level_credential = $client->createGitCredential(
	array(
		'repoId'   => getenv( 'PHP_GIT_SERVER_SDK_REPO' ),
		'username' => 'git',
		'password' => 'sdk-top-level-secret',
	)
);
$assert( preg_match( '/^ggc_[0-9a-f]{16}$/', $top_level_credential['id'] ?? '' ) === 1, 'SDK top-level createGitCredential returned wrong ID shape' );
$assert( ! empty( $top_level_credential['createdAt'] ?? '' ), 'SDK top-level createGitCredential omitted createdAt alias' );
$top_level_updated = $client->updateGitCredential(
	array(
		'repoId'   => getenv( 'PHP_GIT_SERVER_SDK_REPO' ),
		'id'       => $top_level_credential['id'],
		'username' => 'git',
		'password' => 'sdk-top-level-rotated-secret',
	)
);
$assert( ( $top_level_updated['id'] ?? '' ) === $top_level_credential['id'], 'SDK top-level updateGitCredential returned wrong ID' );
$client->deleteGitCredential( array( 'repoId' => getenv( 'PHP_GIT_SERVER_SDK_REPO' ), 'id' => $top_level_credential['id'] ) );

$repo_credential = $repo->createGitCredential(
	array(
		'username' => 'git',
		'password' => 'sdk-repo-secret',
	)
);
$assert( preg_match( '/^ggc_[0-9a-f]{16}$/', $repo_credential['id'] ?? '' ) === 1, 'SDK repository createGitCredential returned wrong ID shape' );
$repo_credential_update = $repo->updateGitCredential(
	$repo_credential['id'],
	array(
		'username' => 'git',
		'password' => 'sdk-repo-rotated-secret',
	)
);
$assert( ( $repo_credential_update['id'] ?? '' ) === $repo_credential['id'], 'SDK repository updateGitCredential returned wrong ID' );
$repo->deleteGitCredential( $repo_credential['id'] );

$encoded_repo = $client->findOne( array( 'id' => getenv( 'PHP_GIT_SERVER_SDK_ENCODED_REPO' ) ) );
$assert( null !== $encoded_repo, 'SDK findOne did not URL-encode slashful repository IDs' );
$encoded_commit = $encoded_repo->create_commit_from_files(
	array(
		'commitMessage' => 'sdk encoded repo commit',
		'author'        => array( 'name' => 'Codex', 'email' => 'codex@example.test' ),
		'files'         => array( array( 'path' => 'docs/sdk-encoded.txt', 'content' => 'hello encoded sdk repo' ) ),
	)
);
$assert( preg_match( '/^[0-9a-f]{40}$/', $encoded_commit['commitSha'] ?? '' ) === 1, 'SDK encoded repo commit did not return a SHA' );
$assert( ( $encoded_repo->get_file( 'docs/sdk-encoded.txt' )['content'] ?? '' ) === 'hello encoded sdk repo', 'SDK encoded repo file read failed' );
$assert( str_contains( $encoded_repo->get_remote_url(), getenv( 'PHP_GIT_SERVER_SDK_ENCODED_REPO' ) . '.git' ), 'SDK Git remote URL should preserve slashful repository paths' );

$file = $repo->get_file( 'docs/hello.txt' );
$assert( ( $file['content'] ?? '' ) === 'hello api', 'SDK JSON file read failed' );
$assert( $repo->get_file_stream( 'docs/hello.txt' ) === 'hello api', 'SDK raw file read failed' );
$head = $repo->head_file( 'docs/hello.txt' );
$assert( (int) ( $head['status_code'] ?? 0 ) === 200, 'SDK head_file returned wrong status' );
$assert( ( $head['etag'] ?? '' ) !== '', 'SDK head_file omitted ETag header' );
$assert( ( $head['content_type'] ?? '' ) === 'text/plain; charset=utf-8', 'SDK head_file returned wrong content type' );
$assert( ( $head['last_modified'] ?? '' ) !== '', 'SDK head_file omitted Last-Modified header' );
$assert( ( $head['accept_ranges'] ?? '' ) === 'bytes', 'SDK head_file omitted Accept-Ranges header' );
$metadata = $repo->list_files_with_metadata( array( 'path' => 'docs' ) );
$metadata_files = $metadata['files'] ?? $metadata['items'] ?? array();
$metadata_by_path = array_column( $metadata_files, null, 'path' );
$hello_metadata = $metadata_by_path['docs/hello.txt'] ?? array();
$blame_metadata = $metadata_by_path['docs/blame.txt'] ?? array();
$assert( ! empty( $hello_metadata ), 'SDK metadata listing did not include docs/hello.txt' );
$assert( ( $hello_metadata['last_commit_sha'] ?? '' ) === getenv( 'PHP_GIT_SERVER_SDK_BASE_COMMIT' ), 'SDK metadata listing returned the wrong last commit for docs/hello.txt' );
$assert( ! array_key_exists( 'commit', $hello_metadata ), 'SDK metadata listing embedded per-file commit metadata' );
$assert( ( $blame_metadata['last_commit_sha'] ?? '' ) === getenv( 'PHP_GIT_SERVER_SDK_BLAME_COMMIT' ), 'SDK metadata listing returned the wrong last commit for docs/blame.txt' );
$assert( ( $metadata['commits'][ getenv( 'PHP_GIT_SERVER_SDK_BLAME_COMMIT' ) ]['message'] ?? '' ) === 'blame update', 'SDK metadata listing omitted commit metadata map entry' );
$path_commits = $repo->list_commits( array( 'path' => 'docs/filter-a.txt' ) );
$path_commit_shas = array_column( $path_commits['commits'] ?? array(), 'sha' );
$assert( in_array( getenv( 'PHP_GIT_SERVER_SDK_PATH_COMMIT' ), $path_commit_shas, true ), 'SDK path-filtered history omitted the matching commit' );
$assert( ! in_array( getenv( 'PHP_GIT_SERVER_SDK_BASE_COMMIT' ), $path_commit_shas, true ), 'SDK path-filtered history included an unrelated commit' );
$commit = $repo->get_commit( getenv( 'PHP_GIT_SERVER_SDK_BASE_COMMIT' ) );
$assert( ( $commit['sha'] ?? '' ) === getenv( 'PHP_GIT_SERVER_SDK_BASE_COMMIT' ), 'SDK get_commit returned the wrong SHA' );
$assert( ( $commit['author_name'] ?? '' ) === 'Codex', 'SDK get_commit omitted author metadata' );
$assert( ! array_key_exists( 'payload', $commit ), 'SDK get_commit exposed payload for unsigned commit' );
$assert( ! array_key_exists( 'signature', $commit ), 'SDK get_commit exposed signature for unsigned commit' );
$blame = $repo->get_blame( array( 'path' => 'docs/blame.txt', 'range' => '2,+1' ) );
$assert( ( $blame['lines'][0]['author_name'] ?? '' ) === 'Beta Author', 'SDK blame did not return historical author' );
$grep = $repo->grep( 'hello' );
$assert( ( $grep['query']['pattern'] ?? '' ) === 'hello', 'SDK grep returned the wrong query pattern' );
$assert( ( $grep['repo']['ref'] ?? '' ) === 'main', 'SDK grep did not use the default rev' );
$assert(
	(bool) array_filter(
		$grep['matches'] ?? array(),
		static fn ( $entry ) => ( $entry['path'] ?? '' ) === 'docs/hello.txt'
	),
	'SDK grep did not return docs/hello.txt'
);
$archive = $repo->get_archive_stream( array( 'include_globs' => array( 'docs/**' ) ) );
$assert( strlen( $archive ) > 10 && substr( $archive, 0, 2 ) === "\x1f\x8b", 'SDK archive stream was not gzip data' );

$pack_result = $repo->create_commit_from_pack(
	array(
		'targetBranch'  => 'main',
		'commitMessage' => 'sdk pack commit',
		'author'        => array( 'name' => 'Codex', 'email' => 'codex@example.test' ),
		'files'         => array( array( 'path' => 'docs/sdk-packed.txt', 'content' => 'hello sdk pack' ) ),
	)
);
$sdk_pack_sha = $pack_result['commit']['commit_sha'] ?? '';
$assert( preg_match( '/^[0-9a-f]{40}$/', $sdk_pack_sha ) === 1, 'SDK pack commit did not return a SHA' );
$assert( ( $pack_result['commit']['blob_count'] ?? 0 ) === 1, 'SDK pack commit returned the wrong blob count' );
$assert( ( $repo->get_file( 'docs/sdk-packed.txt' )['content'] ?? '' ) === 'hello sdk pack', 'SDK pack commit file read failed' );

$diff = "diff --git a/docs/sdk-diff.txt b/docs/sdk-diff.txt\n"
	. "new file mode 100644\n"
	. "--- /dev/null\n"
	. "+++ b/docs/sdk-diff.txt\n"
	. "@@ -0,0 +1 @@\n"
	. "+hello sdk diff\n";
$diff_result = $repo->create_commit_from_diff(
	array(
		'targetBranch'  => 'main',
		'commitMessage' => 'sdk diff commit',
		'author'        => array( 'name' => 'Codex', 'email' => 'codex@example.test' ),
		'diff'          => $diff,
	)
);
$sdk_diff_sha = $diff_result['commit']['commit_sha'] ?? '';
$assert( preg_match( '/^[0-9a-f]{40}$/', $sdk_diff_sha ) === 1, 'SDK diff commit did not return a SHA' );
$assert( ( $diff_result['result']['new_sha'] ?? '' ) === $sdk_diff_sha, 'SDK diff commit returned the wrong branch update SHA' );
$assert( ! isset( $diff_result['commitSha'] ), 'SDK diff commit returned deprecated flat SHA field' );
$commit_diff = $repo->get_commit_diff( $sdk_diff_sha );
$assert(
	(bool) array_filter(
		$commit_diff['files'] ?? array(),
		static fn ( $entry ) => ( $entry['path'] ?? '' ) === 'docs/sdk-diff.txt'
	),
	'SDK commit diff did not include docs/sdk-diff.txt'
);
$assert( (int) ( $commit_diff['stats']['files'] ?? 0 ) === 1, 'SDK commit diff did not include stats' );
$assert( ( $commit_diff['files'][0]['state'] ?? '' ) === 'A', 'SDK commit diff returned the wrong file state' );
$assert( str_contains( $commit_diff['files'][0]['raw'] ?? '', 'diff --git a/docs/sdk-diff.txt b/docs/sdk-diff.txt' ), 'SDK commit diff omitted raw diff content' );
$branch_diff = $repo->get_branch_diff( 'main', 'feature' );
$assert( ! empty( $branch_diff['files'] ?? array() ), 'SDK branch diff returned no files' );
$assert( isset( $branch_diff['stats']['files'] ), 'SDK branch diff did not include stats' );
$repo->create_branch( array( 'targetBranch' => 'sdk-merge-source', 'baseRef' => 'main' ) );
$merge_source = $repo->create_commit_from_files(
	array(
		'targetBranch'  => 'sdk-merge-source',
		'commitMessage' => 'sdk merge source',
		'author'        => array( 'name' => 'Codex', 'email' => 'codex@example.test' ),
		'files'         => array( array( 'path' => 'docs/sdk-merged.txt', 'content' => 'hello sdk merge' ) ),
	)
);
$merged = $repo->merge( array( 'sourceBranch' => 'sdk-merge-source', 'targetBranch' => 'main' ) );
$assert( ( $merged['result'] ?? '' ) === 'fast_forward', 'SDK merge did not default to merge strategy' );
$assert( ( $merged['source']['branch'] ?? '' ) === 'sdk-merge-source', 'SDK merge returned wrong source branch' );
$assert( ( $merged['target']['branch'] ?? '' ) === 'main', 'SDK merge returned wrong target branch' );
$assert( ( $merged['target']['new_sha'] ?? '' ) === ( $merge_source['commitSha'] ?? '' ), 'SDK merge did not advance target to source SHA' );

$repo->create_branch( array( 'targetBranch' => 'sdk-restore', 'baseRef' => 'main' ) );
$restored = $repo->restore_commit(
	getenv( 'PHP_GIT_SERVER_SDK_BASE_COMMIT' ),
	'sdk-restore',
	array(
		'commitMessage' => 'sdk restore commit',
		'author'        => array( 'name' => 'Codex', 'email' => 'codex@example.test' ),
	)
);
$restored_files = $repo->list_files( array( 'ref' => 'sdk-restore', 'path' => 'docs' ) );
$assert(
	! (bool) array_filter(
		$restored_files['files'] ?? array(),
		static fn ( $entry ) => ( $entry['path'] ?? '' ) === 'docs/sdk-diff.txt'
	),
	'SDK restore did not roll the restore branch back to the older tree'
);
$assert( preg_match( '/^[0-9a-f]{40}$/', $restored['commit']['commit_sha'] ?? '' ) === 1, 'SDK restore commit did not return a SHA' );
$assert( ( $restored['result']['branch'] ?? '' ) === 'sdk-restore', 'SDK restore commit returned wrong branch' );
$assert( ( $restored['result']['new_sha'] ?? '' ) === ( $restored['commit']['commit_sha'] ?? '' ), 'SDK restore result did not point at restore commit' );
$assert( ! isset( $restored['commitSha'] ), 'SDK restore returned deprecated flat SHA field' );
$reset = $repo->reset_commits( $sdk_diff_sha, 'sdk-restore' );
$assert( ( $reset['commit']['commit_sha'] ?? '' ) === $sdk_diff_sha, 'SDK reset returned the wrong commit SHA' );
$assert( ( $reset['result']['new_sha'] ?? '' ) === $sdk_diff_sha, 'SDK reset returned the wrong branch update SHA' );
$assert( ! isset( $reset['commitSha'] ), 'SDK reset returned deprecated flat SHA field' );
$assert( ( $repo->get_file( 'docs/sdk-diff.txt', array( 'ref' => 'sdk-restore' ) )['content'] ?? '' ) === 'hello sdk diff', 'SDK reset branch did not expose the reset tree' );

$ephemeral = $repo->create_commit_from_files(
	array(
		'targetBranch'         => 'sdk-scratch',
		'target_is_ephemeral'  => true,
		'commitMessage'        => 'sdk ephemeral commit',
		'author'               => array( 'name' => 'Codex', 'email' => 'codex@example.test' ),
		'files'                => array( array( 'path' => 'docs/sdk-ephemeral.txt', 'content' => 'hello sdk ephemeral' ) ),
	)
);
$assert( preg_match( '/^[0-9a-f]{40}$/', $ephemeral['commitSha'] ?? '' ) === 1, 'SDK ephemeral commit did not return a SHA' );
$promoted = $repo->promote_ephemeral_branch( 'sdk-scratch', 'sdk-promoted' );
$assert( ( $promoted['targetBranch'] ?? $promoted['target_branch'] ?? '' ) === 'sdk-promoted', 'SDK ephemeral promotion returned wrong target' );
$assert( ( $repo->get_file( 'docs/sdk-ephemeral.txt', array( 'ref' => 'sdk-promoted' ) )['content'] ?? '' ) === 'hello sdk ephemeral', 'SDK promoted file read failed' );

$updated = $repo->update( array( 'default_branch' => 'main' ) );
$assert( ( $updated['default_branch'] ?? $updated['defaultBranch'] ?? '' ) === 'main', 'SDK repo update failed' );
$assert( ( $updated['url'] ?? '' ) === getenv( 'PHP_GIT_SERVER_SDK_REPO' ), 'SDK repo update did not expose repository URL' );
$fork = $client->find_one( array( 'id' => getenv( 'PHP_GIT_SERVER_SDK_FORK' ) ) );
$pulled = $fork->pull_upstream( array( 'ref' => 'main' ) );
$assert( ( $pulled['message'] ?? '' ) === 'Repository sync initiated successfully', 'SDK pull_upstream failed' );
PHP

[[ "$(status_code "$base_url/api/repos/$api_repo_id/tags" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"target\":\"$commit_sha\"}")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "request body does not match API contract: body.name is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/tags" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"name":"missing-target"}')" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "request body does not match API contract: body.target is required" ]]

[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$api_repo_id\",\"scopes\":[\"git:read\",\"git:write\"],\"ttl\":3600,\"refPolicies\":[{\"pattern\":\"refs/tags/blocked-by-policy\",\"ops\":[\"no-push\"]}]}")" == "200" ]]
tag_policy_auth_header="Authorization: Bearer $(json_value token < "$tmp_root/response.txt")"
[[ "$(status_code "$base_url/api/repos/$api_repo_id/tags" \
	-X POST \
	-H "$tag_policy_auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"name\":\"blocked-by-policy\",\"target\":\"$commit_sha\"}")" == "403" ]]
grep -q 'ref policy rejected push' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/tags" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"name\":\"v1\",\"target\":\"$commit_sha\"}")" == "200" ]]
[[ "$(json_value name < "$tmp_root/response.txt")" == "v1" ]]
[[ "$(json_value sha < "$tmp_root/response.txt")" == "$commit_sha" ]]
[[ "$(json_value message < "$tmp_root/response.txt")" == "tag created" ]]
[[ "$(json_has_field target < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field commit_sha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field commitSha < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/tags?limit=1" -H "$auth_header")" == "200" ]]
[[ "$(json_value has_more < "$tmp_root/response.txt")" == "true" ]]
tag_first_name="$(json_value tags.0.name < "$tmp_root/response.txt")"
tag_first_cursor="$(json_value tags.0.cursor < "$tmp_root/response.txt")"
tag_next_cursor="$(json_value next_cursor < "$tmp_root/response.txt")"
[[ "$tag_first_cursor" =~ ^t_[0-9a-f]{12}$ ]]
[[ "$tag_next_cursor" == "$tag_first_cursor" ]]
[[ "$(status_code "$base_url/api/repos/$api_repo_id/tags?limit=1&cursor=$tag_next_cursor" -H "$auth_header")" == "200" ]]
tag_second_name="$(json_value tags.0.name < "$tmp_root/response.txt")"
tag_second_cursor="$(json_value tags.0.cursor < "$tmp_root/response.txt")"
[[ "$tag_second_cursor" =~ ^t_[0-9a-f]{12}$ ]]
[[ "$tag_second_name" != "$tag_first_name" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/tags" -H "$auth_header")" == "200" ]]
grep -q 'v1' "$tmp_root/response.txt"
[[ -n "$(json_value tags.0.name < "$tmp_root/response.txt")" ]]
[[ "$(json_value tags.0.cursor < "$tmp_root/response.txt")" =~ ^t_[0-9a-f]{12}$ ]]
[[ "$(json_value tags.0.sha < "$tmp_root/response.txt")" =~ ^[0-9a-f]{40}$ ]]
[[ "$(json_has_field items < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field next_cursor < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field nextCursor < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field hasMore < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field tags.0 target < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field tags.0 commit_sha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field tags.0 commitSha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field tags.0 created_at < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field tags.0 createdAt < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/tags/v1" -X DELETE -H "$auth_header")" == "200" ]]
[[ "$(json_value name < "$tmp_root/response.txt")" == "v1" ]]
[[ "$(json_value message < "$tmp_root/response.txt")" == "tag deleted" ]]
[[ "$(json_has_field deleted < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field sha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field target < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/notes" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"note":"missing sha","action":"add"}')" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "request body does not match API contract: body.sha is required" ]]

[[ "$(status_code "$base_url/api/tokens/exchange" \
	-X POST \
	-H "Authorization: Bearer $key" \
	-H 'Content-Type: application/json' \
	-d "{\"repo\":\"$api_repo_id\",\"scopes\":[\"git:read\",\"git:write\"],\"ttl\":3600,\"refPolicies\":[{\"pattern\":\"refs/notes/*\",\"ops\":[\"no-push\"]}]}")" == "200" ]]
notes_policy_auth_header="Authorization: Bearer $(json_value token < "$tmp_root/response.txt")"
[[ "$(status_code "$base_url/api/repos/$api_repo_id/notes" \
	-X POST \
	-H "$notes_policy_auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"sha\":\"$commit_sha\",\"note\":\"blocked\",\"action\":\"add\"}")" == "403" ]]
grep -q 'ref policy rejected push' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/notes" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"sha\":\"$commit_sha\",\"note\":\"reviewed\",\"action\":\"add\"}")" == "201" ]]
[[ "$(json_value sha < "$tmp_root/response.txt")" == "$commit_sha" ]]
[[ "$(json_value target_ref < "$tmp_root/response.txt")" == "refs/notes/commits" ]]
[[ "$(json_value base_commit < "$tmp_root/response.txt")" == "0000000000000000000000000000000000000000" ]]
[[ "$(json_value result.success < "$tmp_root/response.txt")" == "true" ]]
[[ "$(json_value result.status < "$tmp_root/response.txt")" == "ok" ]]
notes_ref_sha="$(json_value new_ref_sha < "$tmp_root/response.txt")"
[[ "$notes_ref_sha" =~ ^[0-9a-f]{40}$ ]]
[[ "$(json_has_field targetRef < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field baseCommit < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field newRefSha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field result ok < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/notes" -H "$auth_header")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "note sha is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/notes?sha=$commit_sha" -H "$auth_header")" == "200" ]]
grep -q 'reviewed' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/notes?sha=$commit_sha" -H "$auth_header")" == "200" ]]
grep -q 'reviewed' "$tmp_root/response.txt"
[[ "$(json_value sha < "$tmp_root/response.txt")" == "$commit_sha" ]]
[[ "$(json_value ref_sha < "$tmp_root/response.txt")" == "$notes_ref_sha" ]]
[[ "$(json_has_field target_ref < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field refSha < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field new_ref_sha < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/notes" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"sha\":\"$commit_sha\",\"note\":\" again\",\"action\":\"append\",\"expected_ref_sha\":\"$notes_ref_sha\"}")" == "201" ]]
[[ "$(json_value sha < "$tmp_root/response.txt")" == "$commit_sha" ]]
[[ "$(json_value target_ref < "$tmp_root/response.txt")" == "refs/notes/commits" ]]
[[ "$(json_value base_commit < "$tmp_root/response.txt")" == "$notes_ref_sha" ]]
notes_ref_sha="$(json_value new_ref_sha < "$tmp_root/response.txt")"
[[ "$notes_ref_sha" =~ ^[0-9a-f]{40}$ ]]
[[ "$(json_has_field targetRef < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field baseCommit < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field newRefSha < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/notes?sha=$commit_sha" -H "$auth_header")" == "200" ]]
grep -q 'reviewed again' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/notes" \
	-X DELETE \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"expected_ref_sha\":\"$notes_ref_sha\"}")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "request body does not match API contract: body.sha is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/notes" \
	-X DELETE \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"sha\":\"$commit_sha\",\"expected_ref_sha\":\"0000000000000000000000000000000000000000\"}")" == "409" ]]
grep -q 'notes ref precondition failed' "$tmp_root/response.txt"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/notes" \
	-X DELETE \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"sha\":\"$commit_sha\",\"expected_ref_sha\":\"$notes_ref_sha\"}")" == "201" ]]
[[ "$(json_value sha < "$tmp_root/response.txt")" == "$commit_sha" ]]
[[ "$(json_value target_ref < "$tmp_root/response.txt")" == "refs/notes/commits" ]]
[[ "$(json_value base_commit < "$tmp_root/response.txt")" == "$notes_ref_sha" ]]
[[ "$(json_value result.success < "$tmp_root/response.txt")" == "true" ]]
[[ "$(json_value result.status < "$tmp_root/response.txt")" == "ok" ]]
[[ "$(json_has_field targetRef < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field baseCommit < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_has_field newRefSha < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/git-credentials" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"password":"secret"}')" == "400" ]]
[[ "$(json_value status < "$tmp_root/response.txt")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "request body does not match API contract: body.username is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/git-credentials" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"username":"git"}')" == "400" ]]
[[ "$(json_value status < "$tmp_root/response.txt")" == "400" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "request body does not match API contract: body.password is required" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/git-credentials" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"username":"git","password":"secret"}')" == "201" ]]
git_credential_id="$(json_value id < "$tmp_root/response.txt")"
git_credential_created_at="$(json_value created_at < "$tmp_root/response.txt")"
[[ "$git_credential_id" =~ ^ggc_[0-9a-f]{16}$ ]]
[[ -n "$git_credential_created_at" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/git-credentials/$git_credential_id" \
	-X PUT \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"username":"git","password":"rotated-secret"}')" == "200" ]]
[[ "$(json_value id < "$tmp_root/response.txt")" == "$git_credential_id" ]]
[[ "$(json_value created_at < "$tmp_root/response.txt")" == "$git_credential_created_at" ]]

[[ "$(status_code "$base_url/api/repos/$api_repo_id/git-credentials/$git_credential_id" \
	-X DELETE \
	-H "$auth_header")" == "204" ]]
[[ ! -s "$tmp_root/response.txt" ]]

[[ "$(status_code "$base_url/api/v1/repos/git-credentials" \
	-X POST \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d '{"username":"git","password":"legacy-secret"}')" == "201" ]]
legacy_git_credential_id="$(json_value id < "$tmp_root/response.txt")"
legacy_git_credential_created_at="$(json_value created_at < "$tmp_root/response.txt")"
[[ "$legacy_git_credential_id" =~ ^ggc_[0-9a-f]{16}$ ]]
[[ -n "$legacy_git_credential_created_at" ]]

[[ "$(status_code "$base_url/api/v1/repos/git-credentials" \
	-X PUT \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"id\":\"$legacy_git_credential_id\",\"username\":\"git\",\"password\":\"legacy-rotated-secret\"}")" == "200" ]]
[[ "$(json_value id < "$tmp_root/response.txt")" == "$legacy_git_credential_id" ]]
[[ "$(json_value created_at < "$tmp_root/response.txt")" == "$legacy_git_credential_created_at" ]]

[[ "$(status_code "$base_url/api/v1/repos/git-credentials" \
	-X DELETE \
	-H "$auth_header" \
	-H 'Content-Type: application/json' \
	-d "{\"id\":\"$legacy_git_credential_id\"}")" == "204" ]]
[[ ! -s "$tmp_root/response.txt" ]]

lfs_body='hello lfs object'
lfs_oid="$(printf '%s' "$lfs_body" | sha256sum | awk '{print $1}')"
lfs_missing_oid="$(printf 'missing lfs object' | sha256sum | awk '{print $1}')"
[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/batch" \
	-D "$git_headers" \
	-u "auth:$key")" == "501" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value message < "$tmp_root/response.txt")" == "lfs method not implemented" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/locks" \
	-D "$git_headers" \
	-u "auth:$key" \
	-H 'Accept: application/vnd.git-lfs+json')" == "200" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value locks < "$tmp_root/response.txt")" == "[]" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/locks" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d '{"path":"assets/client.bin"}')" == "201" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
lfs_lock_id="$(json_value lock.id < "$tmp_root/response.txt")"
[[ "$lfs_lock_id" =~ ^lfs_lock_[0-9a-f]{16}$ ]]
[[ "$(json_value lock.path < "$tmp_root/response.txt")" == "assets/client.bin" ]]
[[ "$(json_value lock.owner.name < "$tmp_root/response.txt")" == "provisioned-token" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/locks" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d '{"path":"assets/client.bin"}')" == "409" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value message < "$tmp_root/response.txt")" == "already created lock" ]]
[[ "$(json_value lock.id < "$tmp_root/response.txt")" == "$lfs_lock_id" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/locks?path=assets/client.bin" \
	-D "$git_headers" \
	-u "auth:$key" \
	-H 'Accept: application/vnd.git-lfs+json')" == "200" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value locks.0.id < "$tmp_root/response.txt")" == "$lfs_lock_id" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/locks?limit=0" \
	-D "$git_headers" \
	-u "auth:$key" \
	-H 'Accept: application/vnd.git-lfs+json')" == "422" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value message < "$tmp_root/response.txt")" == "lfs lock limit is below minimum 1" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/locks?cursor=not-a-cursor" \
	-D "$git_headers" \
	-u "auth:$key" \
	-H 'Accept: application/vnd.git-lfs+json')" == "422" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value message < "$tmp_root/response.txt")" == "invalid lfs lock cursor" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/locks/verify" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d '{}')" == "200" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value ours.0.id < "$tmp_root/response.txt")" == "$lfs_lock_id" ]]
[[ "$(json_value theirs < "$tmp_root/response.txt")" == "[]" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/locks/verify" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d '{"limit":101}')" == "422" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value message < "$tmp_root/response.txt")" == "lfs lock limit is above maximum 100" ]]

lfs_conflict_jwt="$(
	dc exec -T -e PHP_GIT_SERVER_REPO="$api_repo_id" app php -r '
		require "vendor/autoload.php";
		$config = PhpGitServer\Config::fromEnvironment();
		echo WordPress\PhpGitServer\Jwt::sign([
			"iss" => "php-git-server",
			"sub" => "lfs-conflict-user",
			"repo" => getenv("PHP_GIT_SERVER_REPO"),
			"scopes" => ["git:read", "git:write"],
			"iat" => time(),
			"exp" => time() + 3600,
		], (string) file_get_contents($config->jwtPrivateKeyFile)), PHP_EOL;
	'
)"
lfs_lock_conflict_client="$tmp_root/lfs-lock-conflict-client"
GIT_TERMINAL_PROMPT=0 git clone "${base_url/http:\/\//http:\/\/t:$lfs_conflict_jwt@}/$api_repo_id.git" "$lfs_lock_conflict_client" >/dev/null
git -C "$lfs_lock_conflict_client" config user.name "LFS Conflict User"
git -C "$lfs_lock_conflict_client" config user.email "lfs-conflict@example.test"
mkdir -p "$lfs_lock_conflict_client/assets"
printf 'blocked by lfs lock\n' > "$lfs_lock_conflict_client/assets/client.bin"
git -C "$lfs_lock_conflict_client" add assets/client.bin
git -C "$lfs_lock_conflict_client" commit -m 'attempt locked lfs path update' >/dev/null
if GIT_TERMINAL_PROMPT=0 git -C "$lfs_lock_conflict_client" push origin HEAD:main >"$tmp_root/lfs-lock-conflict-push.log" 2>&1; then
	echo "LFS lock did not reject another owner's Git push" >&2
	exit 1
fi
grep -q 'lfs lock rejected update to assets/client.bin' "$tmp_root/lfs-lock-conflict-push.log"

[[ "$(status_code "$base_url/api/repos/$api_repo_id/commit" \
	-H "Authorization: Bearer $lfs_conflict_jwt" \
	-H 'Content-Type: application/json' \
	-d '{"targetBranch":"main","commitMessage":"blocked locked path api commit","files":[{"path":"assets/client.bin","content":"blocked by api lock"}],"author":{"name":"LFS Conflict User","email":"lfs-conflict@example.test"}}')" == "403" ]]
[[ "$(json_value detail < "$tmp_root/response.txt")" == "lfs lock rejected update to assets/client.bin" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/locks/$lfs_lock_id/unlock" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d '{}')" == "200" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value lock.id < "$tmp_root/response.txt")" == "$lfs_lock_id" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/locks" \
	-D "$git_headers" \
	-u "auth:$key" \
	-H 'Accept: application/vnd.git-lfs+json')" == "200" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value locks < "$tmp_root/response.txt")" == "[]" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/batch" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d "{\"operation\":\"copy\",\"objects\":[{\"oid\":\"$lfs_oid\",\"size\":${#lfs_body}}]}")" == "422" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value message < "$tmp_root/response.txt")" == "invalid lfs operation" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/batch" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d "{\"operation\":\"download\",\"transfers\":[\"custom\"],\"objects\":[{\"oid\":\"$lfs_oid\",\"size\":${#lfs_body}}]}")" == "422" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value message < "$tmp_root/response.txt")" == "unsupported lfs transfer adapter" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/batch" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d '{"operation":"download","objects":[{"oid":"not-a-sha","size":1}]}' )" == "422" ]]
assert_no_admin_cookie_header "$git_headers" "LFS batch route issued an admin session cookie"
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value message < "$tmp_root/response.txt")" == "invalid lfs object" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/batch" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d "{\"operation\":\"download\",\"hash_algo\":\"sha512\",\"objects\":[{\"oid\":\"$lfs_oid\",\"size\":${#lfs_body}}]}")" == "200" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value objects.0.error.code < "$tmp_root/response.txt")" == "409" ]]
[[ "$(json_value objects.0.error.message < "$tmp_root/response.txt")" == "Hash algorithm must be sha256" ]]
[[ "$(json_path_has_field objects.0 actions < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/batch" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d "{\"operation\":\"upload\",\"objects\":[{\"oid\":\"$lfs_oid\",\"size\":${#lfs_body}}]}")" == "200" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value hash_algo < "$tmp_root/response.txt")" == "sha256" ]]
grep -q "\"oid\":\"$lfs_oid\"" "$tmp_root/response.txt"
[[ "$(json_value objects.0.actions.upload.header.Content-Type < "$tmp_root/response.txt")" == "application/octet-stream" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/batch" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-H 'X-Forwarded-Proto: https' \
	-H 'X-Forwarded-Host: git.example.test' \
	-H 'X-Forwarded-Port: 8443' \
	-H 'X-Forwarded-Prefix: /git' \
	-d "{\"operation\":\"upload\",\"objects\":[{\"oid\":\"$lfs_oid\",\"size\":${#lfs_body}}]}")" == "200" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value objects.0.actions.upload.href < "$tmp_root/response.txt")" == "https://git.example.test:8443/git/$api_repo_id.git/info/lfs/objects/$lfs_oid" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/batch" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-H 'X-Forwarded-Proto: https' \
	-H 'X-Forwarded-Host: git.example.test' \
	-H 'X-Forwarded-Port: 443' \
	-H 'X-Forwarded-Prefix: /git' \
	-d "{\"operation\":\"upload\",\"objects\":[{\"oid\":\"$lfs_oid\",\"size\":${#lfs_body}}]}")" == "200" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value objects.0.actions.upload.href < "$tmp_root/response.txt")" == "https://git.example.test/git/$api_repo_id.git/info/lfs/objects/$lfs_oid" ]]

printf '%s' "$lfs_body" > "$tmp_root/lfs-object.txt"
[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/$lfs_oid" \
	-u "auth:$key" \
	-X PUT \
	-H 'Content-Type: application/octet-stream' \
	--data-binary "@$tmp_root/lfs-object.txt")" == "200" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/$lfs_oid" \
	-D "$git_headers" \
	-u "auth:$key" \
	-I)" == "200" ]]
grep -qi '^Content-Type: application/octet-stream' "$git_headers"
grep -qi "^Content-Length: ${#lfs_body}" "$git_headers"

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/$lfs_oid" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X DELETE)" == "501" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value message < "$tmp_root/response.txt")" == "lfs method not implemented" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/batch" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d "{\"operation\":\"upload\",\"objects\":[{\"oid\":\"$lfs_oid\",\"size\":${#lfs_body}}]}")" == "200" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value objects.0.oid < "$tmp_root/response.txt")" == "$lfs_oid" ]]
[[ "$(json_path_has_field objects.0 actions < "$tmp_root/response.txt")" == "false" ]]
[[ "$(json_path_has_field objects.0 error < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/batch" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d "{\"operation\":\"download\",\"objects\":[{\"oid\":\"$lfs_oid\",\"size\":${#lfs_body}}]}")" == "200" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value hash_algo < "$tmp_root/response.txt")" == "sha256" ]]
grep -q 'download' "$tmp_root/response.txt"
[[ "$(json_value objects.0.actions.download.href < "$tmp_root/response.txt")" == "$base_url/$api_repo_id.git/info/lfs/objects/$lfs_oid" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/batch" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X POST \
	-H 'Content-Type: application/vnd.git-lfs+json' \
	-d "{\"operation\":\"download\",\"objects\":[{\"oid\":\"$lfs_missing_oid\",\"size\":18}]}")" == "200" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value objects.0.oid < "$tmp_root/response.txt")" == "$lfs_missing_oid" ]]
[[ "$(json_value objects.0.error.code < "$tmp_root/response.txt")" == "404" ]]
[[ "$(json_value objects.0.error.message < "$tmp_root/response.txt")" == "Object does not exist" ]]
[[ "$(json_path_has_field objects.0 actions < "$tmp_root/response.txt")" == "false" ]]

[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/$lfs_missing_oid" \
	-D "$git_headers" \
	-u "auth:$key")" == "404" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value message < "$tmp_root/response.txt")" == "lfs object not found" ]]

printf 'wrong lfs bytes' > "$tmp_root/lfs-wrong-object.txt"
[[ "$(status_code "$base_url/$api_repo_id/info/lfs/objects/$lfs_missing_oid" \
	-D "$git_headers" \
	-u "auth:$key" \
	-X PUT \
	-H 'Content-Type: application/octet-stream' \
	--data-binary "@$tmp_root/lfs-wrong-object.txt")" == "422" ]]
grep -qi '^Content-Type: application/vnd.git-lfs+json' "$git_headers"
[[ "$(json_value message < "$tmp_root/response.txt")" == "lfs object oid mismatch" ]]

curl -sS -u "auth:$key" "$base_url/$api_repo_id/info/lfs/objects/$lfs_oid" -o "$tmp_root/lfs-downloaded.txt"
cmp "$tmp_root/lfs-object.txt" "$tmp_root/lfs-downloaded.txt"

lfs_client_repo="$tmp_root/lfs-client"
lfs_client_clone="$tmp_root/lfs-client-clone"
lfs_remote="${base_url/http:\/\//http:\/\/t:$jwt@}/$api_repo_id.git"
GIT_TERMINAL_PROMPT=0 git clone "$lfs_remote" "$lfs_client_repo" >/dev/null
cd "$lfs_client_repo"
git config user.email codex@example.test
git config user.name Codex
git lfs install --local >/dev/null
git lfs track "assets/*.bin" >/dev/null
mkdir -p assets
printf 'hello from git lfs client\n' > assets/client.bin
git add .gitattributes assets/client.bin
git commit -m 'add lfs client object' >/dev/null
GIT_TERMINAL_PROMPT=0 git push origin HEAD:main >/dev/null

cd "$tmp_root"
GIT_TERMINAL_PROMPT=0 GIT_LFS_SKIP_SMUDGE=1 git clone "$lfs_remote" "$lfs_client_clone" >/dev/null
cd "$lfs_client_clone"
GIT_TERMINAL_PROMPT=0 git lfs pull >/dev/null
grep -q 'hello from git lfs client' assets/client.bin
git lfs ls-files | grep -q 'assets/client.bin'

verify_api_route_coverage

printf 'PHP Git Server happy paths verified for Git repo %s and API repo %s\n' "$repo_id" "$api_repo_id"
