// Build a small French test translation from the release template. Derive
// the real script filenames from the catalog's source references via WP-CLI.
import assert from 'node:assert/strict';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { wpCli } from './wordpress-cli.mjs';

const directory = 'test-results/fr_FR';
const translations = new Map([
	['Page Builder', 'Créateur de pages'],
	['SiteOrigin Layout', 'Mise en page SiteOrigin'],
	['Add row', 'Ajouter une ligne'],
	['%d row', ['%d ligne', '%d lignes']],
	['Resize columns %1$d and %2$d', 'Redimensionner les colonnes %2$d et %1$d'],
]);
const pot = readFileSync('lang/siteorigin-panels.pot', 'utf8');
const header = [
	'msgid ""',
	'msgstr ""',
	'"Language: fr_FR\\n"',
	'"Content-Type: text/plain; charset=UTF-8\\n"',
	'"Plural-Forms: nplurals=2; plural=(n > 1);\\n"',
	'"X-Domain: siteorigin-panels\\n"',
].join('\n');
const po = [header];
const included = new Set();
for (const entry of pot.split('\n\n')) {
	const key = entry.match(/^msgid "(.+)"$/m)?.[1];
	if (!translations.has(key)) continue;
	included.add(key);
	const text = translations.get(key);
	po.push(
		Array.isArray(text)
			? entry.replace(
					/^msgstr\[(\d+)\] ""/gm,
					(_, index) => 'msgstr[' + index + '] ' + JSON.stringify(text[index]),
				)
			: entry.replace(/^msgstr ""/m, 'msgstr ' + JSON.stringify(text)),
	);
}
assert.deepEqual(included, new Set(translations.keys()));
mkdirSync(directory, { recursive: true });
const file = directory + '/siteorigin-panels-fr_FR.po';
writeFileSync(file, po.join('\n\n') + '\n');
wpCli('i18n', 'make-mo', file);
wpCli('i18n', 'make-json', file);
