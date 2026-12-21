/**
 * Ship one independent, translated Installer in each release archive.
 * Read the current Page Builder sources and compare by default. Use
 * --write with explicit sibling checkout paths to update the shared files.
 */
import { strict as assert } from 'node:assert';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const source = fileURLToPath(new URL('../src/Installer', import.meta.url));
const args = process.argv.slice(2);
const write = args[0] === '--write';
if (write) args.shift();
assert.ok(args.length, 'Specify a Widgets Bundle or Premium checkout');
for (const path of args) {
	const root = resolve(path);
	const domain = ['so-widgets-bundle', 'siteorigin-premium'].find((name) => {
		const file = join(root, name + '.php');
		return existsSync(file) && readFileSync(file, 'utf8').includes('Text Domain: ' + name);
	});
	assert.ok(domain, 'Unknown plugin checkout');
	const folder = join(root, 'src', 'Installer');
	if (write) mkdirSync(folder, { recursive: true });
	for (const file of ['Admin.php', 'Loader.php', 'Products.php']) {
		const original = readFileSync(join(source, file), 'utf8');
		const text = original.replaceAll(", 'siteorigin-panels' )", ", '" + domain + "' )");
		const target = join(folder, file);
		if (write) writeFileSync(target, text);
		assert.ok(readFileSync(target, 'utf8') === text, target + ' differs from the shared code');
	}
	console.log(domain + ' includes the same installer with its own text domain.');
}
