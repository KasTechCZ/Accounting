<?php declare(strict_types=1);

namespace App\Presentation\Trip;

use App\Model\Vehicle\TripFacade;
use App\Model\Vehicle\VehicleException;
use App\Model\Vehicle\VehicleFacade;
use App\Presentation\Accessory\CompanyScopedPresenter;
use Nette\Application\Attributes\Persistent;
use Nette\Application\Responses\TextResponse;
use Nette\Application\UI\Form;
use Nette\Database\Table\ActiveRow;
use Nette\Utils\Json;
use Nette\Utils\Strings;


/**
 * Trip log (kniha jízd) of the current company with yearly km summary and reimbursement.
 */
final class TripPresenter extends CompanyScopedPresenter
{
	#[Persistent]
	public ?int $vehicle = null;

	#[Persistent]
	public ?int $year = null;

	private ?ActiveRow $trip = null;


	public function __construct(
		private readonly TripFacade $tripFacade,
		private readonly VehicleFacade $vehicleFacade,
	) {
		parent::__construct();
	}


	public function renderDefault(): void
	{
		$companyId = $this->getCompanyId();
		$years = $this->tripFacade->getYears($companyId);
		$year = $this->year ?? ($years[0] ?? (int) date('Y'));
		$vehicles = $this->vehicleFacade->getOptions($companyId, $this->vehicle);
		$vehicleId = isset($vehicles[$this->vehicle ?? 0]) ? $this->vehicle : null;

		$this->template->years = $years;
		$this->template->selectedYear = $year;
		$this->template->vehicles = $vehicles;
		$this->template->selectedVehicle = $vehicleId;
		$this->template->trips = $this->tripFacade->find($companyId, $vehicleId, $year);
		$this->template->gaps = $this->tripFacade->findGaps($companyId, $vehicleId);
		$this->template->summaries = $this->tripFacade->summary($companyId, $year, $vehicleId);
		$this->template->types = TripFacade::Types;
	}


	public function actionAdd(?int $vehicleId = null): void
	{
		$companyId = $this->getCompanyId();
		$options = $this->vehicleFacade->getOptions($companyId);
		if (!$options) {
			$this->flashMessage('Nejdříve zaregistrujte vozidlo.', 'info');
			$this->redirect('Vehicle:add');
		}

		$last = $this->tripFacade->find($companyId)->order('id DESC')->fetch();
		$vehicleId = isset($options[$vehicleId ?? 0]) ? $vehicleId : ($last && isset($options[$last['vehicle_id']]) ? (int) $last['vehicle_id'] : array_key_first($options));
		$vehicle = $this->vehicleFacade->get($companyId, (int) $vehicleId);
		$this->getComponent('tripForm')->setDefaults([
			'vehicle_id' => $vehicleId,
			'trip_date' => new \DateTimeImmutable('today'),
			'driver' => $vehicle['default_driver'] ?? $last['driver'] ?? $this->getUser()->getIdentity()?->getData()['name'] ?? '',
			'odometer_start' => $vehicle ? $this->tripFacade->nextOdometer($vehicle) : 0,
		]);
	}


	public function actionEdit(int $id): void
	{
		$this->trip = $this->tripFacade->get($this->getCompanyId(), $id) ?? $this->error('Jízda nebyla nalezena.');
		$this->getComponent('tripForm')->setDefaults($this->trip->toArray());
	}


	public function renderEdit(): void
	{
		$this->template->trip = $this->trip;
		$this->showHistory('trip', (int) $this->trip?->offsetGet('id'), $this->getCompanyId());
	}


	public function handleDelete(int $id): void
	{
		$this->tripFacade->delete($this->getCompanyId(), $id);
		$this->flashMessage('Jízda byla smazána.', 'success');
		$this->redirect('default');
	}


