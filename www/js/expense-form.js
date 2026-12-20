// Expense form: supplier autofill, VAT from base and live totals. The server recalculates totals on save.
(function () {
	const form = document.querySelector('form.expense-form');
	if (!form) {
		return;
	}

	const money = new Intl.NumberFormat('cs-CZ', { style: 'currency', currency: 'CZK' });
	const num = (el) => {
		const value = parseFloat(String(el?.value ?? '').replace(/\s/g, '').replace(',', '.'));
		return Number.isFinite(value) ? value : 0;
	};
	const field = (name) => form.elements.namedItem(name);

	// Supplier autofill from previous expenses
	let suppliers = {};
	try {
		suppliers = JSON.parse(form.dataset.suppliers || '{}');
	} catch (e) {}
	field('supplier_name')?.addEventListener('change', (e) => {
		const known = suppliers[e.target.value];
		if (!known) {
			return;
		}
		for (const [name, value] of [['supplier_ico', known.ico], ['supplier_dic', known.dic]]) {
			const input = field(name);
			if (input && !input.value && value) {
				input.value = value;
			}
		}
	});

	// VAT follows the base until the user edits it
	form.querySelectorAll('[data-vat-for]').forEach((vat) => {
		const base = field(vat.dataset.vatFor);
		const rate = Number(base?.dataset.rate || 0);
		vat.addEventListener('input', () => (vat.dataset.touched = '1'));
		base?.addEventListener('input', () => {
			if (!vat.dataset.touched || !vat.value) {
				vat.dataset.touched = '';
				vat.value = base.value === '' ? '' : (Math.round(num(base) * rate) / 100).toFixed(2);
			}
		});
	});

	function recalculate() {
		let base = 0;
		let vat = 0;
		if (form.dataset.vatPayer === '1') {
			form.querySelectorAll('[data-rate]').forEach((el) => (base += num(el)));
			form.querySelectorAll('[data-vat-for]').forEach((el) => (vat += num(el)));
		} else {
			base = num(field('total'));
		}
		const set = (selector, value) => {
			const el = form.querySelector(selector);
			if (el) {
				el.textContent = money.format(value);
			}
		};
		set('[data-total-base]', base);
		set('[data-total-vat]', vat);
		set('[data-total]', base + vat);
	}

	form.addEventListener('input', recalculate);
	recalculate();
})();

// Reading the uploaded tax document: fills empty (or untouched default) fields
(function () {
	const form = document.querySelector('form.expense-form');
	const upload = form?.elements.namedItem('upload');
	const status = form?.querySelector('[data-extract-status]');
	if (!form || !upload || !status || !form.dataset.extractUrl) {
		return;
	}

	const labels = {
		supplier_name: 'dodavatel', supplier_ico: 'IČO', supplier_dic: 'DIČ', document_number: 'číslo dokladu',
		variable_symbol: 'VS', description: 'popis', issue_date: 'datum vystavení', taxable_date: 'DUZP',
		due_date: 'splatnost', base_21: 'základ 21 %', vat_21: 'DPH 21 %', base_12: 'základ 12 %',
		vat_12: 'DPH 12 %', base_0: 'osvobozeno', total: 'částka',
	};

	// Prefilled defaults (e.g. today's issue date) may be overwritten until the user edits them
	form.querySelectorAll('input').forEach((el) => {
		if (el.value && el.type !== 'file' && el.type !== 'hidden' && el.type !== 'submit') {
			el.dataset.defaultValue = el.value;
		}
	});

	const show = (html, kind) => {
		status.hidden = false;
		status.className = 'extract-status extract-' + kind;
		status.innerHTML = html;
	};
	const escape = (text) => String(text).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);

	upload.addEventListener('change', async () => {
		const file = upload.files?.[0];
		if (!file) {
			status.hidden = true;
			return;
		}
		show('Čtu doklad…', 'info');

		const body = new FormData();
		body.append('upload', file);
		let data;
		try {
			const response = await fetch(form.dataset.extractUrl, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
			data = await response.json();
		} catch (e) {
			show('Doklad se nepodařilo přečíst, vyplňte údaje ručně.', 'warning');
			return;
		}

		const filled = [];
		for (const [name, value] of Object.entries(data.fields || {})) {
			const el = form.elements.namedItem(name);
			if (!el || el.type === 'file') {
				continue;
			}
			const pristine = !el.value || el.value === el.dataset.defaultValue;
			if (!pristine) {
				continue;
			}
			el.value = typeof value === 'number' ? value.toFixed(2) : value;
			el.classList.add('autofilled');
			filled.push(labels[name] || name);
		}
		form.dispatchEvent(new Event('input'));

		const warnings = (data.warnings || []).map((w) => '<li>' + escape(w) + '</li>').join('');
		if (filled.length) {
			show('Vyčteno z <strong>' + escape(data.source) + '</strong>: ' + escape(filled.join(', ')) + '. Zkontrolujte prosím údaje.'
				+ (warnings ? '<ul>' + warnings + '</ul>' : ''), warnings ? 'warning' : 'success');
		} else {
			show((warnings ? '<ul>' + warnings + '</ul>' : 'Žádné údaje jsem nenašel.'), 'warning');
		}
	});

	form.addEventListener('input', (e) => e.target?.classList?.remove('autofilled'));
})();
