<?php declare(strict_types=1);

namespace App\Presentation\Vehicle;

use App\Model\Vehicle\TripFacade;
use App\Model\Vehicle\VehicleException;
use App\Model\Vehicle\VehicleFacade;
use App\Presentation\Accessory\CompanyScopedPresenter;
use Nette\Application\Attributes\Persistent;
use Nette\Application\UI\Form;
use Nette\Database\Table\ActiveRow;


/**
 * Vehicles of the current company (business or private) and reimbursement rates.
 */
final class VehiclePresenter extends CompanyScopedPresenter
{
	#[Persistent]
	public bool $archived = false;

	private ?ActiveRow $vehicle = null;


	public function __construct(
		private readonly VehicleFacade $vehicleFacade,
		private readonly TripFacade $tripFacade,
	) {
		parent::__construct();
	}


	public function renderDefault(): void
	{
		$this->template->vehicles = $this->vehicleFacade->findByCompany($this->getCompanyId(), $this->archived);
		$this->template->archived = $this->archived;
		$this->template->ownerships = VehicleFacade::Ownerships;
		$this->template->fuels = VehicleFacade::Fuels;
		$this->template->tripFacade = $this->tripFacade;
	}


	public function actionEdit(int $id): void
	{
		$this->vehicle = $this->loadVehicle($id);
		$this->getComponent('vehicleForm')->setDefaults($this->vehicle->toArray());

		$year = (int) date('Y');
		$rates = $this->vehicleFacade->getRates($this->vehicle, $year);
		$this->getComponent('ratesForm')->setDefaults(['year' => $year] + $rates);
	}


	public function renderEdit(): void
	{
		$this->template->vehicle = $this->vehicle;
		$this->template->history = $this->auditLog->findByEntity($this->getCompanyId(), ['vehicle', 'vehicle_rates'], (int) $this->vehicle?->offsetGet('id'))->limit(100);
		$this->template->rates = $this->vehicleFacade->findRates((int) $this->vehicle?->offsetGet('id'));
		$this->template->nextOdometer = $this->vehicle ? $this->tripFacade->nextOdometer($this->vehicle) : 0;
		$this->template->isPrivate = $this->vehicle?->offsetGet('ownership') === VehicleFacade::OwnershipPrivate;
	}


	public function handleArchive(int $id, bool $archive = true): void
	{
		$vehicle = $this->loadVehicle($id);
		$this->vehicleFacade->setArchived($this->getCompanyId(), (int) $vehicle['id'], $archive);
		$this->flashMessage(
			sprintf($archive ? 'Vozidlo %s bylo vyřazeno.' : 'Vozidlo %s bylo obnoveno.', VehicleFacade::label($vehicle)),
			'success',
		);
		$this->redirect('default', ['archived' => false]);
	}


	protected function createComponentVehicleForm(): Form
	{
		$form = new Form;
		$form->addGroup('Vozidlo');
		$form->addText('name', 'Značka a model')
			->setRequired('Vyplňte značku a model.')
			->addRule($form::MaxLength, null, 255);
		$form->addText('registration', 'SPZ')
			->setRequired('Vyplňte SPZ.')
			->addRule($form::MaxLength, null, 20);
		$form->addText('vin', 'VIN')
			->addCondition($form::Filled)
				->addRule($form::Pattern, 'VIN má 17 znaků (písmena a číslice).', '[A-HJ-NPR-Za-hj-npr-z0-9]{17}');
		$form->addRadioList('ownership', 'Vlastnictví', VehicleFacade::Ownerships)
			->setDefaultValue(VehicleFacade::OwnershipBusiness)
			->setRequired();
		$form->addSelect('fuel', 'Palivo', VehicleFacade::Fuels)
			->setDefaultValue('petrol');
		$form->addFloat('consumption', 'Kombinovaná spotřeba dle TP (l nebo kWh / 100 km)')
			->setNullable()
			->setOption('description', 'Potřebná pro náhradu za PHM u soukromého vozidla.')
			->addCondition($form::Filled)
				->addRule($form::Range, 'Spotřeba musí být 0–100.', [0, 100]);

		$form->addGroup('Používání');
		$form->addDate('in_use_from', 'Používáno pro podnikání od');
		$form->addInteger('odometer_initial', 'Stav tachometru při zařazení (km)')
			->setDefaultValue(0)
			->setRequired()
			->addRule($form::Min, null, 0);
		$form->addText('default_driver', 'Výchozí řidič')
			->addRule($form::MaxLength, null, 255);
		$form->addTextArea('note', 'Poznámka')
			->setHtmlAttribute('rows', 3)
			->addRule($form::MaxLength, null, 5000);

		$form->setCurrentGroup(null);
		$form->addSubmit('send', 'Uložit');
		$form->onSuccess[] = $this->vehicleFormSucceeded(...);
		return $form;
	}


	protected function createComponentRatesForm(): Form
	{
		$form = new Form;
		$form->addInteger('year', 'Rok')
			->setRequired()
			->addRule($form::Range, null, [2000, 2100]);
		$form->addFloat('rate_per_km', 'Základní náhrada (Kč/km)')
			->setRequired('Vyplňte sazbu základní náhrady.')
			->addRule($form::Range, null, [0, 100]);
		$form->addFloat('fuel_price', 'Cena PHM (Kč/l, u elektřiny Kč/kWh)')
			->setNullable()
			->setOption('description', 'Průměrná cena dle vyhlášky MPSV, nebo cena z dokladu o nákupu.')
			->addCondition($form::Filled)
				->addRule($form::Range, null, [0, 1000]);
		$form->addSubmit('send', 'Uložit sazby');
		$form->onSuccess[] = function (Form $form, \stdClass $data): void {
			$id = (int) $this->vehicle?->offsetGet('id');
			$this->vehicleFacade->saveRates($this->getCompanyId(), $id, (int) $data->year, (float) $data->rate_per_km, $data->fuel_price);
			$this->flashMessage("Sazby pro rok {$data->year} byly uloženy.", 'success');
			$this->redirect('this');
		};
		return $form;
	}


	/** @param array<string, mixed> $data */
	private function vehicleFormSucceeded(Form $form, array $data): void
	{
		try {
			if ($this->vehicle) {
				$this->vehicleFacade->update($this->getCompanyId(), (int) $this->vehicle['id'], $data);
				$this->flashMessage('Vozidlo bylo uloženo.', 'success');
				$this->redirect('this');
			}
			$id = $this->vehicleFacade->create($this->getCompanyId(), $data);
		} catch (VehicleException $e) {
			$form['registration']->addError($e->getMessage());
			return;
		}
		$this->flashMessage('Vozidlo bylo zaregistrováno.', 'success');
		$this->redirect('edit', $id);
	}


	private function loadVehicle(int $id): ActiveRow
	{
		return $this->vehicleFacade->get($this->getCompanyId(), $id)
			?? $this->error('Vozidlo nebylo nalezeno.');
	}
}
