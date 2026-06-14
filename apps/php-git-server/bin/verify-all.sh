#!/usr/bin/env bash
set -euo pipefail
trap 'echo "verify-all failed at line $LINENO" >&2' ERR

cd "$(dirname "$0")/../../.."

compose_project="${COMPOSE_PROJECT_NAME:-pgsverify}"
compose_file="apps/php-git-server/compose.yaml"

COMPOSE_PROJECT_NAME="$compose_project" docker compose -f "$compose_file" up -d --build >/dev/null
COMPOSE_PROJECT_NAME="$compose_project" docker compose -f "$compose_file" exec -T app sh -lc 'cd /workspace && php -l components/PhpGitServer/class-repositorystore.php && php -l components/PhpGitServer/class-httpapiserver.php && vendor/bin/phpunit components/PhpGitServer/Tests'

apps/php-git-server/bin/verify-openapi-parity.sh
apps/php-git-server/bin/verify-naming-history.sh
git diff --check

COMPOSE_PROJECT_NAME="$compose_project" apps/php-git-server/bin/verify-git-http-compat.sh
COMPOSE_PROJECT_NAME="$compose_project" apps/php-git-server/bin/verify-happy-paths.sh
