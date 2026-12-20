<?php declare(strict_types=1);

namespace App\Presentation\Invoice;

use App\Model\Invoice\InvoiceFacade;
use App\Presentation\Accessory\SubjectFormFields;
use Dompdf\Dompdf;
use Dompdf\Options;
use Nette\Application\UI\TemplateFactory;
use Nette\Bridges\ApplicationLatte\Template;
use Nette\Database\Table\ActiveRow;
use Nette\Utils\FileSystem;


/** Server-side invoice PDF (dompdf) from pdf.latte. */
final class InvoicePdfRenderer
{
	public function __construct(
		private readonly TemplateFactory $templateFactory,
		private readonly InvoiceFacade $invoiceFacade,
		private readonly string $tempDir,
	) {
	}


	public function render(ActiveRow $invoice): string
	{
		$template = $this->templateFactory->createTemplate();
		if (!$template instanceof Template) {
			throw new \LogicException('Latte template expected.');
		}
		$template->setFile(__DIR__ . '/pdf.latte');
		$html = $template->renderToString(null, [
			'doc' => $this->invoiceFacade->getDocument($invoice),
			'paymentMethods' => InvoiceFacade::PaymentMethods,
			'countries' => SubjectFormFields::Countries,
		]);

		$cacheDir = $this->tempDir . '/dompdf';
		FileSystem::createDir($cacheDir);
		$options = new Options([
			'defaultFont' => 'DejaVu Sans',
			'isRemoteEnabled' => false,
			'isPhpEnabled' => false,
			'tempDir' => $cacheDir,
			'fontCache' => $cacheDir,
			'chroot' => [dirname(__DIR__, 3)],
		]);
		$dompdf = new Dompdf($options);
		$dompdf->loadHtml($html, 'UTF-8');
		$dompdf->setPaper('A4');
		$dompdf->render();
		return (string) $dompdf->output();
	}


	public static function fileName(ActiveRow $invoice): string
	{
		return 'faktura-' . preg_replace('~[^\w-]~', '_', (string) $invoice['number']) . '.pdf';
	}
}
