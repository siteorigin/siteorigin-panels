import { Button, Message, Switch } from './ui.tsx';
import { composing } from './locale.ts';

const { useEffect, useLayoutEffect, useMemo, useRef, useState } = wp.element;

type Props = { value: string; change: (next: string) => void; label: string };
type Accept = (html: string) => boolean;
type Selection = { start: number; end: number; linkAt?: number };
type Mark = 'strong' | 'em' | 'code' | 's' | 'a';
type Snapshot = Selection & { source: string };
const commands = [
	{ tag: 'strong', label: wp.i18n.__('Bold', 'siteorigin-panels'), caption: 'B' },
	{ tag: 'em', label: wp.i18n.__('Italic', 'siteorigin-panels'), caption: 'I' },
	{ tag: 's', label: wp.i18n.__('Strikethrough', 'siteorigin-panels'), caption: 'S' },
	{ tag: 'code', label: wp.i18n.__('Inline code', 'siteorigin-panels'), caption: '<>' },
] as const;

function urlAllowed(value: string) {
	try {
		return (
			!!value.trim() &&
			['http:', 'https:', 'mailto:', 'tel:'].includes(new URL(value, location.href).protocol)
		);
	} catch {
		return false;
	}
}

// The visual control only accepts the inline elements it can represent.
// Richer content remains available in the HTML editor without normalization.
function supported(html: string) {
	if (/<!|<\?/.test(html)) return false;
	const template = document.createElement('template');
	template.innerHTML = html;
	for (const element of template.content.querySelectorAll('*')) {
		if (!['b', 'strong', 'i', 'em', 's', 'code', 'br', 'a'].includes(element.localName))
			return false;
		if (element.localName === 'a') {
			if (!urlAllowed(element.getAttribute('href') || '')) return false;
			if (
				element
					.getAttributeNames()
					.some((key) => !['href', 'title', 'target', 'rel'].includes(key))
			)
				return false;
		} else if (element.attributes.length) return false;
	}
	return true;
}

// RichText proposes an edit before the widget receives it back from its
// parent. Validate that exact HTML once, scoped to this open text field.
function inlineCheck(): Accept {
	let previous: string | undefined;
	return (html) => {
		if (!wp.blockEditor?.RichText || !wp.richText?.toggleFormat) return false;
		if (!html.includes('<') || html === previous) return true;
		if (!supported(html)) return false;
		previous = html;
		return true;
	};
}

function visualSource(html: string, accept: Accept) {
	// Classic Text widgets often store one explicit paragraph. RichText
	// should only see its inline contents. Own the original wrapper here
	// so switching tabs or editing words cannot normalize its source.
	const paragraph = /^(\s*<p[ \t]*>)(.*)(<\/p[ \t]*>\s*)$/i.exec(html);
	const [, before, body, after] = paragraph || ['', '', html, ''];
	return accept(body) ? { before, body, after } : null;
}

function format(tag: Mark, href?: string) {
	// Core format names differ between a classic admin page and Gutenberg.
	const record = wp.richText.create({
		html: '<' + tag + (tag === 'a' ? ' href="#"' : '') + '>x</' + tag + '>',
	});
	const type = record.formats[0]?.[0]?.type || tag;
	return {
		type,
		tagName: tag,
		...(href ? { attributes: type === 'core/link' ? { url: href } : { href } } : {}),
	};
}

function selected(element: HTMLElement) {
	const selection = element.ownerDocument.getSelection();
	if (!selection?.rangeCount) return;
	const range = selection.getRangeAt(0);
	if (!element.contains(range.commonAncestorContainer)) return;
	const record = wp.richText.create({ element, range });
	const start = record.start || 0;
	// The end of one link and the beginning of the next share a text
	// offset. Remember which side the browser put the caret inside.
	const node = range.startContainer;
	const parent = node.nodeType === Node.ELEMENT_NODE ? (node as Element) : node.parentElement;
	const linkAt =
		range.collapsed && parent?.closest('a') ? start - (range.startOffset ? 1 : 0) : undefined;
	return { data: record, span: { start, end: record.end || 0, linkAt } };
}

