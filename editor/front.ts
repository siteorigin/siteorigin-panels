import { backgrounds } from './front-motion';

// Read geometry in batches to avoid reflow per row.
(() => {
	const marked = new Map<HTMLElement, Element>();
	const moving = backgrounds(() => schedule(false));
	let frame = 0;
	let needsLayout = false;

	function measure() {
		const entries = [...marked].filter(([row]) => row.isConnected);
		for (const [row] of entries) {
			for (const key of ['--so-offset-left', '--so-offset-right'])
				row.style.removeProperty(key);
		}
		const sizes = entries.map(([row, target]) => {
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
		for (const { row, a, b } of sizes) {
			row.style.setProperty('--so-offset-left', a + 'px');
			row.style.setProperty('--so-offset-right', b + 'px');
			row.dataset.soMeasured = 'true';
		}
	}
	function update() {
		frame = 0;
		if (needsLayout) measure();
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
		marked.clear();
		for (const el of document.querySelectorAll<HTMLElement>('.siteorigin-panels-stretch')) {
			if (!el.closest('.panel-layout')?.classList.contains('so-panels-css-width')) {
				let target: Element | null = null;
				try {
					target = document.querySelector(el.dataset.soContainer || 'body');
				} catch {
					/* A removed theme can leave an obsolete selector. */
				}
				const container = target?.contains(el) && target !== el ? target : document.body;
				marked.set(el, container);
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
