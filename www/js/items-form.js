// Invoice and order forms: add/remove item rows and live totals. The server recalculates everything on save.
(function () {
	const form = document.querySelector('form.items-form');
	if (!form) {
		return;
	}

	const tbody = form.querySelector('[data-items] tbody');
	const vatPayer = form.dataset.vatPayer === '1';
	const money = new Intl.NumberFormat('cs-CZ', { style: 'currency', currency: 'CZK' });

	const parse = (input) => {
		const value = parseFloat(String(input?.value ?? '').replace(/\s/g, '').replace(',', '.'));
		return Number.isFinite(value) ? value : 0;
	};
	const field = (row, name) => row.querySelector(`[name$="[${name}]"]`);

	function nextIndex() {
		let max = -1;
		tbody.querySelectorAll('[data-item] [name^="items["]').forEach((el) => {
			const match = el.name.match(/^items\[(\d+)\]/);
			if (match) {
				max = Math.max(max, Number(match[1]));
			}
		});
		return max + 1;
	}

	function addRow() {
		const rows = tbody.querySelectorAll('[data-item]');
		const template = rows[rows.length - 1];
		const index = nextIndex();
		const row = template.cloneNode(true);

		row.querySelectorAll('[name]').forEach((el) => {
			el.name = el.name.replace(/^items\[\d+\]/, `items[${index}]`);
			if (el.id) {
				el.id = el.id.replace(/-items-\d+-/, `-items-${index}-`);
			}
			if (el.tagName === 'SELECT') {
				el.selectedIndex = 0;
			} else {
				el.value = el.name.endsWith('[quantity]') ? '1' : '';
			}
		});
		row.querySelectorAll('.error').forEach((el) => el.remove());

		tbody.appendChild(row);
		field(row, 'description')?.focus();
		recalculate();
	}

	function removeRow(row) {
		if (tbody.querySelectorAll('[data-item]').length > 1) {
			row.remove();
		} else {
			row.querySelectorAll('input').forEach((el) => {
				el.value = el.name.endsWith('[quantity]') ? '1' : '';
			});
		}
		recalculate();
	}

	function recalculate() {
		const recap = {};
		tbody.querySelectorAll('[data-item]').forEach((row) => {
			const base = Math.round(parse(field(row, 'quantity')) * parse(field(row, 'unit_price')) * 100) / 100;
			const rate = vatPayer ? parse(field(row, 'vat_rate')) : 0;
			const cell = row.querySelector('[data-row-total]');
			if (cell) {
				cell.textContent = field(row, 'description')?.value.trim() ? money.format(base) : '';
			}
			recap[rate] = (recap[rate] ?? 0) + base;
		});

		let base = 0;
		let vat = 0;
		for (const [rate, sum] of Object.entries(recap)) {
			base += sum;
			vat += Math.round(sum * Number(rate)) / 100;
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

	form.querySelector('[data-add-item]')?.addEventListener('click', addRow);
	tbody.addEventListener('click', (e) => {
		const button = e.target.closest('[data-remove-item]');
		if (button) {
			removeRow(button.closest('[data-item]'));
		}
	});
	tbody.addEventListener('input', recalculate);
	tbody.addEventListener('change', recalculate);
	recalculate();
})();
