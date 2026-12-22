/** Exercise the real WordPress adapter on the disposable site, without a browser or provider. */
import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { existsSync, readFileSync, unlinkSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { request } from 'playwright';

async function session(origin, user, password, check) {
	assert.match(origin, /^http:\/\/127\.0\.0\.1:\d+$/);
	const http = await request.newContext({ baseURL: origin, maxRedirects: 0 });
	try {
		const headers = { Accept: 'application/json, text/event-stream' };
		if (user) {
			assert.ok((await http.get('/wp-login.php')).ok());
			const login = await http.post('/wp-login.php', {
				form: { log: user, pwd: password, redirect_to: origin + '/', testcookie: 1 },
			});
			assert.ok([302, 303].includes(login.status()), 'Local login failed');
			const nonce = await http.get('/wp-admin/admin-ajax.php?action=rest-nonce');
			const value = await nonce.text();
			assert.ok(nonce.ok() && /^[a-zA-Z0-9]{8,16}$/.test(value), 'Missing REST nonce');
			headers['X-WP-Nonce'] = value;
		}
		let id = 0;
		const send = (method, params, notice = false) =>
			http.post('/wp-json/mcp/mcp-adapter-default-server', {
				headers,
				data: { jsonrpc: '2.0', ...(notice ? {} : { id: ++id }), method, params },
			});
		const open = await send('initialize', {
			protocolVersion: '2025-11-25',
			capabilities: {},
			clientInfo: { name: 'Local tide report test', version: '1.0' },
		});
		if (!user) {
			assert.ok([401, 403].includes(open.status()), 'Logged-out request was accepted');
			return;
		}
		assert.equal(open.status(), 200);
		assert.equal((await open.json()).result.protocolVersion, '2025-11-25');
		headers['Mcp-Session-Id'] = open.headers()['mcp-session-id'];
		assert.ok(headers['Mcp-Session-Id'], 'Missing session ID');
		assert.ok((await send('notifications/initialized', {}, true)).ok());
		async function call(tool, args) {
			const response = await send('tools/call', {
				name: 'mcp-adapter-' + tool,
				arguments: args,
			});
			assert.equal(response.status(), 200);
			const message = await response.json();
			assert.equal(message.id, id);
			if (message.error || message.result?.isError) {
				return { error: message.error ?? message.result.content };
			}
			const { structuredContent, content } = message.result;
			return structuredContent ?? JSON.parse(content[0].text);
		}
		const run = (action, parameters) =>
			call('execute-ability', {
				ability_name: 'siteorigin-panels/layout-' + action,
				parameters,
			});
		await check(call, run);
	} finally {
		await http.dispose();
	}
}

export async function checkAdapter({ origin, site, password, wp, work }) {
	const root = dirname(site);
	const pending = join(root, 'pending');
	const preview = join(root, 'preview');
	const record = join(work, 'tools/ci/ability-record.php');
	const inspect = (...args) => JSON.parse(wp(['--user=builder', 'eval-file', record, ...args]));
	const ids = inspect('create');
	assert.equal(new Set(ids).size, 3);
	assert.equal(readFileSync(preview, 'utf8'), 'rendered');
	unlinkSync(preview);
	const records = () => inspect('read', ...ids.map(String));
	const events = () =>
		readFileSync(join(root, 'reviews.ndjson'), 'utf8')
			.trim()
			.split('\n')
			.map((s) => JSON.parse(s));
	const plan = (text) => ({
		grids: [{ cells: 1 }],
		grid_cells: [{ grid: 0, weight: 1 }],
		widgets: [{ panels_info: { grid: 0, cell: 0, class: 'WP_Widget_Text' }, text }],
	});
	await session(origin, 'builder', password, async (call, run) => {
		const { abilities } = await call('discover-abilities', {});
		for (const name of ['siteorigin-panels/layout-get', 'siteorigin-panels/layout-update']) {
			assert.ok(
				abilities.some((ability) => ability.name === name),
				'Could not discover ' + name,
			);
		}
		for (const [i, id] of ids.entries()) {
			const storage = i === 0 ? 'meta' : 'block';
			const index = i === 0 ? null : i - 1;
			const original = await run('get', { post_id: id });
			assert.ok(original.success);
			assert.equal(original.data.post_id, id);
			assert.equal(original.data.layouts.length, i);
			const before = records();
			const args = { post_id: id, panels_data: plan('Lake ' + i) };
			if (i === 2) {
				const ambiguous = await run('update', args);
				assert.equal(ambiguous.data.updated, false);
				assert.deepEqual(records(), before);
				assert.equal(events().length, i * 2);
			}
			if (index !== null) args.block_index = index;
			const response = await run('update', args);
			assert.ok(response.success && response.data.updated);
			assert.equal(response.data.source, storage);
			const after = records();
			assert.notEqual(after[i].digest, before[i].digest);
			for (const j of ids.keys()) if (i !== j) assert.deepEqual(before[j], after[j]);
			const approvals = events();
			assert.equal(approvals.length, i * 2 + 1);
			const data = index === null ? after[i].meta : after[i].blocks[index];
			assert.deepEqual(approvals.at(-1), { id, data, storage, index });
			const next = await run('get', { post_id: id });
			// The read API can include additional fields from siteorigin_panels_data.
			assert.deepEqual(next.data, after[i].view);
			assert.equal(next.data.layouts[index ?? 0].panels_data.widgets[0].text, 'Lake ' + i);
			if (i === 2) {
				assert.deepEqual(next.data.layouts[0], original.data.layouts[0]);
				assert.match(after[i].body, /Marker North[\s\S]+Marker South/);
			}
			writeFileSync(pending, 'review', { flag: 'wx' });
			try {
				const held = await run('update', {
					...args,
					panels_data: plan('Pending tide report'),
				});
				assert.match(JSON.stringify(held.error), /Tide plan awaiting review\./);
			} finally {
				unlinkSync(pending);
			}
			assert.equal(events().length, approvals.length + 1);
			assert.ok(!existsSync(preview), 'A declined widget rendered');
			assert.deepEqual(records(), after);
		}
	});
	const secret = randomBytes(24).toString('hex');
	wp(
		[
			'--user=builder',
			'user',
			'create',
			'tide-reader',
			'tide-reader@example.invalid',
			'--role=subscriber',
			'--prompt=user_pass',
		],
		secret + '\n',
	);
	const prior = records();
	await session(origin);
	await session(origin, 'tide-reader', secret, async (call, run) => {
		for (const action of ['get', 'update']) {
			const args = { post_id: ids[0] };
			if (action === 'update') args.panels_data = plan('Visitor');
			const denied = await run(action, args);
			assert.ok(denied.error && !denied.success, 'Subscriber reached ' + action);
			assert.doesNotMatch(JSON.stringify(denied), /Lake 0/);
		}
	});
	assert.deepEqual(records(), prior);
	assert.equal(events().length, 6);
	console.log(
		'MCP discovery, three layout round trips, reviewer vetoes and permission checks passed.',
	);
}
