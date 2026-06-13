<?php

declare(strict_types=1);

use PhpGitServer\App;
use PhpGitServer\Config;
use PhpGitServer\Db\Database;

require dirname(__DIR__) . '/vendor/autoload.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$isAdminPath = $path === '/admin' || str_starts_with($path, '/admin/');
if ($isAdminPath) {
	session_name('PHPGITADMINSESSID');
	session_set_cookie_params([
		'path' => '/admin',
		'httponly' => true,
		'samesite' => 'Lax',
		'secure' => is_https_request(),
	]);
	session_start();
}

$config = Config::fromEnvironment();
$db = new Database($config);
$db->migrate();

(new App($config, $db))->handle();

function is_https_request(): bool {
	$proto = first_forwarded_header('HTTP_X_FORWARDED_PROTO') ?? forwarded_param('proto');

	return (($_SERVER['HTTPS'] ?? '') === 'on') || strtolower((string) $proto) === 'https';
}

function first_forwarded_header(string $serverKey): ?string {
	$value = $_SERVER[$serverKey] ?? null;
	if (!is_string($value) || trim($value) === '') {
		return null;
	}

	return trim(explode(',', $value, 2)[0], " \t\n\r\0\x0B\"");
}

function forwarded_param(string $name): ?string {
	$forwarded = first_forwarded_header('HTTP_FORWARDED');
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
