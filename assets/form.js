/* INSPIRE Contact Form: sends without reloading the page. Without this script the form still works. */
(() => {
	'use strict';

	const show = (el, text) => {
		el.textContent = text;
		el.hidden = !text;
	};

	const setup = (form) => {
		const box = form.querySelector('.icf__message');
		const button = form.querySelector('.icf__button');
		let busy = false;

		const showErrors = (errors) => {
			let first = null;
			form.querySelectorAll('[data-icf-field]').forEach((field) => {
				const text = errors[field.dataset.icfField] || '';
				show(field.querySelector('.icf__error'), text);
				const group = field.querySelector('fieldset');
				const control = field.querySelector('input, select, textarea');
				(group || control).toggleAttribute('aria-invalid', false);
				if (text) {
					(group || control).setAttribute('aria-invalid', 'true');
					first = first || control;
				}
			});
			return first;
		};

		const send = async (isRetry) => {
			const data = new FormData(form);
			data.set('icf_js', '1');
			const response = await fetch(location.origin + location.pathname + location.search, { // origin first: a path starting // must not leave this site
				method: 'POST',
				body: data,
				credentials: 'same-origin',
				headers: { Accept: 'application/json' },
			});
			const result = await response.json();
			if (result.token) form.elements.icf_token.value = result.token;
			if (result.nonce) form.elements.icf_nonce.value = result.nonce;
			// An old or cached page: the reply carried fresh codes, so try once more quietly.
			return result.retry && !isRetry ? send(true) : result;
		};

		form.addEventListener('submit', async (event) => {
			event.preventDefault();
			if (busy) return;
			busy = true;
			button.disabled = true;
			show(box, '');
			try {
				const result = await send(false);
				if (result.ok) {
					const done = document.createElement('p');
					done.className = 'icf__message icf__message--ok';
					done.setAttribute('role', 'status');
					done.tabIndex = -1;
					done.textContent = result.message;
					form.replaceWith(done);
					done.focus();
					return;
				}
				const first = showErrors(result.errors || {});
				show(box, result.message);
				if (first) first.focus();
			} catch (e) {
				show(box, form.dataset.offline);
			}
			// A Turnstile answer works once, so ask for a new one.
			if (window.turnstile && form.querySelector('.cf-turnstile')) {
				window.turnstile.reset(form.querySelector('.cf-turnstile'));
			}
			busy = false;
			button.disabled = false;
		});
	};

	document.querySelectorAll('.icf__form').forEach(setup);
})();
