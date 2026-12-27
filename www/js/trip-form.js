// Trip form: odometer and driver follow the selected vehicle; end ↔ distance are computed from each other.
(function () {
	const form = document.querySelector('form[data-vehicles]');
	if (!form) {
		return;
	}

	const vehicles = JSON.parse(form.dataset.vehicles || '{}');
	const el = (name) => form.elements.namedItem(name);
	const vehicle = el('vehicle_id');
	const start = el('odometer_start');
	const end = el('odometer_end');
	const distance = el('distance');
	const driver = el('driver');
	const isNew = !end.value;

	const fromEnd = () => {
		const km = parseInt(end.value, 10) - parseInt(start.value, 10);
		distance.value = km > 0 ? km : '';
	};
	const fromDistance = () => {
		const km = parseInt(distance.value, 10);
		if (km > 0 && start.value !== '') {
			end.value = parseInt(start.value, 10) + km;
		}
	};

	vehicle.addEventListener('change', () => {
		const data = vehicles[vehicle.value];
		if (!isNew || !data) {
			return;
		}
		start.value = data.odometer;
		if (data.driver) {
			driver.value = data.driver;
		}
		fromDistance();
	});
	start.addEventListener('input', () => (distance.value ? fromDistance() : fromEnd()));
	end.addEventListener('input', fromEnd);
	distance.addEventListener('input', fromDistance);
	fromEnd();
})();
