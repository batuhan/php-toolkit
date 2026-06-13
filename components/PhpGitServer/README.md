# PhpGitServer

Pure-PHP SDK and server building blocks for PHP Git Server-compatible Git infrastructure.

This component provides:

* JWT minting and verification for `RS256` and `ES256`
* SDK-style repository helpers: repo creation, remote URL generation, branch/tag/note APIs, file commits, grep, file reads, and credential storage
* HTTP API routing under `/api`
* Git smart-HTTP routing for `info/refs`, `git-upload-pack`, and `git-receive-pack`
* Git LFS Batch API routing at `/{repo}.git/info/lfs/objects/batch`
* Local repository storage backed by the existing pure-PHP `WordPress\Git\GitRepository`

Run the development git server:

```bash
PHP_GIT_SERVER_ROOT=/tmp/php-git-server \
PHP_GIT_SERVER_JWT_PUBLIC_KEY="$(cat public.pem)" \
php bin/gitserver
```

For local smoke testing only, `PHP_GIT_SERVER_ALLOW_UNVERIFIED_JWT=1` allows unsigned verification after decoding claims. Production deployments should always configure `PHP_GIT_SERVER_JWT_PUBLIC_KEY`.
