// "Načíst z ARES" next to IČO in forms with data-ares-url (customer, company).
(function () {
	document.querySelectorAll('form[data-ares-url]').forEach((form) => {
		const ico = form.elements.namedItem('ico');
		if (!ico) {
			return;
		}

		const button = document.createElement('button');
		button.type = 'button';
		button.className = 'button button-secondary ares-button';
		button.textContent = 'Načíst z ARES';
		const status = document.createElement('small');
		status.className = 'ares-status';
		ico.insertAdjacentElement('afterend', button);
		button.insertAdjacentElement('afterend', status);

		const set = (name, value, overwrite) => {
			const el = form.elements.namedItem(name);
			if (!el || value === null || value === undefined) {
				return false;
			}
			if (el.type === 'checkbox') {
				if (overwrite || !el.checked) {
					el.checked = Boolean(value);
					el.dispatchEvent(new Event('change', { bubbles: true }));
				}
				return true;
			}
			if (overwrite || !el.value) {
				el.value = value;
				el.classList.add('autofilled');
				return true;
			}
			return false;
		};

		async function load(overwrite) {
			const value = ico.value.replace(/\s/g, '');
			if (!/^\d{8}$/.test(value)) {
				status.textContent = 'Zadejte osmimístné IČO.';
				return;
			}
			status.textContent = 'Hledám v ARES…';
			button.disabled = true;
			try {
				const url = new URL(form.dataset.aresUrl, window.location.href);
				url.searchParams.set('ico', value);
				const data = await (await fetch(url, { headers: { Accept: 'application/json' } })).json();
				if (data.error) {
					status.textContent = data.error;
					return;
				}
				set('name', data.name, overwrite);
				set('dic', data.dic, overwrite);
				set('vat_payer', data.vatPayer, overwrite);
				set('street', data.street, overwrite);
				set('city', data.city, overwrite);
				set('zip', data.zip, overwrite);
				set('country', 'CZ', overwrite);
				status.textContent = 'Načteno z ARES' + (data.vatPayer ? ', plátce DPH.' : ', není plátce DPH.');
			} catch (e) {
				status.textContent = 'ARES teď neodpovídá, zkuste to později.';
			} finally {
				button.disabled = false;
			}
		}

		button.addEventListener('click', () => load(true));
		// Fresh IČO in an empty form → fill automatically
		ico.addEventListener('change', () => {
			const name = form.elements.namedItem('name');
			if (name && !name.value) {
				load(false);
			}
		});
		form.addEventListener('input', (e) => e.target?.classList?.remove('autofilled'));
	});
})();
