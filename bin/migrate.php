<?php declare(strict_types=1);

/**
 * Database migrations.
 *
 *   php bin/migrate.php           run pending migrations
 *   php bin/migrate.php status    list migrations and their state
 */

require __DIR__ . '/../vendor/autoload.php';

$container = (new App\Bootstrap)->bootConsoleApplication();
$migrator = $container->getByType(App\Model\Database\Migrator::class);
$command = $argv[1] ?? 'migrate';

try {
	if ($command === 'status') {
		foreach ($migrator->getStatus() as $m) {
			printf("%-10s %-50s %s\n", strtoupper($m['status']), $m['file'], $m['executedAt'] ?? '');
		}
		exit(0);
	}

	if ($command !== 'migrate') {
		fwrite(STDERR, "Unknown command '$command'. Use: migrate | status\n");
		exit(2);
	}

	foreach ($migrator->getStatus() as $m) {
		if ($m['status'] === 'changed') {
			fwrite(STDERR, "WARNING: already executed migration {$m['file']} was modified.\n");
		}
	}

	$done = $migrator->migrate(fn(string $file) => print("Running $file\n"));
	echo $done ? sprintf("Done, %d migration(s) executed.\n", count($done)) : "Nothing to migrate.\n";

} catch (Throwable $e) {
	fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
	exit(1);
}
