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
		'secure' => (($_SERVER['HTTPS'] ?? '') === 'on') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
	]);
	session_start();
}

$config = Config::fromEnvironment();
$db = new Database($config);
$db->migrate();

(new App($config, $db))->handle();
