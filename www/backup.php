<?php declare(strict_types=1);

// Daily DB backup for the hosting cron: /backup.php?token=… (once a day, ?force=1 always), or CLI.

use App\Model\Backup\DatabaseBackup;

require is_file(__DIR__ . '/vendor/autoload.php') ? __DIR__ . '/vendor/autoload.php' : __DIR__ . '/../vendor/autoload.php';

$cli = PHP_SAPI === 'cli';
$bootstrap = new App\Bootstrap;
$container = $cli ? $bootstrap->bootConsoleApplication() : $bootstrap->bootWebApplication();
$force = $cli ? in_array('--force', $argv ?? [], true) : ($_GET['force'] ?? '') === '1';

$finish = function (int $code, string $message) use ($cli): never {
	if ($cli) {
		fwrite($code === 200 ? STDOUT : STDERR, $message . "\n");
		exit($code === 200 ? 0 : 1);
	}
	http_response_code($code);
	header('Content-Type: text/plain; charset=utf-8');
	header('Cache-Control: no-store');
	header('X-Robots-Tag: noindex');
	echo $message, "\n";
	exit;
};

if (!$cli) {
	$token = $container->getByType(App\Model\Backup\BackupToken::class);
	if (!$token->isEnabled()) {
		$finish(404, 'Not found.');
	}
	if (!$token->verify((string) ($_GET['token'] ?? ''))) {
		$finish(403, 'Invalid token.');
	}
	ignore_user_abort(true);
}
set_time_limit(600);

$backup = $container->getByType(DatabaseBackup::class);
try {
	$today = $backup->findToday();
	if ($today !== null && !$force) {
		$finish(200, 'SKIP: today\'s backup exists: ' . basename($today));
	}
	$file = $backup->create();
	$deleted = $backup->prune();
} catch (Throwable $e) {
	Tracy\Debugger::log($e, Tracy\ILogger::EXCEPTION);
	$finish(500, 'ERROR: ' . $e->getMessage());
}

$finish(200, sprintf(
	'OK: %s (%s kB), deleted old: %d',
	basename($file),
	number_format((int) filesize($file) / 1024, 1, '.', ''),
	count($deleted),
));
