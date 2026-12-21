// One observer per page. Read geometry in batches to avoid reflow per row.
(() => {
	const marked = new Map<HTMLElement, Element>();
	const moving = new Set<HTMLElement>();
	const ready = new WeakSet<HTMLElement>();
	const motion = matchMedia('(prefers-reduced-motion: no-preference)');
	let frame = 0;
	let needsLayout = false;

	function measure() {
		const entries = [...marked].filter(([row]) => row.isConnected);
		for (const [row] of entries) {
			for (const key of [
				'--so-offset-left',
				'--so-offset-right',
				'--so-pad-left',
				'--so-pad-right',
			])
				row.style.removeProperty(key);
		}
		const sizes = entries.map(([row, target]) => {
			const bounds = row.getBoundingClientRect();
			const parent = target.getBoundingClientRect();
			const left = target === document.body ? 0 : parent.left;
			const right =
				target === document.body ? document.documentElement.clientWidth : parent.right;
			const computed = getComputedStyle(row);
			return {
				row,
				a: Math.min(0, left - bounds.left),
				b: Math.min(0, bounds.right - right),
				pl: computed.paddingLeft,
				pr: computed.paddingRight,
			};
		});
		for (const { row, a, b, pl, pr } of sizes) {
			row.style.setProperty('--so-offset-left', a + 'px');
			row.style.setProperty('--so-offset-right', b + 'px');
			row.style.setProperty('--so-pad-left', pl);
			row.style.setProperty('--so-pad-right', pr);
		}
	}
	function update() {
		frame = 0;
		if (needsLayout) measure();
		needsLayout = false;
		if (!motion.matches) return;
		for (const el of moving) {
			if (!el.isConnected) {
				moving.delete(el);
				continue;
			}
			const box = el.getBoundingClientRect();
			const position = (innerHeight - box.top) / (innerHeight + box.height);
			if (position >= 0 && position <= 1)
				el.style.setProperty('--so-shift', String(30 + position * 40) + '%');
		}
	}
	function schedule(layout = true) {
		needsLayout ||= layout;
		if (!frame) frame = requestAnimationFrame(update);
	}
	const observer = 'ResizeObserver' in window ? new ResizeObserver(() => schedule()) : null;
	function scan() {
		for (const el of document.querySelectorAll<HTMLElement>(
			'.siteorigin-panels-stretch,.so-parallax',
		)) {
			if (ready.has(el)) continue;
			if (el.classList.contains('so-parallax')) moving.add(el);
			if (el.classList.contains('siteorigin-panels-stretch')) {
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
			ready.add(el);
		}
		for (const [el] of marked) if (!el.isConnected) marked.delete(el);
		schedule();
	}
	if (document.readyState === 'loading')
		document.addEventListener('DOMContentLoaded', scan, { once: true });
	else scan();
	window.addEventListener('load', scan, { once: true });
	window.addEventListener('resize', () => schedule(), { passive: true });
	window.addEventListener(
		'scroll',
		() => {
			if (moving.size && motion.matches) schedule(false);
		},
		{ passive: true },
	);
	document.addEventListener('siteorigin-panels-reflow', scan);
	document.addEventListener('sowb:refresh', scan);
})();
