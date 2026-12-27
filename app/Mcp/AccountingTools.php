<?php declare(strict_types=1);

namespace App\Mcp;

use App\Model\Audit\AuditLog;
use App\Model\Common\AresClient;
use App\Model\Common\CzechIdentifiers;
use App\Model\Company\CompanyFacade;
use App\Model\Customer\CustomerFacade;
use App\Model\Customer\DuplicateCustomerException;
use App\Model\Expense\ExpenseException;
use App\Model\Expense\ExpenseFacade;
use App\Model\Invoice\InvoiceCalculator;
use App\Model\Invoice\InvoiceException;
use App\Model\Invoice\InvoiceFacade;
use App\Model\Order\OrderException;
use App\Model\Order\OrderFacade;
use App\Model\Tax\IncomeTaxFacade;
use App\Model\Tax\TaxPeriod;
use App\Model\Tax\VatFacade;
use App\Model\Tax\VatSummary;
use App\Model\Vehicle\TripFacade;
use App\Model\Vehicle\TripSummary;
use App\Model\Vehicle\VehicleException;
use App\Model\Vehicle\VehicleFacade;
use Nette\Database\Explorer;
use Nette\Database\Table\ActiveRow;
use Nette\Database\Table\Selection;


/** MCP tools over the accounting model; every call is limited to companies of the token's user. */
final class AccountingTools
{
	private const MaxLimit = 200;

	/** @var array<string, Tool>|null */
	private ?array $tools = null;


	public function __construct(
		private readonly Explorer $database,
		private readonly CompanyFacade $companyFacade,
		private readonly CustomerFacade $customerFacade,
		private readonly InvoiceFacade $invoiceFacade,
		private readonly OrderFacade $orderFacade,
		private readonly ExpenseFacade $expenseFacade,
		private readonly VatFacade $vatFacade,
		private readonly IncomeTaxFacade $incomeTaxFacade,
		private readonly AresClient $ares,
		private readonly VehicleFacade $vehicleFacade,
		private readonly TripFacade $tripFacade,
		private readonly AuditLog $auditLog,
	) {
	}


	/** @return array<string, Tool> tools available for the context (write tools only with write scope) */
	public function getTools(McpContext $context): array
	{
		$this->tools ??= $this->define();
		return array_filter($this->tools, fn(Tool $tool): bool => !$tool->write || $context->canWrite());
	}


