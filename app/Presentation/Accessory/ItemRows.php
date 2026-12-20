<?php declare(strict_types=1);

namespace App\Presentation\Accessory;

use App\Model\Invoice\InvoiceCalculator;
use Nette;
use Nette\Application\UI\Form;
use Nette\Database\Table\ActiveRow;
use Nette\Forms\Container;


/** Dynamic item rows (description, quantity, unit, price, VAT) shared by invoice and order forms. */
final class ItemRows
{
	use Nette\StaticClass;

	/** @param list<int|string> $keys */
	public static function add(Form $form, array $keys, bool $vatPayer): void
	{
		$items = $form->addContainer('items');
		foreach ($keys as $key) {
			self::addRow($items->addContainer($key), $vatPayer);
		}

		$form->onValidate[] = function (Form $form): void {
			if (!self::filled($form)) {
				$form->addError('Přidejte alespoň jednu položku.');
			}
		};
	}


	/**
	 * Row keys: posted ones on submit, otherwise 0..$rows-1.
	 * @return list<int|string>
	 */
	public static function keys(Nette\Http\IRequest $request, int $rows): array
	{
		$posted = $request->getPost('items');
		if (is_array($posted) && $posted) {
			return array_values(array_filter(array_keys($posted), fn($key): bool => (bool) preg_match('~^\d{1,3}$~', (string) $key)));
		}
		return range(0, max($rows, 1) - 1);
	}


	/** @return list<array<string, mixed>> rows with a description */
	public static function filled(Form $form): array
	{
		$result = [];
		$rows = $form->getUntrustedValues('array')['items'] ?? [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			if (is_array($row) && trim((string) ($row['description'] ?? '')) !== '') {
				$result[] = $row;
			}
		}
		return $result;
	}


	/**
	 * Stored item rows → form defaults.
	 * @param iterable<ActiveRow> $items
	 * @return list<array<string, mixed>>
	 */
	public static function toDefaults(iterable $items): array
	{
		$result = [];
		foreach ($items as $item) {
			$result[] = [
				'description' => $item['description'],
				'quantity' => (float) $item['quantity'],
				'unit' => $item['unit'],
				'unit_price' => (float) $item['unit_price'],
				'vat_rate' => (int) round((float) $item['vat_rate']),
			];
		}
		return $result;
	}


	private static function addRow(Container $row, bool $vatPayer): void
	{
		$description = $row->addText('description')
			->setHtmlAttribute('placeholder', 'Popis položky')
			->addRule(Form::MaxLength, null, 500);
		$row->addFloat('quantity')
			->setDefaultValue(1)
			->setHtmlAttribute('step', 'any')
			->addConditionOn($description, Form::Filled)
				->setRequired('Zadejte množství.');
		$row->addText('unit')
			->setHtmlAttribute('placeholder', 'ks')
			->addRule(Form::MaxLength, null, 20);
		$row->addFloat('unit_price')
			->setHtmlAttribute('step', 'any')
			->addConditionOn($description, Form::Filled)
				->setRequired('Zadejte cenu.');
		if ($vatPayer) {
			$row->addSelect('vat_rate', null, array_combine(InvoiceCalculator::VatRates, array_map(
				fn(int $rate): string => $rate . ' %',
				InvoiceCalculator::VatRates,
			)))->setDefaultValue(InvoiceCalculator::VatRates[0]);
		}
	}
}
