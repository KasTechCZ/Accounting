<?php declare(strict_types=1);

namespace App\Model\Backup;

use Nette\Utils\Finder;


/**
 * Mirrors storage/ (DB dumps, expense attachments) to FTP; uploads missing files, never deletes there.
 */
final class OffsiteBackup
{
	public function __construct(
		private readonly string $storageDir,
		private readonly FtpClient $ftp,
	) {
	}


	public function isEnabled(): bool
	{
		return $this->ftp->isEnabled();
	}


	/**
	 * @return array{uploaded: list<string>, total: int}
	 * @throws BackupException
	 */
	public function sync(): array
	{
		$byDir = [];
		$total = 0;
		$base = strlen(rtrim($this->storageDir, '/\\')) + 1;
		foreach (Finder::findFiles('*')->from($this->storageDir) as $file) {
			$relative = str_replace('\\', '/', substr($file->getPathname(), $base));
			if (preg_match('~(^|/)\.|\.part$~', $relative)) {
				continue; // .htaccess, .lock, unfinished dumps
			}
			$byDir[dirname($relative)][$file->getFilename()] = $file->getPathname();
			$total++;
		}
		ksort($byDir);

		$uploaded = [];
		foreach ($byDir as $dir => $dirFiles) {
			$remote = $this->ftp->listDir($dir);
			ksort($dirFiles);
			foreach ($dirFiles as $name => $path) {
				if (!isset($remote[$name])) {
					$this->ftp->upload($path, "$dir/$name");
					$uploaded[] = "$dir/$name";
				}
			}
		}
		return ['uploaded' => $uploaded, 'total' => $total];
	}
}
