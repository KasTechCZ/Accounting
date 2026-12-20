<?php declare(strict_types=1);

namespace App\Model\Expense\Extraction;

use App\Model\Common\AresClient;
use Smalot\PdfParser\Parser;


/**
 * Pre-fills an expense from an uploaded tax document: ISDOC (standalone or embedded in PDF),
 * then the PDF text layer; the supplier name comes from ARES when the IČO is known.
 */
final class ExpenseExtractor
{
	public function __construct(
		private readonly AresClient $ares,
	) {
	}


	/** @param list<string> $ownIds IČO/DIČ of the current company */
	public function extract(string $path, string $contentType, array $ownIds): ExtractionResult
	{
		$content = (string) @file_get_contents($path);

		if (IsdocReader::isIsdoc($content)) {
			$result = new ExtractionResult('ISDOC', IsdocReader::read($content));
		} elseif ($contentType === 'application/pdf') {
			$result = $this->fromPdf($content, $ownIds);
		} else {
			return new ExtractionResult(null, [], ['Obrázek se uloží jako příloha, údaje z něj ale vyčíst neumím – vyplňte je ručně.']);
		}

		$this->completeSupplier($result);
		$this->checkTotals($result);
		return $result;
	}


	/** @param list<string> $ownIds */
	private function fromPdf(string $content, array $ownIds): ExtractionResult
	{
		try {
			$pdf = (new Parser)->parseContent($content);
		} catch (\Throwable) {
			return new ExtractionResult(null, [], ['PDF se nepodařilo přečíst.']);
		}

		foreach ($pdf->getObjects() as $object) {
			$type = $object->getHeader()?->get('Type');
			$content = (string) $object->getContent();
			if ($type?->getContent() === 'EmbeddedFile' && IsdocReader::isIsdoc($content)) {
				return new ExtractionResult('ISDOC v PDF', IsdocReader::read($content));
			}
		}

		$text = $pdf->getText();
		if (trim($text) === '') {
			return new ExtractionResult(null, [], ['PDF nemá textovou vrstvu (sken) – vyplňte údaje ručně.']);
		}
		$fields = PdfTextReader::read($text, $ownIds);
		return new ExtractionResult($fields ? 'text PDF' : null, $fields, $fields ? [] : ['V PDF jsem nenašel žádné známé údaje.']);
	}


	private function completeSupplier(ExtractionResult $result): void
	{
		$ico = $result->fields['supplier_ico'] ?? null;
		$company = is_string($ico) ? $this->ares->find($ico) : null;
		if ($company === null) {
			return;
		}
		$result->fields['supplier_name'] = $company['name'];
		if ($company['dic'] !== null) {
			$result->fields['supplier_dic'] ??= $company['dic'];
		}
	}


	private function checkTotals(ExtractionResult $result): void
	{
		$fields = $result->fields;
		$parts = 0.0;
		foreach (['base_21', 'vat_21', 'base_12', 'vat_12', 'base_0'] as $key) {
			$parts += (float) ($fields[$key] ?? 0);
		}
		if (isset($fields['base_15']) || isset($fields['base_10'])) {
			$result->warnings[] = 'Doklad obsahuje starou sazbu DPH (15 / 10 %), částky zkontrolujte ručně.';
		}
		$total = (float) ($fields['total'] ?? 0);
		if ($parts == 0 && $total != 0) {
			$result->warnings[] = 'Rozpis DPH jsem nenašel – u plátce DPH doplňte základ a DPH ručně.';
		}
		if ($parts > 0 && $total > 0 && abs($parts - $total) > 1) {
			$result->fields['base_0'] = round($total - $parts + (float) ($fields['base_0'] ?? 0), 2);
			$result->warnings[] = 'Součet podle sazeb nesedí na celkovou částku, rozdíl jsem dal do „Osvobozeno“ – zkontrolujte.';
		}
	}
}
