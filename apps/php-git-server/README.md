# PHP Git Server

This app is a PHP 8.4 Git hosting surface backed by MySQL. It uses this repository as a Composer path dependency so the application can patch and extend the toolkit while still taking upstream updates cleanly.

## Run Locally

```bash
cd apps/php-git-server
docker compose up --build
```

Open `http://localhost:8080/admin` and sign in with `PHP_GIT_SERVER_ADMIN_PASSWORD`, which defaults to `admin` for local testing.

## Git Key Flow

1. Create a Git key in the admin with an allowed repo pattern such as `test/*`, `tmp-*`, or any other prefix ending in `*`.
2. Add an extensionless Git remote that uses username `auth`:

```bash
git remote add origin http://auth@localhost:8080/test/example
git push -u origin main
```

Git will prompt for a password. Paste the key created in the admin. If the repo does not exist yet and the key has `repo:write`, the app creates it on first Git access.

For a deployed HTTPS server, the same shape is:

```bash
git remote add origin https://auth@site.com/arbitrary/repo-name
```

For non-interactive local testing, the same key can be embedded as the password:

```bash
git remote add origin http://auth:pgs_...@localhost:8080/test/example
```

## API Provisioning Flow

1. Use that opaque key with `Authorization: Bearer ...` to create repositories that match the pattern:

```bash
curl -X POST http://localhost:8080/api/repos \
  -H "Authorization: Bearer pgs_..." \
  -H "Content-Type: application/json" \
  -d '{"id":"test/example","defaultBranch":"main"}'
```

The response includes a short-lived repo-scoped JWT and authenticated Git remote URLs.

2. Exchange the key for additional short-lived Git credentials when needed:

```bash
curl -X POST http://localhost:8080/api/tokens/exchange \
  -H "Authorization: Bearer pgs_..." \
  -H "Content-Type: application/json" \
  -d '{"repo":"test/example","scopes":["git:read","git:write"],"ttl":3600}'
```

Git smart HTTP and LFS endpoints are served under extensionless `/{repo}` remotes and remain compatible with `/{repo}.git` remotes.

## Verification

Run the full verifier from the repository root:

```bash
apps/php-git-server/bin/verify-all.sh
```

It runs component syntax checks, PHPUnit, OpenAPI parity, naming history, diff hygiene, Git smart-HTTP compatibility, and the full happy-path verifier.

Run only the happy-path verifier:

```bash
apps/php-git-server/bin/verify-happy-paths.sh
```

It starts the compose stack, creates a temporary `e2e/*` key, verifies auth error responses, pushes to an extensionless `http://auth@.../{repo}` remote, clones the repository back, and covers API happy paths for repositories, JWT exchange, commits, files, grep, branches, tags, notes, credentials, and LFS upload/download.

Run the focused Git smart-HTTP compatibility verifier:

```bash
apps/php-git-server/bin/verify-git-http-compat.sh
```

It records Git curl traces for clone, push, pull, unauthenticated access, unknown services, and `.git` suffix remotes, then checks the same HTTP-level contract Git clients expect: Basic auth challenges, protocol v2 headers, smart service advertisements, and upload-pack/receive-pack content types.

Verify the current tree and branch-only commits do not reintroduce legacy product naming:

```bash
apps/php-git-server/bin/verify-naming-history.sh
```

Verify the supported route and contract manifests still match the reference API's non-deprecated OpenAPI operations:

```bash
apps/php-git-server/bin/verify-openapi-parity.sh
```
