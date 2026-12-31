import { strict as assert } from 'node:assert';
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { unzipSync } from 'fflate';
import { releaseZip } from './tools/release-zip.mjs';

const { name, version } = JSON.parse(readFileSync('package.json'));
assert.equal(name, 'siteorigin-panels');
const main = name + '.php';
const header = readFileSync(main, 'utf8');
const readme = readFileSync('readme.txt', 'utf8');
assert.equal(header.match(/^\s*\* Version: (.+)$/m)?.[1], version);
assert.equal(header.match(/define\( 'SITEORIGIN_PANELS_VERSION', '([^']+)'/u)?.[1], version);
assert.equal(readme.match(/^Stable tag: (.+)$/m)?.[1], version);
for (const field of ['Requires PHP', 'Requires at least']) {
	const value = header.split('* ' + field + ': ')[1].split('\n')[0];
	assert.ok(readme.split('\n').includes(field + ': ' + value));
}

const paths = [main, 'readme.txt', 'changelog.txt', 'license.txt', 'wpml-config.xml', 'block.json'];
paths.push('lang/siteorigin-panels.pot');
// The old host may have already enqueued these when WordPress swaps directories.
for (const file of ['css/menu-icon.css', 'css/notices.css', 'js/notices.js']) {
	paths.push('inc/installer/' + file);
}
for (const [base, pattern] of [
	['assets', /\.(?:css|js)$/],
	['src', /\.php$/],
	['editor/patterns', /\.json$/],
	['widgets/img', /\.png$/],
]) {
	for (const file of readdirSync(base, { recursive: true, withFileTypes: true })) {
		if (file.isDirectory() || file.name.startsWith('.')) continue;
		const path = (file.parentPath + '/' + file.name).replaceAll('\\', '/');
		assert.ok(file.isFile() && pattern.test(path), 'Unexpected runtime file ' + path);
		paths.push(path);
	}
}

const files = {};
for (const path of paths.sort()) {
	assert.ok(!path.split('/').some((part) => part.startsWith('.')), path);
	const contents = readFileSync(path);
	assert.ok(contents.length > 0, 'Empty runtime file ' + path);
	if (path.endsWith('.json')) JSON.parse(contents);
	if (path.endsWith('.png')) {
		assert.equal(contents.subarray(0, 8).toString('hex'), '89504e470d0a1a0a');
		const dimensions = path.includes('/checks/') ? [14, 11] : [72, 72];
		assert.deepEqual([contents.readUInt32BE(16), contents.readUInt32BE(20)], dimensions);
	}
	files[name + '/' + path] = contents;
}
assert.ok(files[name + '/assets/dashboard.css'], 'Missing dashboard styles');
assert.ok(files[name + '/assets/classic-notice.js'], 'Missing classic notice control');
assert.ok(files[name + '/assets/block-attributes.js'], 'Missing block attribute registration');
for (const installer of ['Admin', 'Loader', 'Products']) {
	assert.ok(
		files[name + '/src/Installer/' + installer + '.php'],
		'Missing Installer ' + installer,
	);
}
assert.equal(paths.filter((file) => file.startsWith('widgets/img/')).length, 13);
for (const entry of ['editor', 'front', 'preferences', 'post-list']) {
	for (const extension of ['js', 'css']) {
		assert.ok(
			files[name + '/assets/' + entry + '.' + extension],
			'Missing build output ' + entry,
		);
	}
}
for (const path of paths.filter((path) => path.startsWith('editor/patterns/'))) {
	assert.ok(files[name + '/' + path.replace('editor/', 'src/').replace('.json', '.php')], path);
}
const bytes = releaseZip(files);
const extracted = unzipSync(bytes);
assert.equal(Object.keys(extracted).length, paths.length);
for (const [path, input] of Object.entries(files)) {
	assert.ok(input.equals(extracted[path]), 'Archive mismatch for ' + path);
}
mkdirSync('dist', { recursive: true });
const archive = name + '-' + version + '.zip';
const checksum = createHash('sha256').update(bytes).digest('hex') + '  ' + archive + '\n';
writeFileSync('dist/' + archive, bytes);
writeFileSync('dist/' + archive + '.sha256', checksum);
console.log(paths.length + ' files packaged and checked. ' + checksum.trim());
