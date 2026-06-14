<?php

declare(strict_types=1);

namespace PhpGitServer;

use PhpGitServer\Auth\JwtIssuer;
use PhpGitServer\Auth\RepoPattern;
use PhpGitServer\Auth\SigningKeyRepository;
use PhpGitServer\Auth\TokenRepository;
use PhpGitServer\Db\Database;
use PhpGitServer\Repo\RepoService;
use Throwable;
use WordPress\ByteStream\MemoryPipe;
use WordPress\PhpGitServer\HttpApiServer;
use WordPress\PhpGitServer\RepositoryStore;
use WordPress\HttpServer\IncomingRequest;
use WordPress\HttpServer\Response\BufferingResponseWriter;

final class App {
	private TokenRepository $tokens;
	private SigningKeyRepository $signingKeys;
	private RepoService $repos;
	private JwtIssuer $jwt;
	private ?array $apiParityContracts = null;

	public function __construct(
		private readonly Config $config,
		private readonly Database $db
	) {
		$this->tokens = new TokenRepository($db);
		$this->signingKeys = new SigningKeyRepository($db);
		$this->jwt = new JwtIssuer($config);
		$this->repos = new RepoService($config, $db, $this->jwt);
	}

	public function handle(): void {
		$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
		$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
		$isAdminPath = $this->isAdminPath($path);

		try {
			if ($this->isGitHttpPath($path)) {
				$this->handleGitHttp($method);
				return;
			}
			if ($path === '/health') {
				$this->json(200, ['ok' => true]);
				return;
			}
			if ($path === '/api/public-key') {
				header('Content-Type: text/plain');
				echo $this->jwt->publicKey();
				return;
			}
			if ($path === '/api/repos' && $method === 'POST') {
				$this->apiCreateRepo();
				return;
			}
			if ($path === '/api/tokens/exchange' && $method === 'POST') {
				$this->apiExchangeToken();
				return;
			}
			if (str_starts_with($path, '/api/')) {
				$this->handlePhpGitServerApi($method);
				return;
			}
			if (!$isAdminPath) {
				$this->json(404, ['error' => 'not_found']);
				return;
			}
			$this->sendAdminHeaders();
			if ($path === '/admin/logout' && $method !== 'POST') {
				$this->text(405, 'method_not_allowed');
				return;
			}
			if ($path === '/admin/login' && $method === 'POST') {
				$this->requireAdminCsrf();
				$this->login();
				return;
			}
			if (!$this->isAllowedAdminRoute($path, $method)) {
				$this->text(404, 'admin_not_found');
				return;
			}
			if (!$this->adminLoggedIn()) {
				if ($path !== '/admin') {
					$this->text(404, 'admin_not_found');
					return;
				}
				$this->loginPage();
				return;
			}
			if ($path === '/admin/logout') {
				$this->requireAdminCsrf();
				$this->logout();
				return;
			}
			if ($path === '/admin/tokens' && $method === 'POST') {
				$this->requireAdminCsrf();
				$this->adminCreateToken();
				return;
			}
			if ($path === '/admin/tokens/revoke' && $method === 'POST') {
				$this->requireAdminCsrf();
				$this->tokens->revoke((int) ($_POST['id'] ?? 0));
				$this->flash('Token revoked.');
				$this->redirect('/admin');
				return;
			}
			if ($path === '/admin/signing-keys' && $method === 'POST') {
				$this->requireAdminCsrf();
				$this->adminCreateSigningKey();
				return;
			}
			if ($path === '/admin/signing-keys/revoke' && $method === 'POST') {
				$this->requireAdminCsrf();
				$this->signingKeys->revoke((int) ($_POST['id'] ?? 0));
				$this->flash('Signing key revoked.');
				$this->redirect('/admin');
				return;
			}
			if ($path === '/admin/repos' && $method === 'POST') {
				$this->requireAdminCsrf();
				$this->adminCreateRepo();
				return;
			}
			if ($path !== '/admin' || $method !== 'GET') {
				$this->text(404, 'admin_not_found');
				return;
			}
			$this->adminDashboard();
		} catch (Throwable $error) {
			if ($this->isGitHttpPath($path)) {
				$this->text(400, $error->getMessage());
				return;
			}
			if (str_starts_with($path, '/api/')) {
				$this->json(400, ['error' => $error->getMessage()]);
				return;
			}
			http_response_code(400);
			$this->page('Error', '<p class="error">' . $this->e($error->getMessage()) . '</p><p><a href="/admin">Back</a></p>');
		}
	}

