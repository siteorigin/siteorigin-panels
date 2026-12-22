import { backgrounds } from './front-motion';

// A row inside a Layout Builder sees the width of its parent *after*
// stretching. Batch siblings together and resolve one nesting level at a time.
(() => {
	const levels: { row: HTMLElement; target: Element }[][] = [];
	const moving = backgrounds(() => schedule(false));
	let frame = 0;
	let needsLayout = false;

	function measure(level: (typeof levels)[number]) {
		const entries = level.filter(({ row }) => row.isConnected);
		for (const { row } of entries) {
			// Removing these properties would inherit the outer row's offsets.
			row.style.setProperty('--so-offset-left', '0px');
			row.style.setProperty('--so-offset-right', '0px');
		}
		const sizes = entries.map(({ row, target }) => {
			// A collapsed panel has no box yet. Its parent is observed below.
			if (!row.getClientRects().length) return;
			const bounds = row.getBoundingClientRect();
			const parent = target.getBoundingClientRect();
			const left = target === document.body ? 0 : parent.left;
			const right =
				target === document.body ? document.documentElement.clientWidth : parent.right;

			return {
				row,
				a: Math.min(0, left - bounds.left),
				b: Math.min(0, bounds.right - right),
			};
		});
		for (const size of sizes) {
			if (!size) continue;
			const { row, a, b } = size;
			row.style.setProperty('--so-offset-left', a + 'px');
			row.style.setProperty('--so-offset-right', b + 'px');
			row.dataset.soMeasured = 'true';
		}
	}
	function update() {
		frame = 0;
		if (needsLayout) levels.forEach(measure);
		needsLayout = false;
		moving.update();
	}
	function schedule(layout = true) {
		needsLayout ||= layout;
		if (!frame) frame = requestAnimationFrame(update);
	}
	const observer = 'ResizeObserver' in window ? new ResizeObserver(() => schedule()) : null;
	function scan() {
		document.body.classList.remove('siteorigin-panels-before-js');
		moving.scan();
		observer?.disconnect();
		levels.length = 0;
		const parents: HTMLElement[] = [];
		for (const el of document.querySelectorAll<HTMLElement>('.siteorigin-panels-stretch')) {
			if (!el.closest('.panel-layout')?.classList.contains('so-panels-css-width')) {
				let target: Element | null = null;
				try {
					target = document.querySelector(el.dataset.soContainer || 'body');
				} catch {
					/* A removed theme can leave an obsolete selector. */
				}
				const container = target?.contains(el) && target !== el ? target : document.body;
				// querySelectorAll visits ancestors before their descendants.
				while (parents.length && !parents[parents.length - 1].contains(el)) parents.pop();
				(levels[parents.length] ??= []).push({ row: el, target: container });
				parents.push(el);
				observer?.observe(container);
				if (el.parentElement) observer?.observe(el.parentElement);
			}
		}
		schedule();
	}
	if (document.readyState === 'loading')
		document.addEventListener('DOMContentLoaded', scan, { once: true });
	else scan();
	window.addEventListener('load', scan, { once: true });
	window.addEventListener('pageshow', (event) => {
		if (event.persisted) scan();
	});
	window.addEventListener('resize', () => schedule(), { passive: true });
	window.addEventListener(
		'scroll',
		() => {
			if (moving.active()) schedule(false);
		},
		{ passive: true },
	);
	document.addEventListener('siteorigin-panels-reflow', scan);
	document.addEventListener('sowb:refresh', scan);
})();
