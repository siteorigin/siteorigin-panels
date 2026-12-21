import { context } from 'esbuild';
const job = await context({
	entryPoints: [
		'editor/editor.tsx',
		'editor/editor.css',
		'editor/front.ts',
		'editor/front.css',
		'admin/preferences.ts',
		'admin/preferences.css',
		'admin/post-list.ts',
		'admin/post-list.css',
		'admin/dashboard.css',
	],
	outdir: 'assets',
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
