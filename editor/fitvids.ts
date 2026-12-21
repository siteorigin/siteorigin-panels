/**
 * Historical themes and Premium 1 request the fitvids handle explicitly.
 * No JavaScript is needed for ordinary Page Builder video embeds.
 */
type Options = { customSelector?: string; ignore?: string };
type Collection = {
	each: (visit: (this: Element | Document) => void) => Collection;
};
type Plugin = (this: Collection, options?: Options) => Collection;

const jq = (window as Window & { jQuery?: { fn?: { fitVids?: Plugin } } }).jQuery;
const defaults = [
	'iframe[src*="youtube.com/"]',
	'iframe[src*="youtube-nocookie.com/"]',
	'iframe[src*="vimeo.com/"]',
	'iframe[src*="kickstarter.com/"]',
	'object',
	'embed',
];
function dimension(node: Element, key: 'width' | 'height') {
	const advertised = Number(node.getAttribute(key));
	return Number.isFinite(advertised) && advertised > 0
		? advertised
		: node.getBoundingClientRect()[key];
}
function resize(node: HTMLElement) {
	const width = dimension(node, 'width');
	const height = dimension(node, 'height');
	const frame = document.createElement('div');
	frame.className = 'fluid-width-video-wrapper';
	frame.style.position = 'relative';
	frame.style.width = '100%';
	const ratio = width && height ? width / height : 16 / 9;
	if ('aspectRatio' in frame.style) {
		frame.style.aspectRatio = String(ratio);
	} else {
		Object.assign(frame.style, { height: '0', paddingTop: 100 / ratio + '%' });
	}
	node.before(frame);
	frame.append(node);
	Object.assign(node.style, {
		position: 'absolute',
		inset: '0',
		width: '100%',
		height: '100%',
		boxSizing: 'border-box',
	});
}

if (jq?.fn && !jq.fn.fitVids) {
	jq.fn.fitVids = function (options = {}) {
		const candidates = [...defaults];
		const exclude = ['.fitvidsignore', '.fluid-width-video-wrapper'];
		if (options.customSelector) candidates.push(options.customSelector);
		if (options.ignore) exclude.push(options.ignore);
		return this.each(function () {
			if (!(this instanceof Element || this instanceof Document)) return;
			const pending: HTMLElement[] = [];
			try {
				for (const video of this.querySelectorAll<HTMLElement>(candidates.join(','))) {
					if (video.closest(exclude.join(',')) || video.parentElement?.closest('object'))
						continue;
					pending.push(video);
				}
			} catch {
				// One invalid theme selector should leave the original media intact.
				return;
			}
			for (const video of pending) resize(video);
		});
	};
}
export {};
