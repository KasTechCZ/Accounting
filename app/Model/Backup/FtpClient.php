<?php declare(strict_types=1);

namespace App\Model\Backup;


/**
 * Minimal FTP(S) client over cURL (ext-ftp is often missing on shared hosting).
 */
final class FtpClient
{
	private ?\CurlHandle $curl = null;


	/** URL ftp://host/dir (empty = disabled); $tls requires AUTH TLS, ftps:// is implicit TLS */
	public function __construct(
		private readonly string $url,
		private readonly string $user,
		private readonly string $password,
		private readonly bool $tls = true,
	) {
	}


	public function isEnabled(): bool
	{
		return $this->url !== '';
	}


	/**
	 * @return array<string, true> file names; empty when the dir does not exist
	 * @throws BackupException
	 */
	public function listDir(string $dir): array
	{
		$names = [];
		$listing = $this->request($this->buildUrl($dir) . '/', [CURLOPT_DIRLISTONLY => true], missingOk: true);
		foreach (preg_split('~\r?\n~', $listing) ?: [] as $line) {
			$name = basename(trim($line));
			if ($name !== '' && $name !== '.' && $name !== '..') {
				$names[$name] = true;
			}
		}
		return $names;
	}


	/**
	 * Uploads as name.part, then renames, so a broken upload never looks complete.
	 * @throws BackupException
	 */
	public function upload(string $localFile, string $remotePath): void
	{
		$handle = fopen($localFile, 'rb') ?: throw new BackupException("Cannot read $localFile.");
		$name = basename($remotePath);
		try {
			$this->request($this->buildUrl($remotePath . '.part'), [
				CURLOPT_UPLOAD => true,
				CURLOPT_INFILE => $handle,
				CURLOPT_INFILESIZE => (int) filesize($localFile),
				CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR_RETRY,
				CURLOPT_POSTQUOTE => ["RNFR $name.part", "RNTO $name"],
			]);
		} finally {
			fclose($handle);
		}
	}


	/** @param array<int, mixed> $options */
	private function request(string $url, array $options, bool $missingOk = false): string
	{
		$this->curl ??= curl_init();
		curl_reset($this->curl); // keeps the open connection
		curl_setopt_array($this->curl, $options + [
			CURLOPT_URL => $url,
			CURLOPT_DEFAULT_PROTOCOL => 'ftp', // URL without a scheme ("host/dir") would otherwise be HTTP
			CURLOPT_PROTOCOLS_STR => 'ftp,ftps',
			CURLOPT_USERPWD => $this->user . ':' . $this->password,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 20,
			CURLOPT_TIMEOUT => 300,
			CURLOPT_USE_SSL => $this->tls ? CURLUSESSL_ALL : CURLUSESSL_NONE,
		]);
		$result = curl_exec($this->curl);
		$errno = curl_errno($this->curl);
		if ($errno === 0) {
			return is_string($result) ? $result : '';
		}
		if ($missingOk && in_array($errno, [CURLE_FTP_ACCESS_DENIED, CURLE_FTP_COULDNT_RETR_FILE, 78 /* REMOTE_FILE_NOT_FOUND */], true)) {
			return '';
		}
		throw new BackupException('FTP: ' . curl_error($this->curl) . " ($errno)");
	}


	private function buildUrl(string $path): string
	{
		$segments = array_filter(explode('/', $path), fn(string $s): bool => $s !== '' && $s !== '.');
		return rtrim($this->url, '/') . '/' . implode('/', array_map('rawurlencode', $segments));
	}
}
