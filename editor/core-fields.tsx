import { BlockWidget } from './native-widget.tsx';
import { config } from './config.ts';
import { TextEditor } from './visual.tsx';
import { Check, Line, type TextInput } from './core-inputs.tsx';
import { MediaWidget } from './media-widget.tsx';
import { string, type Data } from './layout.ts';
import { Picker } from './media.tsx';
import { Button } from './ui.tsx';

const { useRef } = wp.element;

type Props = { widgetClass: string; value: Data; onChange: (value: Data) => void };
function encode(text: string) {
	return text
		.replace(/&/g, '&amp;')
		.replace(/"/g, '&quot;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;');
}
function Markup({ value, change, label }: TextInput) {
	const input = useRef<HTMLTextAreaElement>(null);
	function insert(open: string, close = '') {
		const target = input.current;
		if (!target) return;
		const { selectionStart: start, selectionEnd: end } = target;
		const before = target.value.slice(0, start);
		change(before + open + target.value.slice(start, end) + close + target.value.slice(end));
		requestAnimationFrame(() => {
			if (!target.isConnected) return;
			target.focus();
			target.setSelectionRange(start + open.length, end + open.length);
		});
	}
	return (
		<div className="sop-field">
			<span>{label}</span>
			<div className="sop-actions sop-format">
				<Button
					label={wp.i18n.__('Bold', 'siteorigin-panels')}
					onClick={() => insert('<strong>', '</strong>')}
				>
					<strong>B</strong>
				</Button>
				<Button
					label={wp.i18n.__('Italic', 'siteorigin-panels')}
					onClick={() => insert('<em>', '</em>')}
				>
					<em>I</em>
				</Button>
				<Button onClick={() => insert('<a href="">', '</a>')}>
					{wp.i18n.__('Link', 'siteorigin-panels')}
				</Button>
				<Button onClick={() => insert('<ul>\n<li>', '</li>\n</ul>')}>
					{wp.i18n.__('List', 'siteorigin-panels')}
				</Button>
				{config.canUpload !== false && (
					<Picker
						label={wp.i18n.__('Add media', 'siteorigin-panels')}
						pick={([image]) =>
							insert(
								'<img src="' +
									encode(image.url) +
									'" alt="' +
									encode(image.alt || '') +
									'" />',
							)
						}
					/>
				)}
			</div>
			<textarea
				ref={input}
				className="sop-code"
				rows={10}
				value={value}
				aria-label={label}
				onChange={(e) => change(e.target.value)}
			/>
		</div>
	);
}

export const coreWidgets = new Set([
	'WP_Widget_Text',
	'AMP_Widget_Text',
	'WP_Widget_Custom_HTML',
	'WP_Widget_Block',
	'WP_Widget_Media_Image',
	'WP_Widget_Media_Audio',
	'WP_Widget_Media_Video',
	'WP_Widget_Media_Gallery',
]);

export function CoreFields({ widgetClass, value, onChange }: Props) {
	const patch = (input: Data) => onChange({ ...value, ...input });
	const set = (key: string) => (v: unknown) => patch({ [key]: v });
	function editor() {
		if (widgetClass === 'WP_Widget_Block')
			return <BlockWidget value={string(value.content)} change={set('content')} />;
		if (widgetClass === 'WP_Widget_Custom_HTML')
			return (
				<Markup
					label={wp.i18n.__('Content', 'siteorigin-panels')}
					value={string(value.content)}
					change={set('content')}
				/>
			);
		if (widgetClass === 'WP_Widget_Text' || widgetClass === 'AMP_Widget_Text') {
			// Core controls paragraphs in visual-mode Text widgets, including
			// the 4.8 format. Older plain text without a filter renders as-is.
			const managed = (!!value.visual && value.visual !== '0') || value.filter === 'content';
			const paragraphs = value.filter ?? value.text === undefined;
			const change = (text: string) => patch({ text, filter: paragraphs });
			return (
				<>
					<TextEditor
						label={wp.i18n.__('Text', 'siteorigin-panels')}
						value={string(value.text)}
						change={change}
					>
						<Markup
							label={wp.i18n.__('Text', 'siteorigin-panels')}
							value={string(value.text)}
							change={change}
						/>
					</TextEditor>
					{!managed && (
						<Check value={paragraphs} set={set('filter')}>
							{wp.i18n.__('Automatically add paragraphs', 'siteorigin-panels')}
						</Check>
					)}
				</>
			);
		}
		return <MediaWidget widgetClass={widgetClass} value={value} onChange={onChange} />;
	}
	return (
		<div className="sop-stack">
			{widgetClass !== 'WP_Widget_Block' && (
				<Line
					label={wp.i18n.__('Title', 'siteorigin-panels')}
					value={string(
						value.title ?? config.mediaWidgets?.[widgetClass]?.title?.default,
					)}
					change={set('title')}
				/>
			)}
			{editor()}
		</div>
	);
}