// WordPress indexes breaks as a character. Count text nodes and line breaks
// when returning keyboard focus to a range after a toolbar action.
function focus(element: HTMLElement, { start, end, linkAt }: Selection) {
	const doc = element.ownerDocument;
	const selection = doc.getSelection();
	function point(position: number): [Node, number] {
		const walker = doc.createTreeWalker(
			element,
			NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT,
		);
		while (walker.nextNode()) {
			const node = walker.currentNode;
			if (node.nodeType === Node.TEXT_NODE) {
				const length = node.textContent?.length || 0;
				if (position < length || (position === length && linkAt !== start))
					return [node, position];
				position -= length;
			} else if (node.nodeName === 'BR') {
				if (position <= 0 && node.parentNode)
					return [
						node.parentNode,
						Array.from<Node>(node.parentNode.childNodes).indexOf(node),
					];
				position--;
			}
		}
		return [element, element.childNodes.length];
	}
	const range = doc.createRange();
	range.setStart(...point(start));
	range.setEnd(...point(end));
	element.focus({ preventScroll: true });
	selection?.removeAllRanges();
	selection?.addRange(range);
}

function Visual({
	value,
	change,
	label,
	wrapped,
	accept,
}: Props & { wrapped: boolean; accept: Accept }) {
	const root = useRef<HTMLDivElement>(null);
	const editor = () => root.current?.querySelector<HTMLElement>('.sop-visual-input');
	const last = useRef<Selection>({ start: 0, end: 0 });
	const pending = useRef<Selection | null>(null);
	const typing = useRef<Mark[] | null>(null);
	const [marks, mark] = useState<Mark[]>([]);
	const [link, editLink] = useState<string | null>(null);
	const [emptyPaste, setEmptyPaste] = useState(false);
	const undo = useRef<Snapshot[]>([]);
	const redo = useRef<Snapshot[]>([]);
	const rich = wp.richText;
	const Input = wp.blockEditor.RichText;
	const breaks = useRef(wrapped || /<br\b/i.test(value));
	const formatted = value.replace(/\r?\n/g, '<br>');
	function record() {
		// Formatting commands edit the last committed source. Only at that
		// point can the live caret be ahead of the text we're changing.
		const data = rich.create({ html: formatted });
		const limit = data.text.length;
		const { start, end } = last.current;
		if (end > limit) last.current = { start: Math.min(start, limit), end: limit };
		return { ...data, ...last.current };
	}
	const types = useMemo(
		() => ({
			strong: format('strong'),
			em: format('em'),
			s: format('s'),
			code: format('code'),
			a: format('a'),
		}),
		[],
	);
	function current(data: ReturnType<typeof record>, tag: Mark) {
		const type = types[tag].type;
		if (tag === 'a' && data.linkAt !== undefined)
			return data.formats[data.linkAt]?.find((item: { type: string }) => item.type === type);
		return rich.getActiveFormat(data, type);
	}
	function active(data: ReturnType<typeof record>): Mark[] {
		return (Object.keys(types) as Mark[]).filter((tag) => current(data, tag));
	}
	function restore(where: Selection) {
		const element = editor();
		if (!element) return;
		last.current = where;
		focus(element, where);
	}
	useLayoutEffect(() => {
		if (!pending.current) return;
		restore(pending.current);
		pending.current = null;
	}, [value]);
	function capture() {
		const element = editor();
		if (!element) return;
		const selection = selected(element);
		if (!selection) return;
		// The range already includes the visible formats. Reuse them for
		// the toolbar, but retain only the small offsets in undo history.
		last.current = selection.span;
		return { ...selection.data, ...selection.span };
	}
	useEffect(() => {
		function select() {
			const element = editor();
			if (!element?.contains(document.getSelection()?.anchorNode || null)) return;
			const data = capture();
			if (!data) return;
			const next = typing.current || active(data);
			mark((previous) =>
				previous.length === next.length && next.every((tag, i) => tag === previous[i])
					? previous
					: next,
			);
		}
		document.addEventListener('selectionchange', select);
		return () => document.removeEventListener('selectionchange', select);
	}, [rich, types]);
	useLayoutEffect(() => {
		const surface = root.current;
		if (!surface) return;
		function before(event: InputEvent) {
			if (
				!typing.current ||
				!event.data ||
				event.isComposing ||
				event.inputType !== 'insertText' ||
				event.target !== editor()
			)
				return;
			event.preventDefault();
			event.stopPropagation();
			capture();
			insert(event.data);
		}
		surface.addEventListener('beforeinput', before, true);
		return () => surface.removeEventListener('beforeinput', before, true);
	}, [formatted]);

	function save(html: string, where?: Selection) {
		if (emptyPaste) setEmptyPaste(false);
		const source = breaks.current ? html : html.replace(/<br\s*\/?>/gi, '\n');
		if (source === value) {
			if (where) restore(where);
			return;
		}
		undo.current = [...undo.current.slice(-49), { source: value, ...last.current }];
		redo.current = [];
		if (where) pending.current = where;
		change(source);
	}
	function history(back: boolean) {
		const from = back ? undo : redo;
		const next = from.current.pop();
		if (!next) return;
		(back ? redo : undo).current.push({ source: value, ...last.current });
		typing.current = null;
		pending.current = next;
		change(next.source);
	}
	function set(data: any, where: Selection) {
		const html = rich.toHTMLString({ value: data });
		save(html, where);
	}
	function toggle(tag: Mark) {
		capture();
		const base = record();
		const span = last.current;
		if (span.start === span.end) {
			const current = typing.current || active(base);
			typing.current = current.includes(tag)
				? current.filter((item) => item !== tag)
				: [...current, tag];
			mark(typing.current);
			restore(span);
			return;
		}
		typing.current = null;
		set(rich.toggleFormat(base, types[tag]), span);
	}
	function insert(text: string) {
		const base = record();
		const span = last.current;
		let addition = rich.create({ text });
		for (const tag of typing.current || active(base)) {
			const style = current(base, tag) || types[tag];
			addition = rich.applyFormat(addition, style, 0, text.length);
		}
		const point = span.start + text.length;
		set(rich.insert(base, addition), { start: point, end: point });
	}
	function showLink() {
		capture();
		const style = current(record(), 'a');
		editLink(style?.attributes?.url || style?.attributes?.href || '');
	}
	function commitLink(href: string) {
		let data = record();
		let { start, end } = last.current;
		// Each anchor shares a single format object across its characters,
		// including any nested emphasis. Adjacent links have their own.
		const existing = current(data, 'a');
		const match = (index: number) => existing && data.formats[index]?.includes(existing);
		if (start === end) {
			while (start > 0 && match(start - 1)) start--;
			while (end < data.text.length && match(end)) end++;
			if (start === end && href) {
				data = rich.insert(data, href);
				end = start + href.length;
			}
		}
		editLink(null);
		let index = start;
		while (index < end && match(index)) index++;
		if (href && existing && index === end) {
			// WordPress versions register different subsets of link attributes.
			// Only change the URL and keep unregisteredAttributes and nesting.
			const key = existing.type === 'core/link' ? 'url' : 'href';
			if (existing.attributes?.[key] === href) return restore(last.current);
			const updated = { ...existing, attributes: { ...existing.attributes, [key]: href } };
			const formats = data.formats.slice();
			for (let i = start; i < end; i++)
				formats[i] = formats[i].map((item: unknown) =>
					item === existing ? updated : item,
				);
			data = { ...data, formats };
		} else {
			data = rich.removeFormat(data, types.a.type, start, end);
			if (href) data = rich.applyFormat(data, format('a', href), start, end);
		}
		set(data, { start, end });
	}
	function keys(event: React.KeyboardEvent) {
		if (composing(event.nativeEvent) || event.altKey) return;
		const key = event.key.toLowerCase();
		if (key.startsWith('arrow') || ['home', 'end', 'delete', 'backspace'].includes(key))
			typing.current = null;
		capture();
		const modifier = event.ctrlKey || event.metaKey;
		if (modifier && key === 'z') history(!event.shiftKey);
		else if (modifier && key === 'y' && !event.shiftKey) history(false);
		else if (modifier && key === 'b') toggle('strong');
		else if (modifier && key === 'i') toggle('em');
		else if (modifier && key === 'k') showLink();
		else if (!modifier && key === 'enter') insert('\n');
		else return;
		event.preventDefault();
		event.stopPropagation();
	}
	return (
		<div className="sop-visual" ref={root}>
			<div
				className="sop-actions sop-format"
				role="group"
				aria-label={wp.i18n.__('Text formatting', 'siteorigin-panels')}
			>
				{commands.map(({ tag: Tag, label, caption }) => (
					<Button
						key={Tag}
						label={label}
						aria-pressed={marks.includes(Tag)}
						onMouseDown={(e) => e.preventDefault()}
						onClick={() => toggle(Tag)}
					>
						<Tag>{caption}</Tag>
					</Button>
				))}
				<Button
					aria-pressed={marks.includes('a')}
					onMouseDown={(e) => e.preventDefault()}
					onClick={showLink}
				>
					{wp.i18n.__('Link', 'siteorigin-panels')}
				</Button>
				{marks.includes('a') && (
					<Button onMouseDown={(e) => e.preventDefault()} onClick={() => commitLink('')}>
						{wp.i18n.__('Unlink', 'siteorigin-panels')}
					</Button>
				)}
			</div>
			{link !== null && (
				<div className="sop-actions sop-visual-link">
					<input
						aria-label={wp.i18n.__('Link URL', 'siteorigin-panels')}
						type="text"
						value={link}
						autoFocus
						placeholder="https://"
						onChange={(event) => editLink(event.target.value)}
						onKeyDown={(event) => {
							if (
								composing(event.nativeEvent) ||
								(event.key !== 'Enter' && event.key !== 'Escape')
							)
								return;
							event.preventDefault();
							event.stopPropagation();
							if (event.key === 'Escape') {
								editLink(null);
								restore(last.current);
							} else if (urlAllowed(link)) commitLink(link.trim());
						}}
					/>
					<Button disabled={!urlAllowed(link)} onClick={() => commitLink(link.trim())}>
						{wp.i18n.__('Apply link', 'siteorigin-panels')}
					</Button>
					<Button
						onClick={() => {
							editLink(null);
							restore(last.current);
						}}
					>
						{wp.i18n.__('Cancel', 'siteorigin-panels')}
					</Button>
				</div>
			)}
			<div
				onKeyDownCapture={keys}
				onPointerDownCapture={() => {
					typing.current = null;
				}}
				onClickCapture={(event) => {
					if ((event.target as Element).closest('a')) event.preventDefault();
				}}
				onPasteCapture={(event) => {
					event.preventDefault();
					event.stopPropagation();
					// RichText interprets inserting an empty string as deleting
					// the range. An image or HTML-only item has no plain text.
					const text = event.clipboardData?.getData('text/plain');
					if (!text) {
						setEmptyPaste(true);
						return;
					}
					capture();
					insert(text.replace(/\r\n?/g, '\n'));
				}}
				onDropCapture={(event) => {
					event.preventDefault();
					event.stopPropagation();
				}}
			>
				<Input
					className="sop-visual-input"
					tagName="div"
					value={formatted}
					aria-label={label}
					aria-multiline="true"
					// The visible toolbar owns shortcuts. Registering those same
					// commands in Gutenberg would toggle each format twice.
					allowedFormats={[]}
					withoutInteractiveFormatting
					onChange={(next: unknown) => {
						const output = String(next ?? '');
						if (accept(output)) save(output);
					}}
				/>
			</div>
			{emptyPaste && (
				<Message>
					{wp.i18n.__(
						'The clipboard has no plain text to paste. Your text is unchanged.',
						'siteorigin-panels',
					)}
				</Message>
			)}
		</div>
	);
}

export function TextEditor({
	value,
	change,
	label,
	children,
}: Props & { children: React.ReactNode }) {
	const accept = useMemo(inlineCheck, []);
	const source = useMemo(() => visualSource(value, accept), [value, accept]);
	const [mode, select] = useState<'visual' | 'html'>(() => (source ? 'visual' : 'html'));
	return (
		<div className="sop-text-editor">
			<Switch
				label={wp.i18n.__('Text editor', 'siteorigin-panels')}
				value={mode}
				onChange={select}
				choices={[
					{
						id: 'visual',
						label: wp.i18n.__('Visual', 'siteorigin-panels'),
						disabled: !source,
					},
					{ id: 'html', label: wp.i18n.__('HTML', 'siteorigin-panels') },
				]}
			/>
			{!source && (
				<Message>
					{wp.i18n.__(
						'This text includes markup best edited in HTML. Your original formatting is preserved.',
						'siteorigin-panels',
					)}
				</Message>
			)}
			{mode === 'visual' && source ? (
				<Visual
					value={source.body}
					accept={accept}
					change={(body) => change(source.before + body + source.after)}
					label={label}
					wrapped={!!source.before}
				/>
			) : (
				children
			)}
		</div>
	);
}