	/** CSV of the trips filtered by the persistent vehicle and year (null = all). */
	public function actionExport(): void
	{
		$companyId = $this->getCompanyId();
		$vehicle = $this->vehicle;
		$year = $this->year;
		$vehicleRow = $vehicle !== null ? ($this->vehicleFacade->get($companyId, $vehicle) ?? $this->error('Vozidlo nebylo nalezeno.')) : null;
		$name = Strings::webalize(implode('-', array_filter([
			(string) $this->company['name'],
			'kniha-jizd',
			$vehicleRow ? (string) $vehicleRow['registration'] : null,
			(string) ($year ?? 'vse'),
		])));

		$response = $this->getHttpResponse();
		$response->setContentType('text/csv', 'utf-8');
		$response->setHeader('Content-Disposition', 'attachment; filename="' . $name . '.csv"');
		$this->sendResponse(new TextResponse($this->tripFacade->csv($companyId, $vehicle, $year)));
	}


	protected function createComponentTripForm(): Form
	{
		$companyId = $this->getCompanyId();
		$currentVehicle = $this->trip ? (int) $this->trip['vehicle_id'] : null;
		$options = $this->vehicleFacade->getOptions($companyId, $currentVehicle);

		$vehicleData = [];
		foreach (array_keys($options) as $id) {
			$vehicle = $this->vehicleFacade->get($companyId, $id);
			if ($vehicle) {
				$vehicleData[$id] = ['odometer' => $this->tripFacade->nextOdometer($vehicle), 'driver' => $vehicle['default_driver']];
			}
		}

		$form = new Form;
		$form->setHtmlAttribute('data-vehicles', Json::encode($vehicleData));
		$form->addSelect('vehicle_id', 'Vozidlo', $options)
			->setRequired();
		$form->addDate('trip_date', 'Datum')
			->setRequired('Vyplňte datum jízdy.');
		$form->addText('driver', 'Řidič')
			->setRequired('Vyplňte řidiče.')
			->addRule($form::MaxLength, null, 255);
		$form->addRadioList('type', 'Druh jízdy', TripFacade::Types)
			->setDefaultValue(TripFacade::TypeBusiness)
			->setRequired();
		$form->addText('origin', 'Odkud')
			->setRequired('Vyplňte, odkud jízda vedla.')
			->addRule($form::MaxLength, null, 255);
		$form->addText('destination', 'Kam (případně přes)')
			->setRequired('Vyplňte cíl jízdy.')
			->addRule($form::MaxLength, null, 255);
		$form->addText('purpose', 'Účel jízdy')
			->setHtmlAttribute('placeholder', 'např. jednání se zákazníkem, nákup materiálu')
			->addRule($form::MaxLength, null, 255)
			->addConditionOn($form['type'], $form::Equal, TripFacade::TypeBusiness)
				->setRequired('U služební jízdy vyplňte účel.');
		$start = $form->addInteger('odometer_start', 'Tachometr na začátku (km)')
			->setRequired()
			->addRule($form::Min, null, 0);
		$form->addInteger('odometer_end', 'Tachometr na konci (km)')
			->setRequired('Vyplňte stav tachometru na konci jízdy.')
			->addRule($form::Min, 'Stav na konci musí být vyšší než na začátku.', $start);
		$form->addInteger('distance', 'Ujeto (km)')
			->setOmitted()
			->setHtmlAttribute('min', 1)
			->setOption('description', 'Vyplňte buď konečný stav, nebo počet km – druhé se dopočítá.');
		$form->addTextArea('note', 'Poznámka')
			->setHtmlAttribute('rows', 2)
			->addRule($form::MaxLength, null, 5000);

		$form->addSubmit('send', 'Uložit');
		$form->addSubmit('sendAndNext', 'Uložit a zapsat další');
		$form->onSuccess[] = $this->tripFormSucceeded(...);
		return $form;
	}


	/** @param array<string, mixed> $data */
	private function tripFormSucceeded(Form $form, array $data): void
	{
		try {
			$this->tripFacade->save($this->getCompanyId(), $this->trip ? (int) $this->trip['id'] : null, $data);
		} catch (VehicleException $e) {
			$form->addError($e->getMessage());
			return;
		}

		$this->flashMessage('Jízda byla uložena.', 'success');
		if ($form->isSubmitted() === $form['sendAndNext']) {
			$this->redirect('add', ['vehicleId' => $data['vehicle_id']]);
		}
		$this->redirect('default', ['vehicle' => null, 'year' => null]);
	}
}