	/** @return array<string, Tool> */
	private function define(): array
	{
		$companyId = ['company_id' => ['type' => 'integer', 'description' => 'ID společnosti (z list_companies); lze vynechat, má-li uživatel jedinou.']];
		$paging = [
			'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MaxLimit, 'default' => 50],
			'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
		];
		$date = fn(string $description): array => ['type' => 'string', 'format' => 'date', 'description' => $description];
		$items = [
			'type' => 'array',
			'minItems' => 1,
			'items' => [
				'type' => 'object',
				'properties' => [
					'description' => ['type' => 'string'],
					'quantity' => ['type' => 'number', 'default' => 1],
					'unit' => ['type' => 'string', 'description' => 'např. ks, hod'],
					'unit_price' => ['type' => 'number', 'description' => 'Cena za jednotku bez DPH (u neplátce konečná)'],
					'vat_rate' => ['type' => 'integer', 'enum' => InvoiceCalculator::VatRates, 'default' => 21],
				],
				'required' => ['description', 'unit_price'],
			],
		];

		$vehicleFields = [
			'name' => ['type' => 'string', 'description' => 'Značka a model'], 'registration' => ['type' => 'string', 'description' => 'SPZ'],
			'vin' => ['type' => 'string'],
			'ownership' => ['type' => 'string', 'enum' => array_keys(VehicleFacade::Ownerships), 'default' => VehicleFacade::OwnershipBusiness],
			'fuel' => ['type' => 'string', 'enum' => array_keys(VehicleFacade::Fuels), 'default' => 'petrol'],
			'consumption' => ['type' => 'number', 'description' => 'Kombinovaná spotřeba dle TP, l nebo kWh / 100 km'],
			'odometer_initial' => ['type' => 'integer', 'description' => 'Stav tachometru při zařazení'],
			'in_use_from' => $date('Používáno pro podnikání od'), 'default_driver' => ['type' => 'string'], 'note' => ['type' => 'string'],
		];
		$tripFields = [
			'vehicle_id' => ['type' => 'integer'], 'trip_date' => $date('Datum jízdy'), 'driver' => ['type' => 'string'],
			'origin' => ['type' => 'string'], 'destination' => ['type' => 'string'], 'purpose' => ['type' => 'string'],
			'type' => ['type' => 'string', 'enum' => array_keys(TripFacade::Types)],
			'odometer_start' => ['type' => 'integer'], 'odometer_end' => ['type' => 'integer'],
			'distance' => ['type' => 'integer', 'minimum' => 1], 'note' => ['type' => 'string'],
		];

		$tools = [
			new Tool('list_companies', 'Seznam společností', 'Společnosti, ke kterým má uživatel přístup, s rolí a daňovým nastavením.',
				['properties' => new \stdClass], false, fn(array $a, McpContext $c): array => $this->listCompanies($c)),

			new Tool('get_overview', 'Přehled společnosti', 'Neuhrazené a po splatnosti faktury a náklady, náklady za rok, otevřené objednávky.',
				['properties' => $companyId], false, fn(array $a, McpContext $c): array => $this->overview($this->company($a, $c))),

			new Tool('list_customers', 'Seznam zákazníků', 'Zákazníci společnosti, volitelně hledání podle názvu, IČO, DIČ, e-mailu, obce.',
				['properties' => $companyId + [
					'search' => ['type' => 'string'],
					'include_archived' => ['type' => 'boolean', 'default' => false],
				] + $paging], false, fn(array $a, McpContext $c): array => $this->listCustomers($a, $c)),

			new Tool('get_customer', 'Detail zákazníka', 'Všechny údaje zákazníka.',
				['properties' => ['customer_id' => ['type' => 'integer']], 'required' => ['customer_id']], false,
				fn(array $a, McpContext $c): array => self::customer($this->row('customers', $a['customer_id'] ?? null, $c))),

			new Tool('lookup_ares', 'Vyhledat v ARES', 'Údaje firmy z registru ARES podle IČO (název, DIČ, plátce DPH, sídlo).',
				['properties' => ['ico' => ['type' => 'string', 'pattern' => '^\d{8}$']], 'required' => ['ico']], false,
				fn(array $a, McpContext $c): array => $this->ares->find(self::string($a, 'ico')) ?? throw new ToolException('IČO jsem v ARES nenašel.')),

			new Tool('list_invoices', 'Seznam faktur', 'Vydané faktury. filter: unpaid | overdue | paid | cancelled; year podle data vystavení.',
				['properties' => $companyId + [
					'filter' => ['type' => 'string', 'enum' => array_values(array_filter(array_keys(InvoiceFacade::Filters)))],
					'search' => ['type' => 'string', 'description' => 'Číslo faktury nebo odběratel'],
					'year' => ['type' => 'integer'],
				] + $paging], false, fn(array $a, McpContext $c): array => $this->listInvoices($a, $c)),

			new Tool('get_invoice', 'Detail faktury', 'Faktura s položkami, rekapitulací DPH, údaji dodavatele a odběratele a navázanými objednávkami.',
				['properties' => ['invoice_id' => ['type' => 'integer']], 'required' => ['invoice_id']], false,
				fn(array $a, McpContext $c): array => $this->invoiceDetail($this->row('invoices', $a['invoice_id'] ?? null, $c))),

			new Tool('list_orders', 'Seznam objednávek', 'Přijaté objednávky. filter: open | invoiced | cancelled.',
				['properties' => $companyId + [
					'filter' => ['type' => 'string', 'enum' => array_values(array_filter(array_keys(OrderFacade::Filters)))],
					'search' => ['type' => 'string'],
				] + $paging], false, fn(array $a, McpContext $c): array => $this->listOrders($a, $c)),

			new Tool('get_order', 'Detail objednávky', 'Objednávka s položkami, fakturami, náklady a ziskem.',
				['properties' => ['order_id' => ['type' => 'integer']], 'required' => ['order_id']], false,
				fn(array $a, McpContext $c): array => $this->orderDetail($this->row('orders', $a['order_id'] ?? null, $c))),

			new Tool('list_expenses', 'Seznam nákladů', 'Náklady (přijaté doklady). filter: unpaid | overdue | paid; category viz get_expense.',
				['properties' => $companyId + [
					'filter' => ['type' => 'string', 'enum' => array_values(array_filter(array_keys(ExpenseFacade::Filters)))],
					'category' => ['type' => 'string', 'enum' => array_keys(ExpenseFacade::Categories)],
					'search' => ['type' => 'string'],
					'year' => ['type' => 'integer'],
				] + $paging], false, fn(array $a, McpContext $c): array => $this->listExpenses($a, $c)),

			new Tool('get_expense', 'Detail nákladu', 'Všechny údaje nákladu včetně částek po sazbách DPH.',
				['properties' => ['expense_id' => ['type' => 'integer']], 'required' => ['expense_id']], false,
				fn(array $a, McpContext $c): array => self::expense($this->row('expenses', $a['expense_id'] ?? null, $c), detail: true)),

			new Tool('get_vat_return', 'DPH za období', 'Přiznání k DPH a podklady kontrolního hlášení za období (YYYY-MM nebo YYYY-Qn dle nastavení).',
				['properties' => $companyId + ['period' => ['type' => 'string', 'pattern' => '^\d{4}-(0[1-9]|1[0-2]|Q[1-4])$']], 'required' => ['period']],
				false, fn(array $a, McpContext $c): array => $this->vatReturn($a, $c)),

			new Tool('get_income_tax', 'Podklad k dani z příjmů', 'Roční odhad: příjmy, výdaje po kategoriích, základ a daň.',
				['properties' => $companyId + ['year' => ['type' => 'integer']], 'required' => ['year']], false,
				fn(array $a, McpContext $c): array => $this->incomeTax($a, $c)),

			new Tool('list_vehicles', 'Seznam vozidel', 'Vozidla společnosti (služební / soukromá) se stavem tachometru.',
				['properties' => $companyId + ['archived' => ['type' => 'boolean', 'default' => false]]], false,
				fn(array $a, McpContext $c): array => $this->listVehicles($a, $c)),

			new Tool('get_vehicle', 'Detail vozidla', 'Vozidlo se stavem tachometru a uloženými sazbami náhrad po letech.',
				['properties' => ['vehicle_id' => ['type' => 'integer']], 'required' => ['vehicle_id']], false,
				fn(array $a, McpContext $c): array => $this->vehicleDetail($this->row('vehicles', $a['vehicle_id'] ?? null, $c))),

			new Tool('list_trips', 'Kniha jízd', 'Jízdy za rok (výchozí letošní), volitelně jen jednoho vozidla, se souhrnem km a náhrad.',
				['properties' => $companyId + ['vehicle_id' => ['type' => 'integer'], 'year' => ['type' => 'integer']] + $paging], false,
				fn(array $a, McpContext $c): array => $this->listTrips($a, $c)),

			new Tool('get_audit_log', 'Log změn', 'Kdo, kdy a co změnil (nejnovější první). Volitelně jen jeden záznam: entity + entity_id.',
				['properties' => $companyId + [
					'entity' => ['type' => 'string', 'enum' => array_keys(AuditLog::Entities)],
					'entity_id' => ['type' => 'integer'],
				] + $paging], false, fn(array $a, McpContext $c): array => $this->auditLogPage($a, $c)),

			// Write tools (token with write scope)
			new Tool('create_customer', 'Založit zákazníka', 'Nový zákazník. Stačí IČO – chybějící údaje se doplní z ARES.',
				['properties' => $companyId + [
					'ico' => ['type' => 'string'], 'name' => ['type' => 'string'], 'dic' => ['type' => 'string'],
					'vat_payer' => ['type' => 'boolean'], 'street' => ['type' => 'string'], 'city' => ['type' => 'string'],
					'zip' => ['type' => 'string'], 'country' => ['type' => 'string', 'default' => 'CZ'],
					'email' => ['type' => 'string'], 'phone' => ['type' => 'string'], 'contact_person' => ['type' => 'string'],
					'due_days' => ['type' => 'integer'], 'note' => ['type' => 'string'],
				]], true, fn(array $a, McpContext $c): array => $this->createCustomer($a, $c)),

			new Tool('create_invoice', 'Vystavit fakturu', 'Vystaví fakturu zákazníkovi. Bez data vystavení = dnes, bez splatnosti = dle zákazníka/společnosti.',
				['properties' => $companyId + [
					'customer_id' => ['type' => 'integer'],
					'items' => $items,
					'issue_date' => $date('Datum vystavení'),
					'taxable_date' => $date('DUZP (plátce DPH)'),
					'due_date' => $date('Datum splatnosti'),
					'payment_method' => ['type' => 'string', 'enum' => array_keys(InvoiceFacade::PaymentMethods), 'default' => 'transfer'],
					'note' => ['type' => 'string', 'description' => 'Text na faktuře'],
					'order_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Navázané objednávky'],
				], 'required' => ['customer_id', 'items']], true, fn(array $a, McpContext $c): array => $this->createInvoice($a, $c)),

			new Tool('mark_invoice_paid', 'Označit fakturu jako uhrazenou', 'Neuhrazenou fakturu označí jako uhrazenou (výchozí datum dnes).',
				['properties' => ['invoice_id' => ['type' => 'integer'], 'paid_at' => $date('Datum úhrady')], 'required' => ['invoice_id']], true,
				fn(array $a, McpContext $c): array => $this->markInvoicePaid($a, $c)),

			new Tool('create_order', 'Založit objednávku', 'Nová přijatá objednávka zákazníka.',
				['properties' => $companyId + [
					'customer_id' => ['type' => 'integer'],
					'items' => $items,
					'order_date' => $date('Datum objednávky (výchozí dnes)'),
					'delivery_date' => $date('Termín dodání'),
					'customer_reference' => ['type' => 'string', 'description' => 'Číslo objednávky zákazníka'],
					'note' => ['type' => 'string'],
				], 'required' => ['customer_id', 'items']], true, fn(array $a, McpContext $c): array => $this->createOrder($a, $c)),

			new Tool('invoice_orders', 'Vyfakturovat objednávky', 'Jednou fakturou vyfakturuje celé otevřené objednávky jednoho zákazníka.',
				['properties' => ['order_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1]], 'required' => ['order_ids']], true,
				fn(array $a, McpContext $c): array => $this->invoiceOrders($a, $c)),

			new Tool('create_expense', 'Přidat náklad', 'Nový náklad. Plátce DPH zadává base_21/vat_21, base_12/vat_12, base_0; neplátce total.',
				['properties' => $companyId + [
					'supplier_name' => ['type' => 'string'], 'supplier_ico' => ['type' => 'string'], 'supplier_dic' => ['type' => 'string'],
					'document_number' => ['type' => 'string'], 'variable_symbol' => ['type' => 'string'],
					'category' => ['type' => 'string', 'enum' => array_keys(ExpenseFacade::Categories), 'default' => 'other'],
					'description' => ['type' => 'string'],
					'issue_date' => $date('Datum vystavení (výchozí dnes)'), 'taxable_date' => $date('DUZP'), 'due_date' => $date('Splatnost'),
					'paid_at' => $date('Uhrazeno dne'),
					'payment_method' => ['type' => 'string', 'enum' => array_keys(InvoiceFacade::PaymentMethods)],
					'base_21' => ['type' => 'number'], 'vat_21' => ['type' => 'number', 'description' => 'Výchozí 21 % ze základu'],
					'base_12' => ['type' => 'number'], 'vat_12' => ['type' => 'number', 'description' => 'Výchozí 12 % ze základu'],
					'base_0' => ['type' => 'number'], 'total' => ['type' => 'number', 'description' => 'Jen u neplátce DPH'],
					'order_id' => ['type' => 'integer'], 'note' => ['type' => 'string'],
				], 'required' => ['supplier_name']], true, fn(array $a, McpContext $c): array => $this->createExpense($a, $c)),

			new Tool('mark_expense_paid', 'Označit náklad jako uhrazený', 'Nastaví datum úhrady nákladu (výchozí dnes).',
				['properties' => ['expense_id' => ['type' => 'integer'], 'paid_at' => $date('Datum úhrady')], 'required' => ['expense_id']], true,
				fn(array $a, McpContext $c): array => $this->markExpensePaid($a, $c)),

			new Tool('create_trip', 'Zapsat jízdu', 'Zápis do knihy jízd. Bez odometer_start navazuje na poslední jízdu; zadejte odometer_end nebo distance.',
				['properties' => [
					'vehicle_id' => ['type' => 'integer'],
					'trip_date' => $date('Datum jízdy (výchozí dnes)'),
					'driver' => ['type' => 'string', 'description' => 'Výchozí řidič vozidla'],
					'origin' => ['type' => 'string'], 'destination' => ['type' => 'string'],
					'purpose' => ['type' => 'string', 'description' => 'Povinné u služební jízdy'],
					'type' => ['type' => 'string', 'enum' => array_keys(TripFacade::Types), 'default' => TripFacade::TypeBusiness],
					'odometer_start' => ['type' => 'integer'], 'odometer_end' => ['type' => 'integer'],
					'distance' => ['type' => 'integer', 'minimum' => 1], 'note' => ['type' => 'string'],
				], 'required' => ['vehicle_id', 'origin', 'destination']], true,
				fn(array $a, McpContext $c): array => $this->createTrip($a, $c)),

			new Tool('update_trip', 'Upravit jízdu', 'Změní zadané údaje jízdy; ostatní zůstanou. distance přepočítá odometer_end.',
				['properties' => ['trip_id' => ['type' => 'integer']] + $tripFields, 'required' => ['trip_id']], true,
				fn(array $a, McpContext $c): array => $this->updateTrip($a, $c)),

			new Tool('delete_trip', 'Smazat jízdu', 'Nevratně smaže jízdu z knihy jízd.',
				['properties' => ['trip_id' => ['type' => 'integer']], 'required' => ['trip_id']], true,
				fn(array $a, McpContext $c): array => $this->deleteTrip($a, $c), destructive: true),

			new Tool('create_vehicle', 'Zaregistrovat vozidlo', 'Nové vozidlo. ownership: business = obchodní majetek, private = soukromé používané pro podnikání.',
				['properties' => $companyId + $vehicleFields, 'required' => ['name', 'registration']], true,
				fn(array $a, McpContext $c): array => $this->createVehicle($a, $c)),

			new Tool('update_vehicle', 'Upravit vozidlo', 'Změní zadané údaje vozidla; archived = vyřadit / obnovit.',
				['properties' => ['vehicle_id' => ['type' => 'integer']] + $vehicleFields + ['archived' => ['type' => 'boolean']], 'required' => ['vehicle_id']], true,
				fn(array $a, McpContext $c): array => $this->updateVehicle($a, $c)),

			new Tool('set_vehicle_rates', 'Nastavit sazby náhrad', 'Sazby pro soukromé vozidlo na rok: základní náhrada Kč/km a cena PHM Kč/l (kWh).',
				['properties' => [
					'vehicle_id' => ['type' => 'integer'], 'year' => ['type' => 'integer'],
					'rate_per_km' => ['type' => 'number', 'description' => 'Výchozí dle vyhlášky, je-li známa'],
					'fuel_price' => ['type' => 'number', 'description' => 'Vyhláška nebo cena z dokladu'],
				], 'required' => ['vehicle_id', 'year']], true,
				fn(array $a, McpContext $c): array => $this->setVehicleRates($a, $c)),
		];

		$result = [];
		foreach ($tools as $tool) {
			$result[$tool->name] = $tool;
		}
		return $result;
	}


	// ---- read ----

	/** @return array<string, mixed> */
	private function listCompanies(McpContext $c): array
	{
		$companies = [];
		foreach ($this->companyFacade->findByUser($c->userId) as $company) {
			$companies[] = [
				'id' => (int) $company['id'],
				'name' => $company['name'],
				'ico' => $company['ico'],
				'dic' => $company['dic'],
				'vat_payer' => (bool) $company['vat_payer'],
				'vat_period' => $company['vat_payer'] ? $company['vat_period'] : null,
				'legal_form' => $company['legal_form'],
				'role' => $this->companyFacade->getRole((int) $company['id'], $c->userId),
			];
		}
		return ['companies' => $companies];
	}


	/** @return array<string, mixed> */
	private function overview(ActiveRow $company): array
	{
		$id = (int) $company['id'];
		return [
			'company' => ['id' => $id, 'name' => $company['name']],
			'invoices' => $this->invoiceFacade->getStats($id),
			'expenses' => $this->expenseFacade->getStats($id),
			'open_orders' => $this->orderFacade->countOpen($id),
		];
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function listCustomers(array $a, McpContext $c): array
	{
		$company = $this->company($a, $c);
		$selection = $this->customerFacade->findByCompany((int) $company['id'], self::string($a, 'search'), (bool) ($a['include_archived'] ?? false));
		return $this->page($selection, $a, fn(ActiveRow $r): array => self::customer($r, detail: false));
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function listInvoices(array $a, McpContext $c): array
	{
		$company = $this->company($a, $c);
		$selection = $this->invoiceFacade->findByCompany((int) $company['id'], self::string($a, 'search'), self::string($a, 'filter'));
		if (isset($a['year'])) {
			$selection->where('YEAR(issue_date) = ?', (int) $a['year']);
		}
		return $this->page($selection, $a, self::invoice(...));
	}


	/** @return array<string, mixed> */
	private function invoiceDetail(ActiveRow $invoice): array
	{
		$doc = $this->invoiceFacade->getDocument($invoice);
		return self::invoice($invoice) + [
			'supplier' => $doc->supplier,
			'customer' => $doc->customer,
			'items' => array_map(self::item(...), $doc->items),
			'vat_recap' => array_values(array_map(fn($row): array => [
				'rate' => (int) $row->rate,
				'base' => $row->base / 100,
				'vat' => $row->vat / 100,
				'total' => $row->total / 100,
			], $doc->totals->recap)),
			'orders' => array_values(array_map(
				fn(ActiveRow $o): array => ['id' => (int) $o['id'], 'number' => $o['number']],
				$this->invoiceFacade->getOrders((int) $invoice['id'])->fetchAll(),
			)),
		];
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function listOrders(array $a, McpContext $c): array
	{
		$company = $this->company($a, $c);
		$selection = $this->orderFacade->findByCompany((int) $company['id'], self::string($a, 'search'), self::string($a, 'filter'));
		return $this->page($selection, $a, self::order(...));
	}


	/** @return array<string, mixed> */
	private function orderDetail(ActiveRow $order): array
	{
		$id = (int) $order['id'];
		$invoices = $this->orderFacade->getInvoices($id)->fetchAll();
		$expenses = $this->expenseFacade->findByOrder((int) $order['company_id'], $id)->fetchAll();
		$revenue = 0.0;
		foreach ($invoices as $invoice) {
			$revenue += $invoice['status'] === InvoiceFacade::StatusCancelled ? 0 : (float) $invoice['total_base'];
		}
		$costs = array_sum(array_map(fn(ActiveRow $e): float => (float) $e['total_base'], $expenses));

		return self::order($order) + [
			'items' => array_map(self::item(...), array_values($this->orderFacade->getItems($id)->fetchAll())),
			'invoices' => array_map(self::invoice(...), array_values($invoices)),
			'expenses' => array_map(fn(ActiveRow $e): array => self::expense($e), array_values($expenses)),
			'invoiced_total' => $this->orderFacade->getInvoicedTotal($id),
			'profit_without_vat' => ['revenue' => $revenue, 'costs' => $costs, 'profit' => $revenue - $costs],
		];
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function listExpenses(array $a, McpContext $c): array
	{
		$company = $this->company($a, $c);
		$selection = $this->expenseFacade->findByCompany(
			(int) $company['id'],
			self::string($a, 'search'),
			self::string($a, 'filter'),
			self::string($a, 'category'),
		);
		if (isset($a['year'])) {
			$selection->where('YEAR(issue_date) = ?', (int) $a['year']);
		}
		return $this->page($selection, $a, fn(ActiveRow $r): array => self::expense($r));
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function vatReturn(array $a, McpContext $c): array
	{
		$company = $this->company($a, $c);
		if (!$company['vat_payer']) {
			throw new ToolException('Společnost není plátce DPH.');
		}
		$period = TaxPeriod::fromKey(self::string($a, 'period')) ?? throw new ToolException('Neplatné období (YYYY-MM nebo YYYY-Qn).');
		if (($period->quarter !== null) !== ($company['vat_period'] === 'quarter')) {
			throw new ToolException('Společnost má zdaňovací období ' . ($company['vat_period'] === 'quarter' ? 'čtvrtletí (YYYY-Qn).' : 'měsíc (YYYY-MM).'));
		}

		$s = $this->vatFacade->summary((int) $company['id'], $period);
		$czk = VatSummary::czk(...);
		$sum = fn(array $p): array => array_map(fn(int $v): float => $v / 100, $p);
		$row = fn($r): array => ['dic' => 'CZ' . $r->dic, 'number' => $r->number, 'date' => $r->date->format('Y-m-d'),
			'base21' => $r->base21 / 100, 'vat21' => $r->vat21 / 100, 'base12' => $r->base12 / 100, 'vat12' => $r->vat12 / 100];

		return [
			'period' => $period->key(),
			'label' => $period->label(),
			'deadline' => $period->to()->modify('+24 days')->format('Y-m-d'),
			'rows' => [
				'1' => ['base' => $czk($s->outBase21), 'vat' => $czk($s->outVat21)],
				'2' => ['base' => $czk($s->outBase12), 'vat' => $czk($s->outVat12)],
				'40' => ['base' => $czk($s->inBase21), 'vat' => $czk($s->inVat21)],
				'41' => ['base' => $czk($s->inBase12), 'vat' => $czk($s->inVat12)],
				'62' => $s->outputVat(),
				'63' => $s->inputVat(),
			],
			'result' => $s->result(),
			'result_meaning' => $s->result() >= 0 ? 'vlastní daňová povinnost' : 'nadměrný odpočet',
			'control_statement' => [
				'A4' => array_map($row, $s->a4), 'A5' => $sum($s->a5),
				'B2' => array_map($row, $s->b2), 'B3' => $sum($s->b3),
			],
			'invoice_count' => $s->invoiceCount,
			'expense_count' => $s->expenseCount,
			'warnings' => $s->warnings,
		];
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function incomeTax(array $a, McpContext $c): array
	{
		$s = $this->incomeTaxFacade->summary($this->company($a, $c), (int) ($a['year'] ?? 0));
		return [
			'year' => (int) ($a['year'] ?? 0),
			'basis' => $s->person ? 'OSVČ – podle data úhrady' : 'právnická osoba – podle DUZP',
			'flat_expenses_percent' => $s->flatPercent,
			'revenue' => $s->revenue,
			'unpaid_revenue' => $s->unpaidRevenue,
			'expenses_by_category' => $s->expenses,
			'actual_expenses' => $s->actualExpenses,
			'claimed_expenses' => $s->claimedExpenses,
			'base' => $s->base,
			'rounded_base' => $s->roundedBase,
			'rate_percent' => $s->rate,
			'tax' => $s->tax,
			'taxpayer_credit' => $s->credit,
			'estimated_tax' => $s->taxAfterCredit(),
			'note' => 'Odhad bez odpisů, nedaňových nákladů, dalších slev a pojištění.',
		];
	}


	// ---- write ----

	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function createCustomer(array $a, McpContext $c): array
	{
		$company = $this->company($a, $c);
		$data = array_filter($a, fn($v): bool => $v !== null && $v !== '');
		unset($data['company_id']);

		$ico = isset($data['ico']) ? CzechIdentifiers::normalizeIco((string) $data['ico']) : null;
		if ($ico !== null) {
			if (!CzechIdentifiers::isValidIco($ico)) {
				throw new ToolException('IČO není platné.');
			}
			$ares = $this->ares->find($ico);
			if ($ares) {
				$data += ['name' => $ares['name'], 'dic' => $ares['dic'], 'vat_payer' => $ares['vatPayer'],
					'street' => $ares['street'], 'city' => $ares['city'], 'zip' => $ares['zip']];
			}
			$data['ico'] = $ico;
		}
		foreach (['name' => 'název', 'street' => 'ulici', 'city' => 'obec', 'zip' => 'PSČ'] as $key => $label) {
			if (empty($data[$key])) {
				throw new ToolException("Chybí $label zákazníka (nebo zadejte IČO pro načtení z ARES).");
			}
		}
		$data += ['country' => 'CZ', 'vat_payer' => false];

		try {
			$id = $this->customerFacade->create((int) $company['id'], $data);
		} catch (DuplicateCustomerException) {
			throw new ToolException('Zákazník s tímto IČO už existuje.');
		}
		return self::customer($this->customerFacade->get((int) $company['id'], $id) ?? throw new ToolException('Zákazník se neuložil.'));
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function createInvoice(array $a, McpContext $c): array
	{
		$company = $this->company($a, $c);
		$data = [
			'customer_id' => (int) ($a['customer_id'] ?? 0),
			'issue_date' => self::date($a, 'issue_date') ?? new \DateTimeImmutable('today'),
			'taxable_date' => self::date($a, 'taxable_date'),
			'due_date' => self::date($a, 'due_date'),
			'payment_method' => self::string($a, 'payment_method') ?: 'transfer',
			'note' => self::string($a, 'note'),
		];
		if (isset($a['order_ids']) && is_array($a['order_ids'])) {
			$data['order_ids'] = array_map('intval', $a['order_ids']);
		}

		try {
			$id = $this->invoiceFacade->save((int) $company['id'], null, $data, self::items($a));
		} catch (InvoiceException $e) {
			throw new ToolException($e->getMessage());
		}
		return $this->invoiceDetail($this->invoiceFacade->get((int) $company['id'], $id) ?? throw new ToolException('Faktura se neuložila.'));
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function markInvoicePaid(array $a, McpContext $c): array
	{
		$invoice = $this->row('invoices', $a['invoice_id'] ?? null, $c);
		try {
			$this->invoiceFacade->markPaid((int) $invoice['company_id'], (int) $invoice['id'], self::date($a, 'paid_at') ?? new \DateTimeImmutable('today'));
		} catch (InvoiceException $e) {
			throw new ToolException($e->getMessage());
		}
		return self::invoice($this->row('invoices', $invoice['id'], $c));
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function createOrder(array $a, McpContext $c): array
	{
		$company = $this->company($a, $c);
		try {
			$id = $this->orderFacade->save((int) $company['id'], null, [
				'customer_id' => (int) ($a['customer_id'] ?? 0),
				'order_date' => self::date($a, 'order_date') ?? new \DateTimeImmutable('today'),
				'delivery_date' => self::date($a, 'delivery_date'),
				'customer_reference' => self::string($a, 'customer_reference'),
				'note' => self::string($a, 'note'),
			], self::items($a));
		} catch (OrderException $e) {
			throw new ToolException($e->getMessage());
		}
		return $this->orderDetail($this->orderFacade->get((int) $company['id'], $id) ?? throw new ToolException('Objednávka se neuložila.'));
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function invoiceOrders(array $a, McpContext $c): array
	{
		$ids = array_values(array_map('intval', is_array($a['order_ids'] ?? null) ? $a['order_ids'] : []));
		if (!$ids) {
			throw new ToolException('Zadejte order_ids.');
		}
		$first = $this->row('orders', $ids[0], $c);
		try {
			$invoiceId = $this->orderFacade->createInvoice((int) $first['company_id'], $ids);
		} catch (OrderException $e) {
			throw new ToolException($e->getMessage());
		}
		return $this->invoiceDetail($this->row('invoices', $invoiceId, $c));
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function createExpense(array $a, McpContext $c): array
	{
		$company = $this->company($a, $c);
		$data = $a;
		unset($data['company_id']);
		foreach (['issue_date', 'taxable_date', 'due_date', 'paid_at'] as $key) {
			$data[$key] = self::date($a, $key);
		}
		$data['issue_date'] ??= new \DateTimeImmutable('today');
		foreach ([21 => 'vat_21', 12 => 'vat_12'] as $rate => $vat) {
			$base = $a['base_' . $rate] ?? null;
			if (is_numeric($base) && !isset($a[$vat])) {
				$data[$vat] = round((float) $base * $rate / 100, 2);
			}
		}

		try {
			$id = $this->expenseFacade->save((int) $company['id'], null, $data);
		} catch (ExpenseException $e) {
			throw new ToolException($e->getMessage());
		}
		return self::expense($this->expenseFacade->get((int) $company['id'], $id) ?? throw new ToolException('Náklad se neuložil.'), detail: true);
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function markExpensePaid(array $a, McpContext $c): array
	{
		$expense = $this->row('expenses', $a['expense_id'] ?? null, $c);
		$this->expenseFacade->markPaid((int) $expense['company_id'], (int) $expense['id'], self::date($a, 'paid_at') ?? new \DateTimeImmutable('today'));
		return self::expense($this->row('expenses', $expense['id'], $c));
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function listVehicles(array $a, McpContext $c): array
	{
		$company = $this->company($a, $c);
		$items = [];
		foreach ($this->vehicleFacade->findByCompany((int) $company['id'], (bool) ($a['archived'] ?? false)) as $vehicle) {
			$items[] = self::vehicle($vehicle) + ['odometer' => $this->tripFacade->nextOdometer($vehicle)];
		}
		return ['items' => $items];
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function listTrips(array $a, McpContext $c): array
	{
		$company = $this->company($a, $c);
		$companyId = (int) $company['id'];
		$vehicleId = null;
		if (isset($a['vehicle_id'])) {
			$vehicleId = (int) ($this->vehicleFacade->get($companyId, (int) $a['vehicle_id']) ?? throw new ToolException('Vozidlo nenalezeno.'))['id'];
		}
		$year = isset($a['year']) ? (int) $a['year'] : (int) date('Y');
		$page = $this->page($this->tripFacade->find($companyId, $vehicleId, $year), $a, fn(ActiveRow $r): array => self::trip($r));
		$page['summary'] = array_map(fn(TripSummary $s): array => [
			'vehicle_id' => $s->vehicleId, 'vehicle' => $s->label, 'trips' => $s->tripCount,
			'business_km' => $s->businessKm, 'private_km' => $s->privateKm, 'business_share_percent' => $s->businessShare(),
			'compensation' => $s->privateVehicle ? [
				'basic' => $s->basicCompensation(), 'fuel' => $s->fuelCompensation(), 'total' => $s->compensation(),
				'rate_per_km' => $s->ratePerKm, 'fuel_price' => $s->fuelPrice,
			] : null,
		], $this->tripFacade->summary($companyId, $year, $vehicleId));
		return $page;
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function createTrip(array $a, McpContext $c): array
	{
		$vehicle = $this->row('vehicles', $a['vehicle_id'] ?? null, $c);
		$companyId = (int) $vehicle['company_id'];
		$start = isset($a['odometer_start']) ? (int) $a['odometer_start'] : $this->tripFacade->nextOdometer($vehicle);
		$end = isset($a['odometer_end']) ? (int) $a['odometer_end'] : (isset($a['distance']) ? $start + (int) $a['distance'] : null)
			?? throw new ToolException('Zadejte odometer_end nebo distance.');
		$driver = self::string($a, 'driver') ?: (string) $vehicle['default_driver'];
		try {
			$id = $this->tripFacade->save($companyId, null, [
				'vehicle_id' => (int) $vehicle['id'],
				'trip_date' => self::date($a, 'trip_date') ?? new \DateTimeImmutable('today'),
				'driver' => $driver,
				'origin' => self::string($a, 'origin'),
				'destination' => self::string($a, 'destination'),
				'purpose' => self::string($a, 'purpose'),
				'type' => self::string($a, 'type') ?: TripFacade::TypeBusiness,
				'odometer_start' => $start,
				'odometer_end' => $end,
				'note' => self::string($a, 'note'),
			]);
		} catch (VehicleException $e) {
			throw new ToolException($e->getMessage());
		}
		return self::trip($this->tripFacade->get($companyId, $id) ?? throw new ToolException('Jízda se neuložila.'));
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function updateTrip(array $a, McpContext $c): array
	{
		$trip = $this->row('trips', $a['trip_id'] ?? null, $c);
		$companyId = (int) $trip['company_id'];
		$data = $trip->toArray();
		foreach (['driver', 'origin', 'destination', 'purpose', 'type', 'note'] as $key) {
			if (array_key_exists($key, $a)) {
				$data[$key] = self::string($a, $key);
			}
		}
		if (isset($a['vehicle_id'])) {
			$data['vehicle_id'] = (int) $this->row('vehicles', $a['vehicle_id'], $c)['id'];
		}
		$data['trip_date'] = self::date($a, 'trip_date') ?? $data['trip_date'];
		foreach (['odometer_start', 'odometer_end'] as $key) {
			if (isset($a[$key])) {
				$data[$key] = (int) $a[$key];
			}
		}
		if (isset($a['distance'])) {
			$data['odometer_end'] = (int) $data['odometer_start'] + (int) $a['distance'];
		}
		try {
			$this->tripFacade->save($companyId, (int) $trip['id'], $data);
		} catch (VehicleException $e) {
			throw new ToolException($e->getMessage());
		}
		return self::trip($this->row('trips', $trip['id'], $c));
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function deleteTrip(array $a, McpContext $c): array
	{
		$trip = $this->row('trips', $a['trip_id'] ?? null, $c);
		$this->tripFacade->delete((int) $trip['company_id'], (int) $trip['id']);
		return ['deleted' => self::trip($trip)];
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function createVehicle(array $a, McpContext $c): array
	{
		$company = $this->company($a, $c);
		try {
			$id = $this->vehicleFacade->create((int) $company['id'], self::vehicleData($a) + [
				'ownership' => VehicleFacade::OwnershipBusiness,
				'fuel' => 'petrol',
				'odometer_initial' => 0,
			]);
		} catch (VehicleException $e) {
			throw new ToolException($e->getMessage());
		}
		return $this->vehicleDetail($this->row('vehicles', $id, $c));
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function updateVehicle(array $a, McpContext $c): array
	{
		$vehicle = $this->row('vehicles', $a['vehicle_id'] ?? null, $c);
		$companyId = (int) $vehicle['company_id'];
		try {
			$data = self::vehicleData($a);
			if ($data) {
				$this->vehicleFacade->update($companyId, (int) $vehicle['id'], $data);
			}
		} catch (VehicleException $e) {
			throw new ToolException($e->getMessage());
		}
		if (isset($a['archived'])) {
			$this->vehicleFacade->setArchived($companyId, (int) $vehicle['id'], (bool) $a['archived']);
		}
		return $this->vehicleDetail($this->row('vehicles', $vehicle['id'], $c));
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function setVehicleRates(array $a, McpContext $c): array
	{
		$vehicle = $this->row('vehicles', $a['vehicle_id'] ?? null, $c);
		$year = (int) ($a['year'] ?? 0);
		if ($year < 2000 || $year > 2100) {
			throw new ToolException('Neplatný rok.');
		}
		$current = $this->vehicleFacade->getRates($vehicle, $year);
		$rate = is_numeric($a['rate_per_km'] ?? null) ? (float) $a['rate_per_km'] : $current['rate_per_km']
			?? throw new ToolException("Pro rok $year neznám sazbu základní náhrady – zadejte rate_per_km.");
		$fuel = is_numeric($a['fuel_price'] ?? null) ? (float) $a['fuel_price'] : $current['fuel_price'];
		if ($rate < 0 || $rate > 100 || ($fuel !== null && ($fuel < 0 || $fuel > 1000))) {
			throw new ToolException('Sazba musí být 0–100 Kč/km, cena PHM 0–1000 Kč.');
		}
		$this->vehicleFacade->saveRates((int) $vehicle['company_id'], (int) $vehicle['id'], $year, $rate, $fuel);
		return $this->vehicleDetail($vehicle);
	}


	/** @return array<string, mixed> */
	private function vehicleDetail(ActiveRow $vehicle): array
	{
		$rates = [];
		foreach ($this->vehicleFacade->findRates((int) $vehicle['id']) as $row) {
			$rates[] = [
				'year' => (int) $row['year'],
				'rate_per_km' => (float) $row['rate_per_km'],
				'fuel_price' => $row['fuel_price'] === null ? null : (float) $row['fuel_price'],
			];
		}
		return self::vehicle($vehicle) + [
			'odometer_initial' => (int) $vehicle['odometer_initial'],
			'in_use_from' => self::dateOut($vehicle['in_use_from']),
			'note' => $vehicle['note'],
			'odometer' => $this->tripFacade->nextOdometer($vehicle),
			'rates' => $rates,
		];
	}


	/**
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private function auditLogPage(array $a, McpContext $c): array
	{
		$company = $this->company($a, $c);
		$entity = self::string($a, 'entity') ?: null;
		$selection = $this->auditLog->findByCompany((int) $company['id'], $entity);
		if (isset($a['entity_id'])) {
			$selection->where('entity_id', (int) $a['entity_id']);
		}
		return $this->page($selection, $a, fn(ActiveRow $r): array => [
			'id' => (int) $r['id'],
			'time' => $r['created_at'] instanceof \DateTimeInterface ? $r['created_at']->format('Y-m-d H:i:s') : null,
			'user' => $r['user_name'],
			'source' => $r['source'],
			'entity' => $r['entity'],
			'entity_id' => $r['entity_id'],
			'label' => $r['label'],
			'action' => $r['action'],
			'changes' => AuditLog::getChanges($r),
		]);
	}


	// ---- helpers ----

	/**
	 * Vehicle columns present in the arguments, validated.
	 * @param array<string, mixed> $a
	 * @return array<string, mixed>
	 */
	private static function vehicleData(array $a): array
	{
		$data = [];
		foreach (['name', 'registration', 'vin', 'default_driver', 'note'] as $key) {
			if (array_key_exists($key, $a)) {
				$data[$key] = self::string($a, $key);
			}
		}
		foreach (['name' => 'název', 'registration' => 'SPZ'] as $key => $label) {
			if (array_key_exists($key, $data) && $data[$key] === '') {
				throw new ToolException("Vyplňte $label vozidla.");
			}
		}
		if (($data['vin'] ?? '') !== '' && !preg_match('~^[A-HJ-NPR-Z0-9]{17}$~i', (string) $data['vin'])) {
			throw new ToolException('VIN má 17 znaků (písmena a číslice).');
		}
		if (isset($a['ownership'])) {
			$data['ownership'] = isset(VehicleFacade::Ownerships[self::string($a, 'ownership')])
				? self::string($a, 'ownership')
				: throw new ToolException('ownership: business nebo private.');
		}
		if (isset($a['fuel'])) {
			$data['fuel'] = isset(VehicleFacade::Fuels[self::string($a, 'fuel')])
				? self::string($a, 'fuel')
				: throw new ToolException('Neznámé palivo.');
		}
		if (array_key_exists('consumption', $a)) {
			$consumption = is_numeric($a['consumption']) ? (float) $a['consumption'] : null;
			if ($consumption !== null && ($consumption < 0 || $consumption > 100)) {
				throw new ToolException('Spotřeba musí být 0–100.');
			}
			$data['consumption'] = $consumption;
		}
		if (isset($a['odometer_initial'])) {
			$data['odometer_initial'] = max(0, (int) $a['odometer_initial']);
		}
		if (array_key_exists('in_use_from', $a)) {
			$data['in_use_from'] = self::date($a, 'in_use_from');
		}
		return $data;
	}



	/** @param array<string, mixed> $a */
	private function company(array $a, McpContext $c): ActiveRow
	{
		if (isset($a['company_id'])) {
			return $this->companyFacade->getForUser((int) $a['company_id'], $c->userId)
				?? throw new ToolException('Společnost nenalezena nebo k ní nemáte přístup.');
		}
		$companies = $this->companyFacade->findByUser($c->userId)->fetchAll();
		if (count($companies) !== 1) {
			throw new ToolException(count($companies) ? 'Uživatel má více společností – zadejte company_id (viz list_companies).' : 'Uživatel nemá žádnou společnost.');
		}
		return reset($companies);
	}


	/** A row of a company-scoped table, only within the user's companies. */
	private function row(string $table, mixed $id, McpContext $c): ActiveRow
	{
		$companyIds = array_keys($this->companyFacade->findByUser($c->userId)->fetchPairs('id', 'id'));
		return $this->database->table($table)
			->where('id', is_numeric($id) ? (int) $id : 0)
			->where('company_id', $companyIds ?: [0])
			->fetch()
			?? throw new ToolException('Záznam nenalezen nebo k němu nemáte přístup.');
	}


	/**
	 * @param Selection<ActiveRow> $selection
	 * @param array<string, mixed> $a
	 * @param callable(ActiveRow): array<string, mixed> $map
	 * @return array<string, mixed>
	 */
	private function page(Selection $selection, array $a, callable $map): array
	{
		$limit = max(1, min(self::MaxLimit, (int) ($a['limit'] ?? 50)));
		$offset = max(0, (int) ($a['offset'] ?? 0));
		$total = (clone $selection)->count('*');
		$items = array_map($map, array_values($selection->limit($limit, $offset)->fetchAll()));
		return ['total' => $total, 'offset' => $offset, 'items' => $items];
	}


	/**
	 * @param array<string, mixed> $a
	 * @return list<array<string, mixed>>
	 */
	private static function items(array $a): array
	{
		$items = [];
		foreach (is_array($a['items'] ?? null) ? $a['items'] : [] as $item) {
			if (!is_array($item) || trim((string) ($item['description'] ?? '')) === '' || !is_numeric($item['unit_price'] ?? null)) {
				throw new ToolException('Každá položka potřebuje description a unit_price.');
			}
			$items[] = [
				'description' => (string) $item['description'],
				'quantity' => is_numeric($item['quantity'] ?? null) ? (float) $item['quantity'] : 1.0,
				'unit' => (string) ($item['unit'] ?? ''),
				'unit_price' => (float) $item['unit_price'],
				'vat_rate' => (int) ($item['vat_rate'] ?? 21),
			];
		}
		return $items;
	}


	/** @param array<string, mixed> $a */
	private static function string(array $a, string $key): string
	{
		return is_scalar($a[$key] ?? null) ? trim((string) $a[$key]) : '';
	}


	/** @param array<string, mixed> $a */
	private static function date(array $a, string $key): ?\DateTimeImmutable
	{
		$value = self::string($a, $key);
		if ($value === '') {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
		return $date ?: throw new ToolException("Neplatné datum $key (očekávám YYYY-MM-DD).");
	}


	private static function dateOut(mixed $value): ?string
	{
		return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : null;
	}


	/** @return array<string, mixed> */
	private static function vehicle(ActiveRow $r): array
	{
		return [
			'id' => (int) $r['id'], 'company_id' => (int) $r['company_id'], 'name' => $r['name'], 'registration' => $r['registration'],
			'vin' => $r['vin'], 'ownership' => $r['ownership'], 'fuel' => $r['fuel'],
			'consumption' => $r['consumption'] === null ? null : (float) $r['consumption'],
			'default_driver' => $r['default_driver'], 'archived' => $r['archived_at'] !== null,
		];
	}


	/** @return array<string, mixed> */
	private static function trip(ActiveRow $r): array
	{
		return [
			'id' => (int) $r['id'], 'vehicle_id' => (int) $r['vehicle_id'], 'trip_date' => self::dateOut($r['trip_date']),
			'driver' => $r['driver'], 'origin' => $r['origin'], 'destination' => $r['destination'], 'purpose' => $r['purpose'],
			'type' => $r['type'], 'odometer_start' => (int) $r['odometer_start'], 'odometer_end' => (int) $r['odometer_end'],
			'distance' => (int) $r['distance'], 'note' => $r['note'],
		];
	}


	/** @return array<string, mixed> */
	private static function customer(ActiveRow $r, bool $detail = true): array
	{
		$data = [
			'id' => (int) $r['id'], 'company_id' => (int) $r['company_id'], 'name' => $r['name'], 'ico' => $r['ico'], 'dic' => $r['dic'],
			'vat_payer' => (bool) $r['vat_payer'], 'city' => $r['city'], 'email' => $r['email'],
			'archived' => $r['archived_at'] !== null,
		];
		if ($detail) {
			$data += array_intersect_key($r->toArray(), array_flip([
				'street', 'zip', 'country', 'phone', 'contact_person', 'due_days', 'note',
				'delivery_name', 'delivery_street', 'delivery_city', 'delivery_zip', 'delivery_country',
			]));
		}
		return $data;
	}


	/** @return array<string, mixed> */
	private static function invoice(ActiveRow $r): array
	{
		return [
			'id' => (int) $r['id'], 'company_id' => (int) $r['company_id'], 'number' => $r['number'], 'variable_symbol' => $r['variable_symbol'],
			'status' => $r['status'], 'overdue' => InvoiceFacade::isOverdue($r),
			'customer_id' => $r['customer_id'], 'customer_name' => $r['customer_name'],
			'issue_date' => self::dateOut($r['issue_date']), 'taxable_date' => self::dateOut($r['taxable_date']),
			'due_date' => self::dateOut($r['due_date']), 'paid_at' => self::dateOut($r['paid_at']),
			'payment_method' => $r['payment_method'], 'currency' => $r['currency'], 'vat_payer' => (bool) $r['vat_payer'],
			'total_base' => (float) $r['total_base'], 'total_vat' => (float) $r['total_vat'], 'total' => (float) $r['total'],
			'note' => $r['note'],
		];
	}


	/** @return array<string, mixed> */
	private static function order(ActiveRow $r): array
	{
		return [
			'id' => (int) $r['id'], 'company_id' => (int) $r['company_id'], 'number' => $r['number'], 'status' => $r['status'],
			'customer_id' => $r['customer_id'], 'customer_name' => $r['customer_name'], 'customer_reference' => $r['customer_reference'],
			'order_date' => self::dateOut($r['order_date']), 'delivery_date' => self::dateOut($r['delivery_date']),
			'total_base' => (float) $r['total_base'], 'total' => (float) $r['total'], 'note' => $r['note'],
		];
	}


	/** @return array<string, mixed> */
	private static function expense(ActiveRow $r, bool $detail = false): array
	{
		$data = [
			'id' => (int) $r['id'], 'company_id' => (int) $r['company_id'], 'number' => $r['number'],
			'supplier_name' => $r['supplier_name'], 'document_number' => $r['document_number'],
			'category' => $r['category'], 'category_label' => ExpenseFacade::Categories[$r['category']] ?? null,
			'description' => $r['description'], 'issue_date' => self::dateOut($r['issue_date']),
			'due_date' => self::dateOut($r['due_date']), 'paid_at' => self::dateOut($r['paid_at']),
			'overdue' => ExpenseFacade::isOverdue($r), 'order_id' => $r['order_id'],
			'total_base' => (float) $r['total_base'], 'total' => (float) $r['total'], 'has_attachment' => $r['attachment'] !== null,
		];
		if ($detail) {
			$data += [
				'supplier_ico' => $r['supplier_ico'], 'supplier_dic' => $r['supplier_dic'], 'variable_symbol' => $r['variable_symbol'],
				'taxable_date' => self::dateOut($r['taxable_date']), 'payment_method' => $r['payment_method'],
				'base_21' => (float) $r['base_21'], 'vat_21' => (float) $r['vat_21'], 'base_12' => (float) $r['base_12'],
				'vat_12' => (float) $r['vat_12'], 'base_0' => (float) $r['base_0'], 'total_vat' => (float) $r['total_vat'],
				'note' => $r['note'], 'categories' => ExpenseFacade::Categories,
			];
		}
		return $data;
	}


	/** @return array<string, mixed> */
	private static function item(ActiveRow $r): array
	{
		return [
			'description' => $r['description'], 'quantity' => (float) $r['quantity'], 'unit' => $r['unit'],
			'unit_price' => (float) $r['unit_price'], 'vat_rate' => (float) $r['vat_rate'], 'total_base' => (float) $r['total_base'],
		];
	}
}
