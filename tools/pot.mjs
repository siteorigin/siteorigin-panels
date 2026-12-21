import assert from 'node:assert/strict';
import { wpCli } from './wordpress-cli.mjs';
import {
	existsSync,
	mkdirSync,
	mkdtempSync,
	readFileSync,
	readdirSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { transform } from 'esbuild';
import { editorMessages } from './messages.mjs';

const read = (path) => readFileSync(path, 'utf8');
const target = 'lang/siteorigin-panels.pot';
const directory = mkdtempSync(join(tmpdir(), 'siteorigin-panels-'));
const temporary = join(directory, 'siteorigin-panels.pot');
let pot;
try {
	wpCli(
		'i18n',
		'make-pot',
		'.',
		temporary,
		'--domain=siteorigin-panels',
		'--slug=siteorigin-panels',
		'--include=siteorigin-panels.php,src,block.json,assets',
	);
	pot = read(temporary);
} finally {
	rmSync(directory, { recursive: true, force: true });
}

// Compare authored TSX with the distribution and the precise set of entries
// WordPress can split into a JSON catalog for this script.
const original = [];
for (const file of readdirSync('editor', { recursive: true })) {
	if (!/\.tsx?$/.test(file) || file.endsWith('.d.ts')) continue;
	const loader = file.endsWith('.tsx') ? 'tsx' : 'ts';
	const { code } = await transform(read(join('editor', file)), { loader, charset: 'utf8' });
	original.push(...editorMessages(code));
}
const key = ({ id, plural }) => JSON.stringify([id, plural]);
const expected = new Set(original.map(key));
const built = editorMessages(read('assets/editor.js'));
assert.ok(expected.size > 0);
assert.deepEqual(new Set(built.map(key)), expected, 'Editor strings changed during bundling');

const extracted = new Set();
for (const entry of pot.split(/\n\n/)) {
	if (!/^#: assets\/editor\.js[: ]/m.test(entry)) continue;
	const field = (name) => {
		const parts = entry.match(new RegExp('^' + name + ' (".*"(?:\\n".*")*)$', 'm'));
		return parts
			? parts[1]
					.split('\n')
					.map((line) => JSON.parse(line))
					.join('')
			: null;
	};
	const id = field('msgid');
	assert.ok(id);
	if (/%(?:\d+\$)?[sd]/.test(id)) assert.match(entry, /^#\. translators: /m, id);
	extracted.add(key({ id, plural: field('msgid_plural') }));
}
assert.deepEqual(extracted, expected, 'WP-CLI missed editor translations');
const stable = (value) => value.replace(/^"(?:POT-Creation-Date|X-Generator): .*"\n/gm, '');
if (!existsSync(target) || stable(read(target)) !== stable(pot)) {
	assert.ok(!process.argv.includes('--check'), 'Run npm run translations to update the catalog.');
	mkdirSync('lang', { recursive: true });
	writeFileSync(target, pot);
}
console.log(
	pot.match(/^msgid /gm).length -
		1 +
		' messages, including ' +
		expected.size +
		' editor messages in ' +
		built.length +
		' calls.',
);
