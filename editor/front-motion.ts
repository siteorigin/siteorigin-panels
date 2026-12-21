/** Settings are read from each rendered layout so a preview need not use the host site's options. */
type LegacyImage = {
	backgroundSize: number[];
	limitMotion: number | 'auto';
};
type Background = {
	container: HTMLElement;
	image: HTMLElement;
	staticAt: number;
	scale: number;
	delay: number;
	classicCrop: boolean;
	legacy?: LegacyImage;
};
type Options = {
	'mobile-breakpoint'?: string;
	'disable-parallax-mobile'?: boolean;
	scale?: number;
	delay?: number;
};

const selector = '.so-parallax,.sow-slider-image-parallax';
const owned = '[data-soprem-motion],[data-soprem-backdrop],.cycle-sentinel,.slick-cloned';
const bounded = (value: unknown, fallback: number, min: number, max: number) => {
	const n = Number(value);
	return Number.isFinite(n) ? Math.max(min, Math.min(max, n)) : fallback;
};

function read(container: HTMLElement): Background | null {
	const data = container.dataset;
	const slider = container.classList.contains('sow-slider-image-parallax');
	const options = (window as Window & { parallaxStyles?: Options }).parallaxStyles;
	const mobile = options?.['disable-parallax-mobile']
		? parseInt(options['mobile-breakpoint'] || '', 10)
		: 0;
	let legacy: LegacyImage | undefined;
	let image = container;
	if (data.siteoriginParallax) {
		try {
			const parsed = JSON.parse(data.siteoriginParallax);
			if (!Array.isArray(parsed?.backgroundSize)) return null;
			legacy = parsed;
		} catch {
			return null;
		}
	} else if (slider) {
		// WB 1 waits for this marker even when motion is disabled.
		const photo = container.querySelector<HTMLElement>(
			'img[data-siteorigin-parallax],.sow-slider-background-image',
		);
		if (!photo || photo.closest(owned)) {
			if (!container.querySelector('.simpleParallax'))
				(photo || container.firstElementChild)?.classList.add('simpleParallax');
			return null;
		}
		if (photo.hasAttribute('data-siteorigin-parallax')) {
			if (!photo.closest('.simpleParallax')) {
				const layer = document.createElement('span');
				layer.className = 'simpleParallax so-parallax-layer';
				photo.before(layer);
				layer.append(photo);
			}
		} else {
			photo.classList.add('simpleParallax');
		}
		image = photo;
	} else {
		const photo = container.querySelector<HTMLElement>(
			':scope > .so-parallax-layer img, :scope > .so-panels-full-wrapper > .so-parallax-layer img',
		);
		if (!photo) return null;
		image = photo;
	}
	if (slider && container.closest(owned)) return null;
	return {
		container,
		image,
		legacy,
		classicCrop: image.parentElement?.dataset.soCrop === 'classic',
		staticAt: bounded(data.soStaticAt ?? mobile, 0, 0, 10000),
		scale: bounded(data.soScale ?? options?.scale, 1.2, 1.1, 10),
		delay: bounded(data.soDelay ?? options?.delay, 0.4, 0, 10),
	};
}

function legacyOffset(
	style: CSSStyleDeclaration,
	legacy: LegacyImage,
	box: DOMRect,
	progress: number,
) {
	const [w, h] = legacy.backgroundSize;
	const ratio =
		Number(w) > 0 && Number(h) > 0
			? Number(h) / Number(w)
			: box.height / Math.max(1, box.width);
	const automatic = bounded(0.55 - (innerHeight - 720) / 6000, 0.5, 0.45, 0.55);
	const limit = bounded(legacy.limitMotion, automatic, 0.05, 1);
	const natural = box.width * ratio;
	const required = box.height / limit;
	const height = Math.max(natural, required);
	const travel = natural > required ? Math.min(1, (innerHeight * limit) / height) : 1;
	const offset = (box.height - height) * (0.5 + (progress - 0.5) * travel);
	style.setProperty('--so-parallax-size', 'auto ' + height + 'px');
	style.setProperty('--so-parallax-y', offset + 'px');
}

function reset(item: Background) {
	const style = item.image.style;
	for (const key of [
		'--so-parallax-y',
		'--so-parallax-size',
		'--so-parallax-scale',
		'--so-parallax-delay',
	]) {
		style.removeProperty(key);
	}
	item.image.removeAttribute('data-so-motion');
}

export function backgrounds(request: () => void) {
	const allowed = matchMedia('(prefers-reduced-motion: no-preference)');
	const items = new Map<HTMLElement, Background>();
	const observer = 'ResizeObserver' in window ? new ResizeObserver(request) : null;
	allowed.addEventListener('change', request);
	function scan() {
		const current = new Set(document.querySelectorAll<HTMLElement>(selector));
		for (const [root, item] of items) {
			if (current.has(root) && item.image.isConnected) continue;
			reset(item);
			observer?.unobserve(root);
			if (item.classicCrop) observer?.unobserve(item.image);
			items.delete(root);
		}
		for (const root of current) {
			const item = read(root);
			const prior = items.get(root);
			if (prior && prior.image !== item?.image) {
				reset(prior);
				items.delete(root);
				observer?.unobserve(root);
				if (prior.classicCrop) observer?.unobserve(prior.image);
			}
			if (!item) continue;
			if (!items.has(root)) observer?.observe(root);
			if (item.classicCrop) observer?.observe(item.image);
			items.set(root, item);
		}
	}
	function update() {
		const writes: Array<() => void> = [];
		for (const [root, item] of items) {
			if (!root.isConnected) {
				observer?.unobserve(root);
				if (item.classicCrop) observer?.unobserve(item.image);
				items.delete(root);
				continue;
			}
			if (!allowed.matches || innerWidth <= item.staticAt) {
				if (item.image.hasAttribute('data-so-motion')) writes.push(() => reset(item));
				continue;
			}
			const box = root.getBoundingClientRect();
			if (box.height <= 0 || box.width <= 0 || box.bottom < 0 || box.top > innerHeight)
				continue;
			const progress = (innerHeight - box.top) / (innerHeight + box.height);
			// Classic crops a full image at whole-pixel offsets. Read its
			// untransformed height before any of the frame's style writes.
			const distance = (0.5 - progress) * (item.scale - 1);
			const position = item.classicCrop
				? Math.round(distance * item.image.offsetHeight) + 'px'
				: distance * 100 + '%';
			writes.push(() => {
				const { image, legacy, scale, delay } = item;
				const { style } = image;
				if (legacy) {
					legacyOffset(style, legacy, box, progress);
					image.dataset.soMotion = 'legacy';
				} else {
					// The extra image height sets the maximum safe travel in both directions.
					style.setProperty('--so-parallax-scale', String(scale));
					style.setProperty('--so-parallax-y', position);
					style.setProperty('--so-parallax-delay', delay + 's');
					image.dataset.soMotion = 'image';
				}
			});
		}
		for (const write of writes) write();
	}
	return { scan, update, active: () => items.size > 0 && allowed.matches };
}
