<?php declare(strict_types=1);

namespace App\Model\Tax;

use App\Model\Company\CompanyFacade;
use App\Model\Expense\ExpenseFacade;
use App\Model\Invoice\InvoiceFacade;
use Nette;
use Nette\Database\Table\ActiveRow;


/** Annual income tax basis: legal entity by DUZP, OSVČ by payment date; without VAT for payers. */
final class IncomeTaxFacade
{
	public const CorporateRate = 21;
	public const PersonalRate = 15;
	public const TaxpayerCredit = 30_840;

	/** OSVČ flat-rate expenses: percent => maximum amount */
	public const FlatExpenseLimits = [60 => 1_200_000, 80 => 1_600_000, 40 => 800_000, 30 => 600_000];


	public function __construct(
		private readonly Nette\Database\Explorer $database,
	) {
	}


	/** @return list<int> years with invoices or expenses, newest first */
	public function getYears(int $companyId, bool $cashBasis): array
	{
		$date = $cashBasis ? 'paid_at' : 'COALESCE(taxable_date, issue_date)';
		$years = $this->database->query("
			SELECT DISTINCT YEAR($date) AS y FROM invoices WHERE company_id = ? AND $date IS NOT NULL
			UNION
			SELECT DISTINCT YEAR($date) FROM expenses WHERE company_id = ? AND $date IS NOT NULL
			ORDER BY 1 DESC
		", $companyId, $companyId)->fetchPairs(null, 'y');
		return array_values(array_map('intval', $years));
	}


	public function summary(ActiveRow $company, int $year): IncomeSummary
	{
		$person = $company['legal_form'] === 'person';
		$flatPercent = $person && isset(CompanyFacade::FlatExpenses[(int) $company['flat_expenses']]) ? (int) $company['flat_expenses'] : null;
		$amount = $company['vat_payer'] ? 'total_base' : 'total';
		$date = $person ? 'paid_at' : 'COALESCE(taxable_date, issue_date)';
		$companyId = (int) $company['id'];

		$invoices = fn() => $this->database->table('invoices')
			->where('company_id', $companyId)
			->where('status != ?', InvoiceFacade::StatusCancelled)
			->where("YEAR($date) = ?", $year);
		$revenue = (float) $invoices()->sum($amount);
		$revenueCount = $invoices()->count('*');

		$unpaidRevenue = $person
			? (float) $this->database->table('invoices')
				->where('company_id', $companyId)
				->where('status', InvoiceFacade::StatusIssued)
				->where('YEAR(COALESCE(taxable_date, issue_date)) = ?', $year)
				->sum($amount)
			: 0.0;

		$expenses = [];
		$rows = $this->database->table('expenses')
			->select("category, SUM($amount) AS amount")
			->where('company_id', $companyId)
			->where("YEAR($date) = ?", $year)
			->group('category');
		foreach ($rows as $row) {
			$expenses[ExpenseFacade::Categories[$row['category']] ?? (string) $row['category']] = (float) $row['amount'];
		}
		arsort($expenses);
		$actual = array_sum($expenses);

		$claimed = $flatPercent !== null
			? min(round($revenue * $flatPercent / 100, 2), (float) self::FlatExpenseLimits[$flatPercent])
			: $actual;
		$base = $revenue - $claimed;
		$roundedBase = max(0, $person ? (int) floor($base / 100) * 100 : (int) floor($base / 1000) * 1000);
		$rate = $person ? self::PersonalRate : self::CorporateRate;
		$tax = (int) round($roundedBase * $rate / 100);

		return new IncomeSummary(
			person: $person,
			flatPercent: $flatPercent,
			revenue: $revenue,
			revenueCount: $revenueCount,
			unpaidRevenue: $unpaidRevenue,
			expenses: $expenses,
			actualExpenses: $actual,
			claimedExpenses: $claimed,
			base: $base,
			roundedBase: $roundedBase,
			rate: $rate,
			tax: $tax,
			credit: $person ? min($tax, self::TaxpayerCredit) : 0,
		);
	}
}
