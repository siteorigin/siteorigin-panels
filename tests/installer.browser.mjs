import assert from 'node:assert/strict';
import test from 'node:test';
import { session, skip, url } from './browser/session.mjs';

test(
	'The outgoing installer can finish rendering after a ZIP replacement',
	{ skip, timeout: 45000 },
	async (t) => {
		const page = await session(t);
		await page.goto(url('wp-admin/index.php'));
		const css = await page.locator('#so-panels-dashboard-css').getAttribute('href');
		const folder = new URL('../inc/installer/', new URL(css, page.url()));
		const resource = (name) => new URL(name, folder).href;
		assert.equal(
			await page
				.locator('link[href*="/inc/installer/"], script[src*="/inc/installer/"]')
				.count(),
			0,
		);

		// The old admin PHP has already emitted the markup. The next requests read
		// the new archive. Exercise both response formats without editing settings.
		const ajax = url('wp-admin/admin-ajax.php');
		const notice = page.locator('#siteorigin-installer-notice');
		const script = () => page.addScriptTag({ url: resource('js/notices.js') });
		const render = async () => {
			await page.evaluate((endpoint) => {
				document.getElementById('siteorigin-installer-notice')?.remove();
				const box = document.createElement('div');
				box.id = 'siteorigin-installer-notice';
				box.className = 'notice notice-warning';
				const text = document.createElement('p');
				text.textContent = 'Installer';
				const link = document.createElement('a');
				link.href = endpoint + '?action=so_installer_dismiss&_wpnonce=test';
				link.className = 'siteorigin-notice-dismiss';
				box.append(text, link);
				document.getElementById('wpbody-content').prepend(box);
			}, ajax);
			await script();
		};
		for (const name of ['menu-icon', 'notices']) {
			await page.addStyleTag({ url: resource('css/' + name + '.css') });
		}
		// The Installer and Premium used different menu parents for the same SVG.
		const iconWidths = await page.evaluate(() => {
			const item = document.createElement('li');
			const icon = document.createElement('div');
			icon.className = 'wp-menu-image svg';
			item.append(icon);
			document.getElementById('adminmenu').append(item);
			const width = () => getComputedStyle(icon).backgroundSize.split(' ')[0];
			item.id = 'toplevel_page_admin-page-siteorigin-installer';
			const installer = width();
			item.removeAttribute('id');
			item.className = 'toplevel_page_siteorigin';
			const premium = width();
			item.remove();
			return [installer, premium];
		});
		assert.deepEqual(iconWidths, ['26px', '26px']);
		const replies = [
			{ status: 403, body: '-1' },
			{ body: '0' },
			{ body: '{"success":false}' },
			{ body: '<html>Login</html>' },
			{ body: '{"success":true}' },
			{ body: '' },
		];
		const sent = [];
		await page.route(ajax, (route) => {
			const request = route.request();
			const params = new URLSearchParams(request.postData());
			if (params.get('action') !== 'so_installer_dismiss') return route.fallback();
			sent.push([request.method(), params.get('_wpnonce')]);
			return route.fulfill(replies.shift() || { status: 500 });
		});
		await render();
		const button = notice.getByRole('button', { name: /.+/ });
		const error = notice.getByRole('alert');
		assert.equal(await button.count(), 1);
		assert.ok((await button.boundingBox()).width >= 32);
		for (let i = 0; i < 4; i++) {
			await button.press('Enter');
			await error.waitFor({ state: 'visible' });
			assert.equal(sent.length, i + 1);
			assert.equal(await button.isEnabled(), true);
		}
		await button.click();
		await notice.waitFor({ state: 'detached' });
		await render();
		await button.press('Space');
		await notice.waitFor({ state: 'detached' });
		assert.deepEqual(sent, Array(6).fill(['POST', 'test']));
	},
);
