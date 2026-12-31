import { backgrounds } from './front-motion';

type Stretch = { row: HTMLElement; target: Element; slide: Element | null };
const slideSelector = '.sow-slider-images > .sow-slider-image';

// The same theme selector can identify a wrapper for each post. Keep the
// first match in document order that actually encloses this row, even when
// the selector also matches narrower wrappers inside it.
function stretchContainer(row: HTMLElement, cache: Map<string, Set<Element>>) {
	const selector = row.dataset.soContainer;
	if (!selector || selector === 'body') return document.body;
	let matches = cache.get(selector);
	if (!matches) {
		try {
			matches = new Set(document.querySelectorAll(selector));
		} catch {
			// A removed theme can leave an obsolete selector.
			matches = new Set();
		}
		cache.set(selector, matches);
	}
	let target = document.body;
	for (let node = row.parentElement; node; node = node.parentElement) {
		if (matches.has(node)) target = node;
	}
	return target;
}

// In a Layout Slider, offscreen slides can already have real dimensions.
// Measure each as it will sit when selected, regardless of scroll direction.
function slideOffset(slide: Element | null, target: Element) {
	let shift = 0;
	while (slide?.parentElement && !slide.contains(target)) {
		const track = slide.parentElement;
		shift += slide.getBoundingClientRect().left - track.getBoundingClientRect().left;
		slide = track.closest(slideSelector);
	}
	return shift;
}

// A row inside a Layout Builder sees the width of its parent *after*
// stretching. Batch siblings together and resolve one nesting level at a time.
(() => {
	const levels: Stretch[][] = [];
	const moving = backgrounds(() => schedule(false));
	let frame = 0;
	let needsLayout = false;

	function measure(level: Stretch[]) {
		const entries = level.filter(({ row }) => row.isConnected);
		for (const { row } of entries) {
			// Removing these properties would inherit the outer row's offsets.
			row.style.setProperty('--so-offset-left', '0px');
			row.style.setProperty('--so-offset-right', '0px');
		}
		const sizes = entries.map(({ row, target, slide }) => {
			// A collapsed panel has no box yet. Its parent is observed below.
			if (!row.getClientRects().length) return;
			const bounds = row.getBoundingClientRect();
			const shift = slideOffset(slide, target);
			const parent = target.getBoundingClientRect();
			const left = target === document.body ? 0 : parent.left;
			const right =
				target === document.body ? document.documentElement.clientWidth : parent.right;

			return {
				row,
				a: Math.min(0, left - bounds.left + shift),
				b: Math.min(0, bounds.right - right - shift),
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
		if (needsLayout) {
			// Keep the theme fallback until this frame, then measure without
			// its offsets. No paint should see an unmarked, unmeasured row.
			if (document.body.classList.contains('siteorigin-panels-before-js'))
				document.body.classList.remove('siteorigin-panels-before-js');
			levels.forEach(measure);
		}
		needsLayout = false;
		moving.update();
	}
	function schedule(layout = true) {
		needsLayout ||= layout;
		if (!frame) frame = requestAnimationFrame(update);
	}
	const observer = 'ResizeObserver' in window ? new ResizeObserver(() => schedule()) : null;
	function scan() {
		moving.scan();
		observer?.disconnect();
		levels.length = 0;
		const parents: HTMLElement[] = [];
		const containers = new Map<string, Set<Element>>();
		for (const el of document.querySelectorAll<HTMLElement>('.siteorigin-panels-stretch')) {
			if (!el.closest('.panel-layout')?.classList.contains('so-panels-css-width')) {
				const container = stretchContainer(el, containers);
				// querySelectorAll visits ancestors before their descendants.
				while (parents.length && !parents[parents.length - 1].contains(el)) parents.pop();
				(levels[parents.length] ??= []).push({
					row: el,
					target: container,
					slide: el.closest(slideSelector),
				});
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
