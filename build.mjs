import { context } from 'esbuild';
import { mkdirSync, writeFileSync } from 'node:fs';
import { basename } from 'node:path';
import { withTranslatorNotes } from './tools/editor-notes.mjs';
const job = await context({
	entryPoints: [
		'editor/editor.tsx',
		'editor/editor.css',
		'editor/front.ts',
		'editor/fitvids.ts',
		'editor/front.css',
		'admin/preferences.ts',
		'admin/classic-notice.ts',
		'admin/block-attributes.ts',
		'admin/preferences.css',
		'admin/css-preview.css',
		'admin/post-list.ts',
		'admin/post-list.css',
		'admin/dashboard.css',
	],
	outdir: 'assets',
	write: false,
	plugins: [
		{
			name: 'wordpress-messages',
			setup(build) {
				build.onEnd(({ errors, outputFiles }) => {
					if (errors.length) return;
					mkdirSync('assets', { recursive: true });
					for (const file of outputFiles) {
						const editor = basename(file.path) === 'editor.js';
						writeFileSync(
							file.path,
							editor ? withTranslatorNotes(file.text) : file.contents,
						);
					}
				});
			},
		},
	],
	entryNames: '[name]',
	target: ['firefox109', 'chrome110', 'safari16'],
	bundle: true,
	legalComments: 'eof',
	charset: 'utf8',
	minify: !process.argv.includes('--watch'),
	jsxFactory: 'wp.element.createElement',
	jsxFragment: 'wp.element.Fragment',
	logLevel: 'info',
});
if (process.argv.includes('--watch')) await job.watch();
else {
	try {
		await job.rebuild();
	} finally {
		await job.dispose();
	}
}
