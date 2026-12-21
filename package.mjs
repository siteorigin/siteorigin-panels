import { readFileSync, writeFileSync, readdirSync, mkdirSync } from 'node:fs';
import { zipSync } from 'fflate';
const { name, version } = JSON.parse(readFileSync('package.json'));
const files = {};
function collect(path) {
	const file = readFileSync(path);
	files[name + '/' + path] = [file, { mtime: new Date(2026, 0, 1) }];
}
for (const folder of ['assets', 'src', 'editor/patterns']) {
	for (const entry of readdirSync(folder, { recursive: true, withFileTypes: true })) {
		if (entry.isFile() && !entry.name.startsWith('.'))
			collect(entry.parentPath + '/' + entry.name);
	}
}
for (const file of [
	name + '.php',
	'readme.txt',
	'changelog.txt',
	'license.txt',
	'wpml-config.xml',
	'block.json',
])
	collect(file);
if (!readFileSync(name + '.php', 'utf8').includes('Version: ' + version + '\n'))
	throw Error('Inconsistent version');
mkdirSync('dist', { recursive: true });
writeFileSync('dist/' + name + '-' + version + '.zip', zipSync(files, { level: 9 }));
