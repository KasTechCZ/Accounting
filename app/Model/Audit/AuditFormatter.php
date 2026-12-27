<?php declare(strict_types=1);

namespace App\Model\Audit;

use App\Model\Api\ApiTokenFacade;
use App\Model\Company\CompanyFacade;
use App\Model\Expense\ExpenseFacade;
use App\Model\Invoice\InvoiceFacade;
use App\Model\Order\OrderFacade;
use App\Model\Vehicle\TripFacade;
use App\Model\Vehicle\VehicleFacade;
use Nette;


/**
 * Czech labels of logged fields and readable values for the change log.
 */
final class AuditFormatter
{
	use Nette\StaticClass;

	private const Fields = [
		'name' => 'Název / jméno', 'ico' => 'IČO', 'dic' => 'DIČ', 'vat_payer' => 'Plátce DPH',
		'street' => 'Ulice', 'city' => 'Obec', 'zip' => 'PSČ', 'country' => 'Stát',
		'delivery_name' => 'Příjemce (dodací)', 'delivery_street' => 'Ulice (dodací)', 'delivery_city' => 'Obec (dodací)',
		'delivery_zip' => 'PSČ (dodací)', 'delivery_country' => 'Stát (dodací)',
		'contact_person' => 'Kontaktní osoba', 'email' => 'E-mail', 'phone' => 'Telefon', 'web' => 'Web',
		'due_days' => 'Splatnost (dní)', 'invoice_due_days' => 'Splatnost faktur (dní)', 'note' => 'Poznámka',
		'archived_at' => 'Archivováno', 'registry_record' => 'Zápis v rejstříku',
		'bank_account' => 'Číslo účtu', 'iban' => 'IBAN', 'swift' => 'SWIFT',
		'legal_form' => 'Právní forma', 'vat_period' => 'Zdaňovací období DPH', 'tax_office' => 'Finanční úřad',
		'tax_workplace' => 'Územní pracoviště', 'nace' => 'CZ-NACE', 'flat_expenses' => 'Výdajový paušál (%)',
		'number' => 'Číslo', 'variable_symbol' => 'Variabilní symbol', 'status' => 'Stav',
		'customer_id' => 'Zákazník (ID)', 'customer_name' => 'Zákazník', 'customer_reference' => 'Číslo obj. zákazníka',
		'issue_date' => 'Datum vystavení', 'taxable_date' => 'DUZP', 'due_date' => 'Splatnost', 'paid_at' => 'Uhrazeno',
		'payment_method' => 'Způsob úhrady', 'currency' => 'Měna',
		'total_base' => 'Základ', 'total_vat' => 'DPH', 'total' => 'Celkem',
		'base_21' => 'Základ 21 %', 'vat_21' => 'DPH 21 %', 'base_12' => 'Základ 12 %', 'vat_12' => 'DPH 12 %', 'base_0' => 'Bez DPH',
		'items' => 'Položky', 'orders' => 'Objednávky', 'order_date' => 'Datum objednávky', 'delivery_date' => 'Termín dodání',
		'order_id' => 'Objednávka (ID)', 'supplier_name' => 'Dodavatel', 'supplier_ico' => 'IČO dodavatele',
		'supplier_dic' => 'DIČ dodavatele', 'document_number' => 'Číslo dokladu', 'category' => 'Kategorie',
		'description' => 'Popis', 'attachment_name' => 'Příloha',
		'registration' => 'SPZ', 'vin' => 'VIN', 'ownership' => 'Vlastnictví', 'fuel' => 'Palivo',
		'consumption' => 'Spotřeba / 100 km', 'odometer_initial' => 'Tachometr při zařazení', 'in_use_from' => 'Používáno od',
		'default_driver' => 'Výchozí řidič', 'vehicle_id' => 'Vozidlo (ID)', 'trip_date' => 'Datum jízdy', 'driver' => 'Řidič',
		'origin' => 'Odkud', 'destination' => 'Kam', 'purpose' => 'Účel', 'type' => 'Druh jízdy',
		'odometer_start' => 'Tachometr začátek', 'odometer_end' => 'Tachometr konec', 'distance' => 'Km',
		'year' => 'Rok', 'rate_per_km' => 'Základní náhrada (Kč/km)', 'fuel_price' => 'Cena PHM',
		'user' => 'Uživatel', 'role' => 'Role', 'password' => 'Heslo', 'token_hint' => 'Token', 'scope' => 'Oprávnění',
	];

	private const InvoiceStatuses = [
		InvoiceFacade::StatusIssued => 'vystavena',
		InvoiceFacade::StatusPaid => 'uhrazena',
		InvoiceFacade::StatusCancelled => 'stornována',
	];


	public static function field(string $field): string
	{
		return self::Fields[$field] ?? $field;
	}


	public static function value(string $entity, string $field, mixed $value): string
	{
		if ($value === null) {
			return '–';
		}
		if (is_array($value)) {
			return implode(', ', array_map(fn(mixed $v): string => is_scalar($v) ? (string) $v : '', $value));
		}

		$map = match ($field) {
			'status' => $entity === 'order' ? OrderFacade::Statuses : self::InvoiceStatuses,
			'vat_payer' => [0 => 'ne', 1 => 'ano'],
			'payment_method' => InvoiceFacade::PaymentMethods,
			'category' => ExpenseFacade::Categories,
			'ownership' => VehicleFacade::Ownerships,
			'fuel' => VehicleFacade::Fuels,
			'type' => TripFacade::Types,
			'role' => CompanyFacade::Roles,
			'legal_form' => CompanyFacade::LegalForms,
			'vat_period' => CompanyFacade::VatPeriods,
			'scope' => ApiTokenFacade::Scopes,
			default => [],
		};
		$key = is_int($value) || is_string($value) ? $value : null;
		if ($key !== null && isset($map[$key])) {
			return (string) $map[$key];
		}

		if (is_string($value) && preg_match('~^(\d{4})-(\d{2})-(\d{2})( \d{2}:\d{2})?~', $value, $m)) {
			return (int) $m[3] . '. ' . (int) $m[2] . '. ' . $m[1] . ($m[4] ?? '');
		}
		if (is_float($value)) {
			return number_format($value, 2, ',', ' ');
		}
		return is_scalar($value) ? (string) $value : '';
	}


	/**
	 * Removed and added lines of a list field (items, linked orders).
	 * @return array{list<string>, list<string>}
	 */
	public static function listDiff(mixed $old, mixed $new): array
	{
		$old = is_array($old) ? array_map('strval', $old) : [];
		$new = is_array($new) ? array_map('strval', $new) : [];
		return [array_values(array_diff($old, $new)), array_values(array_diff($new, $old))];
	}
}
