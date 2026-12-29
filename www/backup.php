<?php declare(strict_types=1);

// Daily backup for the hosting cron: /backup.php?token=… (?force=1 = new dump), or CLI [--force].

use App\Model\Backup\DatabaseBackup;
use App\Model\Backup\OffsiteBackup;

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
$offsite = $container->getByType(OffsiteBackup::class);
$report = [];
try {
	$today = $backup->findToday();
	if ($today !== null && !$force) {
		$report[] = 'SKIP: today\'s dump exists: ' . basename($today);
	} else {
		$file = $backup->create();
		$report[] = sprintf(
			'OK: %s (%s kB), deleted old: %d',
			basename($file),
			number_format((int) filesize($file) / 1024, 1, '.', ''),
			count($backup->prune()),
		);
	}

	// every run, so a failed upload is retried by the next cron call
	if ($offsite->isEnabled()) {
		$sync = $offsite->sync();
		$report[] = sprintf('FTP: uploaded %d, files total %d', count($sync['uploaded']), $sync['total']);
	}
} catch (Throwable $e) {
	Tracy\Debugger::log($e, Tracy\ILogger::EXCEPTION);
	$finish(500, implode("\n", [...$report, 'ERROR: ' . $e->getMessage()]));
}

$finish(200, implode("\n", $report));
