<?php declare(strict_types=1);

namespace App\Presentation\Tax;

use App\Model\Company\CompanyFacade;
use App\Model\Tax\EpoXml;
use App\Model\Tax\IncomeTaxFacade;
use App\Model\Tax\TaxPeriod;
use App\Model\Tax\VatFacade;
use App\Presentation\Accessory\CompanyScopedPresenter;
use Nette\Application\Attributes\Persistent;
use Nette\Application\Responses\TextResponse;
use Nette\Utils\Strings;


/**
 * VAT returns and control statements (EPO XML) per period, annual income tax basis.
 */
final class TaxPresenter extends CompanyScopedPresenter
{
	#[Persistent]
	public ?int $year = null;


	public function __construct(
		private readonly VatFacade $vatFacade,
		private readonly IncomeTaxFacade $incomeTaxFacade,
	) {
		parent::__construct();
	}


	public function renderDefault(): void
	{
		$companyId = $this->getCompanyId();
		$vatPayer = (bool) $this->company['vat_payer'];
		$person = $this->company['legal_form'] === 'person';

		$vatYears = $vatPayer ? $this->vatFacade->getYears($companyId) : [];
		$currentYear = (int) date('Y');
		if ($vatPayer && !in_array($currentYear, $vatYears, true)) {
			array_unshift($vatYears, $currentYear);
		}
		$year = in_array($this->year, $vatYears, true) ? (int) $this->year : ($vatYears[0] ?? $currentYear);

		$periods = [];
		if ($vatPayer) {
			foreach (array_reverse(TaxPeriod::ofYear($year, $this->company['vat_period'] === 'quarter')) as $period) {
				$periods[] = ['period' => $period, 'summary' => $this->vatFacade->summary($companyId, $period)];
			}
		}

		$this->template->vatPayer = $vatPayer;
		$this->template->vatYears = $vatYears;
		$this->template->selectedYear = $year;
		$this->template->periods = $periods;
		$this->template->incomeYears = $this->incomeTaxFacade->getYears($companyId, $person);
		$this->template->person = $person;
		$this->template->missingSettings = $this->getMissingSettings();
	}


	public function renderVat(string $period): void
	{
		$taxPeriod = $this->loadPeriod($period);
		$this->template->period = $taxPeriod;
		$this->template->summary = $this->vatFacade->summary($this->getCompanyId(), $taxPeriod);
		$this->template->deadline = $taxPeriod->to()->modify('+24 days');
		$this->template->controlPeriods = $this->getControlPeriods($taxPeriod);
		$this->template->missingSettings = $this->getMissingSettings();
	}


	public function actionVatReturn(string $period): void
	{
		$taxPeriod = $this->loadPeriod($period);
		$summary = $this->vatFacade->summary($this->getCompanyId(), $taxPeriod);
		$this->sendXml(EpoXml::vatReturn($this->company, $taxPeriod, $summary, new \DateTimeImmutable), 'dph-' . $taxPeriod->key());
	}


	public function actionControlStatement(string $period): void
	{
		$taxPeriod = TaxPeriod::fromKey($period);
		$monthly = $this->company['legal_form'] !== 'person' || $this->company['vat_period'] !== 'quarter';
		if (!$this->company['vat_payer'] || !$taxPeriod || ($taxPeriod->month !== null) !== $monthly) {
			$this->error('Kontrolní hlášení pro toto období nelze vytvořit.');
		}
		$summary = $this->vatFacade->summary($this->getCompanyId(), $taxPeriod);
		$this->sendXml(EpoXml::controlStatement($this->company, $taxPeriod, $summary, new \DateTimeImmutable), 'kh-' . $taxPeriod->key());
	}


	public function renderIncome(int $year): void
	{
		$person = $this->company['legal_form'] === 'person';
		if (!in_array($year, $this->incomeTaxFacade->getYears($this->getCompanyId(), $person), true)) {
			$this->error('Pro tento rok nejsou žádné doklady.');
		}
		$this->template->taxYear = $year;
		$this->template->income = $this->incomeTaxFacade->summary($this->company, $year);
		$this->template->flatExpenses = CompanyFacade::FlatExpenses;
		$this->template->flatLimits = IncomeTaxFacade::FlatExpenseLimits;
	}


	/**
	 * KH is monthly for legal entities even with quarterly VAT; natural persons follow the VAT period.
	 * @return list<TaxPeriod>
	 */
	private function getControlPeriods(TaxPeriod $period): array
	{
		return $this->company['legal_form'] === 'person' ? [$period] : $period->months();
	}


	private function loadPeriod(string $key): TaxPeriod
	{
		$period = TaxPeriod::fromKey($key);
		$quarterly = $this->company['vat_period'] === 'quarter';
		if (!$this->company['vat_payer'] || !$period || ($period->quarter !== null) !== $quarterly) {
			$this->error('Neplatné zdaňovací období.');
		}
		return $period;
	}


	/** @return list<string> */
	private function getMissingSettings(): array
	{
		$missing = [];
		foreach (['dic' => 'DIČ', 'tax_office' => 'kód finančního úřadu', 'tax_workplace' => 'kód územního pracoviště', 'nace' => 'CZ-NACE'] as $key => $label) {
			if (!$this->company[$key]) {
				$missing[] = $label;
			}
		}
		return $missing;
	}


	private function sendXml(string $xml, string $name): void
	{
		$response = $this->getHttpResponse();
		$response->setContentType('application/xml', 'utf-8');
		$file = Strings::webalize((string) $this->company['name']) . '-' . $name . '.xml';
		$response->setHeader('Content-Disposition', 'attachment; filename="' . $file . '"');
		$this->sendResponse(new TextResponse($xml));
	}
}
