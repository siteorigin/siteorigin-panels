/**
 * An in-place ZIP upgrade can finish rendering the previous installer's notice
 * after its files have been replaced. Handle just that one signed link. New
 * admin screens use a form and do not enqueue this file.
 */
(() => {
	function attach() {
		const notice = document.getElementById('siteorigin-installer-notice');
		const link = notice?.querySelector('a.siteorigin-notice-dismiss[href]');
		if (!link) return;

		const url = new URL(link.href);
		const nonce = url.searchParams.get('_wpnonce');
		if (
			url.origin !== location.origin ||
			!url.pathname.endsWith('/admin-ajax.php') ||
			url.searchParams.get('action') !== 'so_installer_dismiss' ||
			!nonce
		)
			return;

		const translate = window.wp?.i18n?.__ ?? ((text) => text);
		const button = document.createElement('button');
		button.type = 'button';
		button.className = 'siteorigin-notice-dismiss';
		button.setAttribute('aria-label', translate('Dismiss this notice.'));
		const error = document.createElement('p');
		error.setAttribute('role', 'alert');
		error.hidden = true;
		link.replaceWith(button, error);

		button.addEventListener('click', async () => {
			if (button.disabled) return;
			button.disabled = true;
			error.hidden = true;
			try {
				const response = await fetch(url.origin + url.pathname, {
					method: 'POST',
					credentials: 'same-origin',
					redirect: 'error',
					body: new URLSearchParams({ action: 'so_installer_dismiss', _wpnonce: nonce }),
				});
				// Earlier hosts return an empty body. Current hosts use wp_send_json_success().
				const text = (await response.text()).trim();
				if (response.ok && (!text || JSON.parse(text)?.success === true)) {
					notice.remove();
					return;
				}
			} catch {
				// Keep the notice available after an interrupted request or an invalid reply.
			}
			button.disabled = false;
			error.textContent = translate('An error occurred. Please try again.');
			error.hidden = false;
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', attach, { once: true });
	} else {
		attach();
	}
})();