	private function handlePhpGitServerApi(string $method): void {
		$rawBody = file_get_contents('php://input');
		$request = new IncomingRequest($this->requestBaseUrl(false) . ($_SERVER['REQUEST_URI'] ?? '/'), [
			'method' => $method,
			'headers' => $this->requestHeaders(),
		]);
		$request->body_stream = new MemoryPipe(is_string($rawBody) ? $rawBody : '');
		$server = new HttpApiServer(
			new RepositoryStore($this->config->dataDir . '/repositories'),
			[
				'public_keys' => [$this->jwt->publicKey()],
				'allow_unverified_tokens' => false,
				'signing_keys_provider' => fn(): array => $this->signingKeys->activePublicKeys(),
				'request_contracts' => $this->apiParityContracts(),
			]
		);
		$server->handle_request($request, new BufferingResponseWriter());
	}

	private function apiCreateRepo(): void {
		$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
		$token = null;
		if (preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)) {
			$bearer = trim($matches[1]);
			$provisioningToken = $this->tokens->authenticate($bearer);
			if ($provisioningToken === null && str_starts_with($bearer, TokenRepository::TOKEN_PREFIX)) {
				$this->problemJson(401, 'invalid_token');
				return;
			}
			if ($provisioningToken === null) {
				$this->handlePhpGitServerApi('POST');
				return;
			}
			$token = $provisioningToken;
		}
		$token ??= $this->requireProvisioningToken(['repo:write']);
		$body = $this->jsonBody();
		$repo = (string) ($body['id'] ?? '');
		if (!RepoPattern::matches($token['repo_pattern'], $repo)) {
			$this->json(403, ['error' => 'repo_not_allowed_by_token_pattern']);
			return;
		}
		$defaultBranch = isset($body['defaultBranch']) || isset($body['default_branch'])
			? (string) ($body['defaultBranch'] ?? $body['default_branch'])
			: (isset($_GET['default_branch']) ? (string) $_GET['default_branch'] : null);
		$created = $this->repos->create($repo, $defaultBranch, $body);
		$this->json(200, $this->repoCreationResponse($created));
	}

	private function repoCreationResponse(array $repo): array {
		$repoId = (string) ($repo['id'] ?? $repo['repo_id'] ?? '');

		return [
			'repo_id' => $repoId,
			'http_url' => $this->requestBaseUrl() . '/' . ltrim($repoId, '/'),
			'message' => 'repository created',
		];
	}

	private function handleGitHttp(string $method): void {
		$rawBody = file_get_contents('php://input');
		$originalUri = $_SERVER['REQUEST_URI'] ?? '/';
		$path = parse_url($originalUri, PHP_URL_PATH) ?: '/';
		$repo = $this->repoFromGitHttpPath($path);
		$scope = $this->scopeForGitHttpRequest($method, $originalUri, is_string($rawBody) ? $rawBody : '');
		$authorization = $this->authorizationForGitForward($repo, $scope, $this->isLfsHttpPath($path));
		$url = $this->requestBaseUrl(false) . $this->normalizeGitHttpUri($originalUri);
		$request = new IncomingRequest($url, [
			'method' => $method,
			'headers' => $this->requestHeaders($authorization),
		]);
		$request->body_stream = new MemoryPipe(is_string($rawBody) ? $rawBody : '');
		$server = new HttpApiServer(
			new RepositoryStore($this->config->dataDir . '/repositories'),
			[
				'public_keys' => [$this->jwt->publicKey()],
				'allow_unverified_tokens' => false,
				'signing_keys_provider' => fn(): array => $this->signingKeys->activePublicKeys(),
				'request_contracts' => $this->apiParityContracts(),
			]
		);
		$server->handle_request($request, new BufferingResponseWriter());
	}

	private function apiParityContracts(): array {
		if ($this->apiParityContracts !== null) {
			return $this->apiParityContracts;
		}
		$path = dirname(__DIR__) . '/api-parity-contracts.json';
		if (!is_file($path)) {
			return $this->apiParityContracts = [];
		}
		$json = file_get_contents($path);
		$contracts = is_string($json) ? json_decode($json, true) : null;
		return $this->apiParityContracts = is_array($contracts) ? $contracts : [];
	}

	private function apiExchangeToken(): void {
		$token = $this->requireProvisioningToken(['git:read']);
		$body = $this->jsonBody();
		$repo = (string) ($body['repo'] ?? $body['id'] ?? '');
		RepoPattern::assertRepoId($repo);
		if (!RepoPattern::matches($token['repo_pattern'], $repo)) {
			$this->json(403, ['error' => 'repo_not_allowed_by_token_pattern']);
			return;
		}
		$requestedScopes = $this->scopesFromInput($body['scopes'] ?? 'git:read,git:write');
		$allowedScopes = $token['scopes'];
		foreach ($requestedScopes as $scope) {
			if (!in_array($scope, $allowedScopes, true)) {
				$this->json(403, ['error' => 'scope_not_allowed_by_token']);
				return;
			}
		}
		$this->json(200, $this->repos->remoteFor($repo, $requestedScopes, (int) ($body['ttl'] ?? 3600), [
			'refPolicies' => $body['refPolicies'] ?? $body['ref_policies'] ?? null,
		], $this->requestBaseUrl()));
	}

	private function adminCreateToken(): void {
		$scopes = $this->scopesFromInput((string) ($_POST['scopes'] ?? 'repo:write,git:read,git:write'));
		$ttl = max(0, (int) ($_POST['ttl_hours'] ?? 24)) * 3600;
		$created = $this->tokens->create(
			trim((string) ($_POST['label'] ?? 'test token')),
			trim((string) ($_POST['repo_pattern'] ?? 'test/*')),
			$scopes,
			$ttl > 0 ? $ttl : null
		);
		$prefix = substr(trim((string) ($_POST['repo_pattern'] ?? 'test/*')), 0, -1);
		$remote = $this->requestBaseUrl() . '/' . $prefix . 'repo-name';
		$this->flash('Created key. Use username <code>auth</code>, password <code>' . $this->e($created['token']) . '</code>, and a remote like <code>' . $this->e($remote) . '</code>.');
		$this->redirect('/admin');
	}

	private function adminCreateRepo(): void {
		$created = $this->repos->create(
			trim((string) ($_POST['repo_id'] ?? '')),
			trim((string) ($_POST['default_branch'] ?? 'main'))
		);
		$remote = $this->repos->remoteFor((string) ($created['id'] ?? $created['repo_id']), ['git:read', 'git:write'], 3600, [], $this->requestBaseUrl());
		$this->flash('Created repo <code>' . $this->e((string) ($created['id'] ?? $created['repo_id'])) . '</code>. Remote: <code>' . $this->e($remote['authenticated_remote_url']) . '</code>');
		$this->redirect('/admin');
	}

	private function adminCreateSigningKey(): void {
		$created = $this->signingKeys->create(
			trim((string) ($_POST['label'] ?? 'signing key')),
			(string) ($_POST['public_key'] ?? '')
		);
		$this->flash('Created ' . $this->e((string) $created['key_type']) . ' signing key <code>' . $this->e((string) $created['label']) . '</code>.');
		$this->redirect('/admin');
	}

	private function requireProvisioningToken(array $requiredScopes): array {
		$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
		if (!preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)) {
			$this->json(401, ['error' => 'missing_bearer_token']);
			exit;
		}
		$token = $this->tokens->authenticate(trim($matches[1]));
		if ($token === null) {
			$this->json(401, ['error' => 'invalid_token']);
			exit;
		}
		foreach ($requiredScopes as $scope) {
			if (!in_array($scope, $token['scopes'], true)) {
				$this->json(403, ['error' => 'insufficient_scope']);
				exit;
			}
		}

		return $token;
	}

	private function authorizationForGitForward(string $repo, string $requiredScope, bool $isLfs = false): ?string {
		$headers = $this->requestHeaders();
		$authorization = $headers['authorization'] ?? '';
		if ($authorization === '') {
			$this->challengeGitAuth('missing_auth', $isLfs);
		}
		if (!preg_match('/^Basic\s+(.+)$/i', $authorization, $matches)) {
			return null;
		}
		$decoded = base64_decode($matches[1], true);
		if (!is_string($decoded) || !str_contains($decoded, ':')) {
			$this->challengeGitAuth('invalid_basic_auth', $isLfs);
		}
		[$username, $password] = explode(':', $decoded, 2);
		if ($username !== 'auth') {
			return null;
		}
		if ($password === '') {
			$this->challengeGitAuth('missing_key', $isLfs);
		}
		$key = $this->tokens->authenticate($password);
		if ($key === null) {
			$this->challengeGitAuth('invalid_key', $isLfs);
		}
		if (!RepoPattern::matches($key['repo_pattern'], $repo)) {
			$this->gitError(403, 'repo_not_allowed_by_key_pattern', $isLfs);
		}
		foreach ([$requiredScope] as $scope) {
			if (!in_array($scope, $key['scopes'], true)) {
				$this->gitError(403, 'insufficient_scope:' . $scope, $isLfs);
			}
		}
		if (!$this->repos->exists($repo)) {
			if (!in_array('repo:write', $key['scopes'], true)) {
				$this->gitError(404, 'repository_not_found_and_key_cannot_create_repos', $isLfs);
			}
			$this->repos->ensure($repo);
		}

		$gitScopes = array_values(array_intersect($key['scopes'], ['git:read', 'git:write']));
		$jwt = $this->jwt->repoToken($repo, $gitScopes, 3600);

		return 'Basic ' . base64_encode('t:' . $jwt);
	}

	private function login(): void {
		$password = (string) ($_POST['password'] ?? '');
		$expected = $this->config->adminPassword;
		$ok = str_starts_with($expected, '$2y$') || str_starts_with($expected, '$argon')
			? password_verify($password, $expected)
			: hash_equals($expected, $password);
		if (!$ok) {
			$this->flash('Invalid password.');
			$this->redirect('/admin');
			return;
		}
		session_regenerate_id(true);
		$_SESSION['admin'] = true;
		$this->redirect('/admin');
	}

	private function logout(): void {
		$_SESSION = [];
		if (session_status() === PHP_SESSION_ACTIVE) {
			$params = session_get_cookie_params();
			setcookie(session_name(), '', [
				'expires' => time() - 3600,
				'path' => $params['path'] ?: '/admin',
				'domain' => $params['domain'] ?: '',
				'secure' => (bool) ($params['secure'] ?? false),
				'httponly' => true,
				'samesite' => $params['samesite'] ?? 'Lax',
			]);
			session_destroy();
		}
		$this->redirect('/admin');
	}

	private function loginPage(): void {
		$this->page('PHP Git Server Admin', '
			<form method="post" action="/admin/login" class="panel">
				' . $this->csrfField() . '
				<label>Password <input type="password" name="password" autofocus></label>
				<button>Sign in</button>
			</form>
		');
	}

	private function adminDashboard(): void {
		$tokens = $this->tokens->list();
		$repos = $this->repos->list();
		$signingKeys = $this->signingKeys->list();
		$csrfField = $this->csrfField();
		$tokenRows = '';
		foreach ($tokens as $token) {
			$tokenRows .= '<tr><td>' . $this->e((string) $token['label']) . '</td><td><code>' . $this->e((string) $token['repo_pattern']) . '</code></td><td>' . $this->e((string) $token['scopes_json']) . '</td><td>' . $this->e((string) ($token['expires_at'] ?? 'never')) . '</td><td>' . ($token['revoked_at'] ? 'revoked' : '<form method="post" action="/admin/tokens/revoke">' . $csrfField . '<input type="hidden" name="id" value="' . (int) $token['id'] . '"><button>Revoke</button></form>') . '</td></tr>';
		}
		$signingKeyRows = '';
		foreach ($signingKeys as $key) {
			$signingKeyRows .= '<tr><td>' . $this->e((string) $key['label']) . '</td><td>' . $this->e((string) $key['key_type']) . '</td><td><code>' . $this->e(substr((string) $key['fingerprint'], 0, 16)) . '</code></td><td>' . $this->e((string) $key['created_at']) . '</td><td>' . ($key['revoked_at'] ? 'revoked' : '<form method="post" action="/admin/signing-keys/revoke">' . $csrfField . '<input type="hidden" name="id" value="' . (int) $key['id'] . '"><button>Revoke</button></form>') . '</td></tr>';
		}
		$repoRows = '';
		foreach ($repos as $repo) {
			$remote = $this->repos->remoteFor((string) $repo['id'], ['git:read', 'git:write'], 3600, [], $this->requestBaseUrl());
			$repoRows .= '<tr><td><code>' . $this->e((string) $repo['id']) . '</code></td><td>' . $this->e((string) $repo['default_branch']) . '</td><td><code>' . $this->e($remote['remote_url']) . '</code></td></tr>';
		}

		$this->page('PHP Git Server Admin', '
			<div class="top"><strong>PHP Git Server Admin</strong><form method="post" action="/admin/logout">' . $this->csrfField() . '<button>Sign out</button></form></div>
			' . $this->flashHtml() . '
			<section class="grid">
				<form method="post" action="/admin/tokens" class="panel">
					' . $this->csrfField() . '
					<h2>Create Git key</h2>
					<label>Label <input name="label" value="local test"></label>
					<label>Allowed repo pattern <input name="repo_pattern" value="test/*"></label>
					<label>Scopes <input name="scopes" value="repo:write,git:read,git:write"></label>
					<label>TTL hours <input name="ttl_hours" type="number" value="24"></label>
					<button>Create key</button>
				</form>
				<form method="post" action="/admin/repos" class="panel">
					' . $this->csrfField() . '
					<h2>Create repo</h2>
					<label>Repo id <input name="repo_id" value="test/example"></label>
					<label>Default branch <input name="default_branch" value="main"></label>
					<button>Create repo</button>
				</form>
				<form method="post" action="/admin/signing-keys" class="panel">
					' . $this->csrfField() . '
					<h2>Add signing key</h2>
					<label>Label <input name="label" value="release key"></label>
					<label>Public key <textarea name="public_key" rows="7"></textarea></label>
					<button>Add key</button>
				</form>
			</section>
			<h2>Git keys</h2>
			<table><thead><tr><th>Label</th><th>Pattern</th><th>Scopes</th><th>Expires</th><th></th></tr></thead><tbody>' . $tokenRows . '</tbody></table>
			<h2>Signing keys</h2>
			<table><thead><tr><th>Label</th><th>Type</th><th>Fingerprint</th><th>Created</th><th></th></tr></thead><tbody>' . $signingKeyRows . '</tbody></table>
			<h2>Repositories</h2>
			<table><thead><tr><th>ID</th><th>Default branch</th><th>Remote</th></tr></thead><tbody>' . $repoRows . '</tbody></table>
		');
	}

	private function adminLoggedIn(): bool {
		return ($_SESSION['admin'] ?? false) === true;
	}

	private function isAdminPath(string $path): bool {
		return $path === '/admin' || str_starts_with($path, '/admin/');
	}

	private function isAllowedAdminRoute(string $path, string $method): bool {
		return match ($path) {
			'/admin' => $method === 'GET',
			'/admin/login',
			'/admin/logout',
			'/admin/tokens',
			'/admin/tokens/revoke',
			'/admin/signing-keys',
			'/admin/signing-keys/revoke',
			'/admin/repos' => $method === 'POST',
			default => false,
		};
	}

	private function sendAdminHeaders(): void {
		header('Cache-Control: no-store');
		header("Content-Security-Policy: default-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; style-src 'unsafe-inline'");
		header('Permissions-Policy: camera=(), geolocation=(), microphone=(), payment=(), usb=()');
		header('Referrer-Policy: no-referrer');
		header('X-Content-Type-Options: nosniff');
		header('X-Frame-Options: DENY');
	}

	private function csrfToken(): string {
		if (!isset($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
			$_SESSION['csrf'] = bin2hex(random_bytes(32));
		}

		return $_SESSION['csrf'];
	}

	private function csrfField(): string {
		return '<input type="hidden" name="_csrf" value="' . $this->e($this->csrfToken()) . '">';
	}

	private function requireAdminCsrf(): void {
		$posted = (string) ($_POST['_csrf'] ?? '');
		if ($posted === '' || !hash_equals($this->csrfToken(), $posted)) {
			throw new \RuntimeException('admin_csrf_invalid');
		}
	}

	private function jsonBody(): array {
		$raw = file_get_contents('php://input');
		$decoded = json_decode(is_string($raw) ? $raw : '', true);
		if (!is_array($decoded)) {
			throw new \InvalidArgumentException('invalid_json');
		}

		return $decoded;
	}

	private function requestHeaders(?string $authorization = null): array {
		$headers = [];
		foreach ($_SERVER as $key => $value) {
			if (str_starts_with($key, 'HTTP_')) {
				$name = strtolower(str_replace('_', '-', substr($key, 5)));
				$headers[$name] = (string) $value;
			}
		}
		if (isset($_SERVER['CONTENT_TYPE'])) {
			$headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
		}
		if (isset($_SERVER['CONTENT_LENGTH'])) {
			$headers['content-length'] = (string) $_SERVER['CONTENT_LENGTH'];
		}
		if (!isset($headers['authorization']) && isset($_SERVER['PHP_AUTH_USER'])) {
			$headers['authorization'] = 'Basic ' . base64_encode((string) $_SERVER['PHP_AUTH_USER'] . ':' . (string) ($_SERVER['PHP_AUTH_PW'] ?? ''));
		}
		if ($authorization !== null) {
			$headers['authorization'] = $authorization;
		}
		if (!isset($headers['host']) && isset($_SERVER['HTTP_HOST'])) {
			$headers['host'] = (string) $_SERVER['HTTP_HOST'];
		}

		return $headers;
	}

	private function requestBaseUrl(bool $includePrefix = true): string {
		$configParts = parse_url($this->config->publicBaseUrl) ?: [];
		$scheme = $this->firstForwardedHeader('HTTP_X_FORWARDED_PROTO')
			?? $this->forwardedParam('proto')
			?? ((($_SERVER['HTTPS'] ?? '') === 'on') ? 'https' : null)
			?? (isset($configParts['scheme']) ? (string) $configParts['scheme'] : 'http');
		$scheme = strtolower($scheme);
		if (!in_array($scheme, ['http', 'https'], true)) {
			$scheme = isset($configParts['scheme']) ? (string) $configParts['scheme'] : 'http';
		}

		$configHost = isset($configParts['host']) ? (string) $configParts['host'] : 'localhost';
		if (isset($configParts['port'])) {
			$configHost .= ':' . (int) $configParts['port'];
		}
		$host = $this->firstForwardedHeader('HTTP_X_FORWARDED_HOST')
			?? $this->forwardedParam('host')
			?? ($_SERVER['HTTP_HOST'] ?? null)
			?? $configHost;
		$host = $this->cleanForwardedHost((string) $host) ?: $configHost;
		$port = $this->firstForwardedHeader('HTTP_X_FORWARDED_PORT');
		if ($port !== null && !str_contains($host, ':') && ctype_digit($port) && !$this->isDefaultPort($scheme, $port)) {
			$host .= ':' . $port;
		}

		$prefix = '';
		if ($includePrefix) {
			$prefix = $this->firstForwardedHeader('HTTP_X_FORWARDED_PREFIX')
				?? (isset($configParts['path']) ? (string) $configParts['path'] : '');
			$prefix = '/' . trim($prefix, '/');
			if ($prefix === '/') {
				$prefix = '';
			}
		}

		return rtrim($scheme . '://' . $host . $prefix, '/');
	}

	private function firstForwardedHeader(string $serverKey): ?string {
		$value = $_SERVER[$serverKey] ?? null;
		if (!is_string($value) || trim($value) === '') {
			return null;
		}

		return trim(explode(',', $value, 2)[0], " \t\n\r\0\x0B\"");
	}

	private function forwardedParam(string $name): ?string {
		$forwarded = $this->firstForwardedHeader('HTTP_FORWARDED');
		if ($forwarded === null) {
			return null;
		}
		foreach (explode(';', $forwarded) as $part) {
			[$key, $value] = array_pad(explode('=', trim($part), 2), 2, null);
			if (strtolower((string) $key) !== strtolower($name) || $value === null) {
				continue;
			}

			return trim($value, " \t\n\r\0\x0B\"");
		}

		return null;
	}

	private function cleanForwardedHost(string $host): string {
		$host = trim(str_replace(["\r", "\n"], '', $host), " \t\n\r\0\x0B\"");
		if ($host === '' || str_contains($host, '/')) {
			return '';
		}

		return $host;
	}

	private function isDefaultPort(string $scheme, string $port): bool {
		return ($scheme === 'https' && $port === '443') || ($scheme === 'http' && $port === '80');
	}

	private function isGitHttpPath(string $path): bool {
		return str_contains($path, '.git/') ||
			(bool) preg_match('#^/(.+)/(HEAD|info/refs|git-upload-pack|git-receive-pack|info/lfs(?:/.*)?)$#', $path);
	}

	private function isLfsHttpPath(string $path): bool {
		return (bool) preg_match('#(?:^|/)info/lfs(?:/|$)#', $path);
	}

	private function repoFromGitHttpPath(string $path): string {
		if (preg_match('#^/(.+)\.git(?:/|$)#', $path, $matches)) {
			return $this->stripGitNamespaceSuffix(rawurldecode($matches[1]));
		}
		if (preg_match('#^/(.+)/(?:HEAD|info/refs|git-upload-pack|git-receive-pack|info/lfs(?:/.*)?)$#', $path, $matches)) {
			return $this->stripGitNamespaceSuffix(rawurldecode($matches[1]));
		}

		throw new \InvalidArgumentException('repository_not_found_in_git_path');
	}

	private function stripGitNamespaceSuffix(string $repo): string {
		return preg_replace('/\\+(?:ephemeral|import)$/', '', $repo) ?? $repo;
	}

	private function normalizeGitHttpUri(string $uri): string {
		$path = parse_url($uri, PHP_URL_PATH) ?: '/';
		$query = parse_url($uri, PHP_URL_QUERY);
		if (preg_match('#^/(.+)\.git(?:/|$)#', $path)) {
			return $uri;
		}
		if (!preg_match('#^/(.+)/(HEAD|info/refs|git-upload-pack|git-receive-pack|info/lfs(?:/.*)?)$#', $path, $matches)) {
			return $uri;
		}
		$normalized = '/' . $matches[1] . '.git/' . $matches[2];

		return $query === null || $query === '' ? $normalized : $normalized . '?' . $query;
	}

	private function scopeForGitHttpRequest(string $method, string $uri, string $rawBody): string {
		$path = parse_url($uri, PHP_URL_PATH) ?: '/';
		$query = [];
		parse_str(parse_url($uri, PHP_URL_QUERY) ?: '', $query);
		if (str_contains($path, 'git-receive-pack') || ($query['service'] ?? '') === 'git-receive-pack') {
			return 'git:write';
		}
		if (str_contains($path, '/info/lfs/objects/batch')) {
			$body = json_decode($rawBody, true);

			return is_array($body) && ($body['operation'] ?? '') === 'upload' ? 'git:write' : 'git:read';
		}
		if ($method === 'PUT' || $method === 'POST' || $method === 'PATCH' || $method === 'DELETE') {
			return 'git:write';
		}

		return 'git:read';
	}

	private function scopesFromInput(mixed $input): array {
		$scopes = is_array($input) ? $input : preg_split('/\s*,\s*/', trim((string) $input));
		$allowed = ['repo:write', 'org:read', 'git:read', 'git:write'];
		$clean = [];
		foreach ($scopes ?: [] as $scope) {
			$scope = trim((string) $scope);
			if ($scope === '') {
				continue;
			}
			if (!in_array($scope, $allowed, true)) {
				throw new \InvalidArgumentException('scope_invalid:' . $scope);
			}
			$clean[] = $scope;
		}

		return array_values(array_unique($clean));
	}

	private function json(int $status, array $payload): void {
		http_response_code($status);
		header('Content-Type: application/json');
		echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
	}

	private function problemJson(int $status, string $detail, ?string $instance = null, array $extra = []): void {
		$payload = $extra + [
			'type' => 'about:blank',
			'title' => $this->statusText($status),
			'status' => $status,
			'detail' => $detail,
			'error' => $detail,
		];
		if ($instance !== null && $instance !== '') {
			$payload['instance'] = $instance;
		}
		$this->json($status, $payload);
	}

	private function statusText(int $status): string {
		return match ($status) {
			400 => 'Bad Request',
			401 => 'Unauthorized',
			403 => 'Forbidden',
			404 => 'Not Found',
			409 => 'Conflict',
			422 => 'Unprocessable Entity',
			429 => 'Too Many Requests',
			500 => 'Internal Server Error',
			503 => 'Service Unavailable',
			default => 'Error',
		};
	}

	private function text(int $status, string $body, array $headers = []): void {
		http_response_code($status);
		foreach ($headers as $name => $value) {
			header($name . ': ' . $value);
		}
		header('Content-Type: text/plain; charset=utf-8');
		echo $body . "\n";
	}

	private function challengeGitAuth(string $message, bool $isLfs = false): never {
		if ($isLfs) {
			$this->lfsError(401, $message, ['LFS-Authenticate' => 'Basic realm="Git LFS"']);
		}
		$this->text(401, $message, ['WWW-Authenticate' => 'Basic realm="PHP Git Server"']);
		exit;
	}

	private function gitError(int $status, string $message, bool $isLfs = false): never {
		if ($isLfs) {
			$this->lfsError($status, $message);
		}
		$this->text($status, $message);
		exit;
	}

	private function lfsError(int $status, string $message, array $headers = []): never {
		http_response_code($status);
		foreach ($headers as $name => $value) {
			header($name . ': ' . $value);
		}
		header('Content-Type: application/vnd.git-lfs+json');
		echo json_encode(['message' => $message], JSON_UNESCAPED_SLASHES);
		exit;
	}

	private function page(string $title, string $body): void {
		header('Content-Type: text/html; charset=utf-8');
		echo '<!doctype html><html><head><meta charset="utf-8"><title>' . $this->e($title) . '</title><style>
			body{font-family:system-ui,sans-serif;margin:32px;background:#f6f7f9;color:#20242a}
			.top{display:flex;justify-content:space-between;margin-bottom:20px}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px}
			.panel{background:white;border:1px solid #d9dde3;border-radius:8px;padding:18px}label{display:block;margin:10px 0}input,textarea{width:100%;box-sizing:border-box;padding:9px;border:1px solid #b8c0cc;border-radius:6px}
			button{padding:8px 12px;border:1px solid #1f5eff;background:#1f5eff;color:white;border-radius:6px}table{width:100%;border-collapse:collapse;background:white;margin:12px 0 28px}
			th,td{text-align:left;border-bottom:1px solid #e1e5ea;padding:9px;vertical-align:top}code{word-break:break-all}.flash{background:#e8f5ec;border:1px solid #97d2a7;padding:12px;border-radius:6px}.error{background:#ffe8e8;padding:12px}
		</style></head><body>' . $body . '</body></html>';
	}

	private function flash(string $message): void {
		$_SESSION['flash'] = $message;
	}

	private function flashHtml(): string {
		$message = $_SESSION['flash'] ?? null;
		unset($_SESSION['flash']);

		return $message ? '<p class="flash">' . $message . '</p>' : '';
	}

	private function redirect(string $to): void {
		header('Location: ' . $to, true, 303);
	}

	private function e(string $value): string {
		return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
}
