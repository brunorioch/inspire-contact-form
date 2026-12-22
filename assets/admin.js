/* INSPIRE Contact Form: add, remove and reorder fields on the settings page. */
(() => {
	'use strict';
	const list = document.getElementById('icf-rows');
	const template = document.getElementById('icf-row-template');
	const add = document.getElementById('icf-add');
	if (!list || !template || !add) return;
	let next = list.children.length;

	const refresh = () => {
		[...list.children].forEach((row) => {
			const type = row.querySelector('[data-icf-type]').value;
			row.querySelector('[data-icf-options]').hidden = !['select', 'radio'].includes(type);
			row.querySelector('[data-icf-placeholder]').style.visibility = ['checkbox', 'radio'].includes(type) ? 'hidden' : '';
			row.querySelector('[data-icf-move="-1"]').disabled = !row.previousElementSibling;
			row.querySelector('[data-icf-move="1"]').disabled = !row.nextElementSibling;
		});
		add.disabled = list.children.length >= Number(list.dataset.max);
	};

	add.addEventListener('click', () => {
		const row = template.content.firstElementChild.cloneNode(true);
		row.querySelectorAll('[name]').forEach((el) => { el.name = el.name.replace('__i__', String(next)); });
		next++;
		list.append(row);
		refresh();
		row.querySelector('[data-icf-label]').focus();
	});

	list.addEventListener('click', (event) => {
		const button = event.target.closest('button');
		const row = button && button.closest('.icf-row');
		if (!row) return;
		if (button.hasAttribute('data-icf-remove')) {
			row.remove();
			add.focus();
		} else if (button.dataset.icfMove === '-1' && row.previousElementSibling) {
			row.previousElementSibling.before(row);
			button.focus();
		} else if (button.dataset.icfMove === '1' && row.nextElementSibling) {
			row.nextElementSibling.after(row);
			button.focus();
		}
		refresh();
	});
	list.addEventListener('change', refresh);
	refresh();
})();
