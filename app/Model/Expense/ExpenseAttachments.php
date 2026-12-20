<?php declare(strict_types=1);

namespace App\Model\Expense;

use Nette;
use Nette\Http\FileUpload;
use Nette\Utils\FileSystem;
use Nette\Utils\Random;


/** Scans/PDFs of expense documents, stored outside the public web (dir is denied by .htaccess). */
final class ExpenseAttachments
{
	public const MaxSize = 10 * 1024 * 1024;

	public const AllowedTypes = [
		'application/pdf' => 'pdf',
		'image/jpeg' => 'jpg',
		'image/png' => 'png',
		'image/webp' => 'webp',
		'image/heic' => 'heic',
		'text/xml' => 'isdoc',
		'application/xml' => 'isdoc',
	];

	/** Types the browser may display inline; others are downloaded */
	public const InlineTypes = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];


	public function __construct(
		private readonly string $dir,
	) {
	}


	/** @return string stored file name, relative to the company dir */
	public function store(int $companyId, FileUpload $upload): string
	{
		if (!$upload->isOk()) {
			throw new ExpenseException('Soubor se nepodařilo nahrát.');
		}
		if ($upload->getSize() > self::MaxSize) {
			throw new ExpenseException('Soubor je větší než 10 MB.');
		}
		$extension = self::AllowedTypes[(string) $upload->getContentType()] ?? null;
		if ($extension === null) {
			throw new ExpenseException('Povolené jsou soubory PDF, obrázky (JPG, PNG, WebP, HEIC) a ISDOC.');
		}

		$this->ensureDir();
		$name = date('Ym') . '-' . Random::generate(20) . '.' . $extension;
		$upload->move($this->path($companyId, $name));
		return $name;
	}


	public function path(int $companyId, string $name): string
	{
		if (!preg_match('~^[\w.-]+$~', $name)) {
			throw new Nette\InvalidArgumentException('Invalid attachment name.');
		}
		return $this->dir . '/' . $companyId . '/' . $name;
	}


	public function delete(int $companyId, string $name): void
	{
		FileSystem::delete($this->path($companyId, $name));
	}


	private function ensureDir(): void
	{
		FileSystem::createDir($this->dir);
		$htaccess = dirname($this->dir) . '/.htaccess';
		if (!is_file($htaccess)) {
			FileSystem::write($htaccess, "Require all denied\n");
		}
	}
}
