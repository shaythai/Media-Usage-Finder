/* global MediaUsageFinder */
(() => {
	'use strict';

	const { ajaxUrl, action, nonce, strings } = MediaUsageFinder;

	function element(tag, className, text) {
		const node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (text) {
			node.textContent = text;
		}
		return node;
	}

	function addResult(list, result) {
		const item = element('li', 'media-usage-finder-result');
		const title = element('span', 'media-usage-finder-result-title', result.title);

		if (result.url) {
			const url = new URL(result.url, location.href);
			if (url.protocol === 'https:' || url.protocol === 'http:') {
				const link = element('a', '', result.title);
				link.href = url.href;
				link.target = '_blank';
				link.rel = 'noopener noreferrer';
				link.className = title.className;
				item.append(link);
			}
		}
		if (!item.firstChild) {
			item.append(title);
		}

		const details = [result.type, result.status, result.site].filter(Boolean);
		item.append(element('span', 'media-usage-finder-result-meta', details.join(' · ')));
		list.append(item);
	}

	async function search(attachment, list, status, signal) {
		let cursor = { site: 0, after: 0 };
		try {
			do {
				const response = await fetch(ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					body: new URLSearchParams({ action, nonce, attachment, ...cursor }),
					signal,
				});
				if (!response.ok) {
					throw new Error('Lookup failed');
				}
				const result = await response.json();
				if (!result.success) {
					throw new Error('Lookup failed');
				}
				if (signal.aborted) {
					return;
				}
				for (const entry of result.data.results) {
					addResult(list, entry);
				}
				cursor = result.data.next;
			} while (cursor);

			status.textContent = list.childElementCount ? strings.done : strings.empty;
			if (list.childElementCount) {
				status.classList.add('screen-reader-text');
			}
		} catch (error) {
			if (!signal.aborted) {
				status.textContent = strings.error;
			}
		}
	}

	function openDialog(trigger) {
		if (document.getElementById('media-usage-finder-dialog')) {
			return;
		}

		const controller = new AbortController();
		const dialog = element('dialog', 'media-usage-finder-dialog');
		dialog.id = 'media-usage-finder-dialog';
		dialog.setAttribute('aria-labelledby', 'media-usage-finder-heading');

		const header = element('header', 'media-usage-finder-header');
		const title = element('h2', '', strings.title);
		title.id = 'media-usage-finder-heading';
		const close = element('button', 'button', strings.close);
		close.type = 'button';
		close.autofocus = true;
		header.append(title, close);

		const body = element('div', 'media-usage-finder-body');
		const list = element('ul', 'media-usage-finder-results');
		const status = element('p', 'media-usage-finder-status', strings.searching);
		status.setAttribute('role', 'status');
		body.append(list, status);
		dialog.append(header, body);

		close.addEventListener('click', () => dialog.close());
		dialog.addEventListener('keydown', (event) => {
			if (['Escape', 'ArrowLeft', 'ArrowRight'].includes(event.key)) {
				event.stopPropagation();
			}
		});
		dialog.addEventListener('click', (event) => {
			if (event.target === dialog) {
				const box = dialog.getBoundingClientRect();
				if (event.clientX < box.left || event.clientX > box.right ||
					event.clientY < box.top || event.clientY > box.bottom) {
					dialog.close();
				}
			}
		});
		dialog.addEventListener('close', () => {
			controller.abort();
			dialog.remove();
			if (trigger.isConnected) {
				trigger.focus();
			}
		}, { once: true });

		document.body.append(dialog);
		dialog.showModal();
		close.focus();
		search(trigger.dataset.attachmentId, list, status, controller.signal);
	}

	document.addEventListener('click', (event) => {
		const trigger = event.target.closest('.media-usage-finder-link');
		if (trigger) {
			event.preventDefault();
			openDialog(trigger);
		}
	});
})();
