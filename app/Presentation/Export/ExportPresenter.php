<?php declare(strict_types=1);

namespace App\Presentation\Export;

use App\Model\Expense\ExpenseFacade;
use App\Model\Export\ExportFacade;
use App\Presentation\Accessory\CompanyScopedPresenter;
use App\Presentation\Invoice\InvoicePdfRenderer;
use Nette\Application\Responses\CallbackResponse;
use Nette\Application\Responses\TextResponse;
use Nette\Utils\Strings;
use ZipStream\ZipStream;


/**
 * Downloads for accountants (links under the invoice and expense lists): CSV, or ZIP with CSV and documents.
 */
final class ExportPresenter extends CompanyScopedPresenter
{
	public function __construct(
		private readonly ExportFacade $exportFacade,
		private readonly ExpenseFacade $expenseFacade,
		private readonly InvoicePdfRenderer $pdfRenderer,
	) {
		parent::__construct();
	}


	public function actionInvoices(?int $year = null, bool $zip = false): void
	{
		$companyId = $this->getCompanyId();
		$year = $this->checkYear('invoices', $year);
		$csv = $this->exportFacade->invoicesCsv($companyId, $year);
		if (!$zip) {
			$this->sendCsv($csv, 'faktury', $year);
		}

		$this->sendZip('faktury', $year, function (ZipStream $zip) use ($companyId, $year, $csv): void {
			$zip->addFile('faktury.csv', $csv);
			foreach ($this->exportFacade->findInvoices($companyId, $year) as $invoice) {
				$zip->addFile(ExportFacade::invoiceFile($invoice), $this->pdfRenderer->render($invoice));
			}
		});
	}


	public function actionExpenses(?int $year = null, bool $zip = false): void
	{
		$companyId = $this->getCompanyId();
		$year = $this->checkYear('expenses', $year);
		$csv = $this->exportFacade->expensesCsv($companyId, $year);
		if (!$zip) {
			$this->sendCsv($csv, 'naklady', $year);
		}

		$this->sendZip('naklady', $year, function (ZipStream $zip) use ($companyId, $year, $csv): void {
			$zip->addFile('naklady.csv', $csv);
			foreach ($this->exportFacade->findExpenses($companyId, $year) as $expense) {
				$path = $this->expenseFacade->getAttachmentPath($expense);
				if ($path !== null) {
					$zip->addFileFromPath(ExportFacade::expenseFile($expense), $path);
				}
			}
		});
	}


	/** @param \Closure(ZipStream): void $fill */
	private function sendZip(string $prefix, ?int $year, \Closure $fill): void
	{
		$name = $this->fileName($prefix, $year) . '.zip';
		$this->sendResponse(new CallbackResponse(function () use ($name, $fill): void {
			set_time_limit(600);
			$zip = new ZipStream(outputName: $name, contentType: 'application/zip', sendHttpHeaders: true);
			$fill($zip);
			$zip->finish();
		}));
	}


	private function sendCsv(string $csv, string $prefix, ?int $year): void
	{
		$response = $this->getHttpResponse();
		$response->setContentType('text/csv', 'utf-8');
		$response->setHeader('Content-Disposition', 'attachment; filename="' . $this->fileName($prefix, $year) . '.csv"');
		$this->sendResponse(new TextResponse($csv));
	}


	private function fileName(string $prefix, ?int $year): string
	{
		$company = Strings::webalize((string) $this->company['name']);
		return trim($company . '-' . $prefix . '-' . ($year ?? 'vse'), '-');
	}


	/** Only "all" (null) or a year that has documents of this type. */
	private function checkYear(string $table, ?int $year): ?int
	{
		if ($year !== null && !isset($this->exportFacade->getYears($this->getCompanyId(), $table)[$year])) {
			$this->error('Pro tento rok nejsou žádné doklady.');
		}
		return $year;
	}
}
