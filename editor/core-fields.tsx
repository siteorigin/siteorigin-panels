import { TextEditor } from './visual.tsx';
import type { ReactNode } from 'react';
import { bool, string, type Data } from './layout.ts';
import { Picker, type Kind } from './media.tsx';
import { Button, Message } from './ui.tsx';

const { useRef } = wp.element;
const { __, sprintf } = wp.i18n;

type Props = { widgetClass: string; value: Data; onChange: (value: Data) => void };
type TextInput = { label: string; value: string; change: (value: string) => void; type?: string };
function Line({ label, value, change, type = 'text' }: TextInput) {
	return (
		<label className="sop-field">
			<span>{label}</span>
			<input value={value} type={type} onChange={(e) => change(e.target.value)} />
		</label>
	);
}
function Check({
	children,
	value,
	set,
}: {
	children: ReactNode;
	value: unknown;
	set: (checked: boolean) => void;
}) {
	return (
		<label className="sop-check">
			<input type="checkbox" checked={bool(value)} onChange={(e) => set(e.target.checked)} />
			{children}
		</label>
	);
}
function Select({
	label,
	value,
	options,
	set,
}: {
	label: string;
	value: string;
	options: Record<string, string>;
	set: (val: string) => void;
}) {
	return (
		<label className="sop-field">
			<span>{label}</span>
			<select value={value} onChange={(e) => set(e.target.value)}>
				{Object.entries(options).map(([id, title]) => (
					<option key={id} value={id}>
						{title}
					</option>
				))}
			</select>
		</label>
	);
}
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
					label={__('Bold', 'siteorigin-panels')}
					onClick={() => insert('<strong>', '</strong>')}
				>
					<strong>B</strong>
				</Button>
				<Button
					label={__('Italic', 'siteorigin-panels')}
					onClick={() => insert('<em>', '</em>')}
				>
					<em>I</em>
				</Button>
				<Button onClick={() => insert('<a href="">', '</a>')}>
					{__('Link', 'siteorigin-panels')}
				</Button>
				<Button onClick={() => insert('<ul>\n<li>', '</li>\n</ul>')}>
					{__('List', 'siteorigin-panels')}
				</Button>
				<Picker
					label={__('Add media', 'siteorigin-panels')}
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
	const sizes = {
		thumbnail: __('Thumbnail', 'siteorigin-panels'),
		medium: __('Medium', 'siteorigin-panels'),
		large: __('Large', 'siteorigin-panels'),
		full: __('Full size', 'siteorigin-panels'),
	};
	function editor() {
		if (widgetClass === 'WP_Widget_Block')
			return (
				<>
					<Message>
						{__(
							'This widget contains WordPress blocks. Edit the saved block markup, or convert this layout to edit the blocks individually.',
							'siteorigin-panels',
						)}
					</Message>
					<label className="sop-field">
						<span>{__('Block markup', 'siteorigin-panels')}</span>
						<textarea
							className="sop-code"
							rows={12}
							spellCheck={false}
							value={string(value.content)}
							onChange={(e) => set('content')(e.target.value)}
						/>
					</label>
				</>
			);
		if (widgetClass === 'WP_Widget_Custom_HTML')
			return (
				<Markup
					label={__('Content', 'siteorigin-panels')}
					value={string(value.content)}
					change={set('content')}
				/>
			);
		if (widgetClass === 'WP_Widget_Text')
			return (
				<>
					<TextEditor
						label={__('Text', 'siteorigin-panels')}
						value={string(value.text)}
						change={(text) => patch({ text, filter: value.filter ?? true })}
					>
						<Markup
							label={__('Text', 'siteorigin-panels')}
							value={string(value.text)}
							change={(text) => patch({ text, filter: value.filter ?? true })}
						/>
					</TextEditor>
					<Check value={value.filter ?? true} set={set('filter')}>
						{__('Automatically add paragraphs', 'siteorigin-panels')}
					</Check>
				</>
			);
		if (widgetClass === 'WP_Widget_Media_Gallery') {
			const ids = Array.isArray(value.ids)
				? value.ids.map(Number)
				: string(value.ids).split(',').map(Number).filter(Boolean);
			return (
				<>
					<div className="sop-actions">
						<Picker
							multiple
							ids={ids}
							label={__('Select images', 'siteorigin-panels')}
							pick={(files) => set('ids')(files.map((file) => file.id))}
						/>
						<span>{sprintf(__('%d selected', 'siteorigin-panels'), ids.length)}</span>
						{ids.length > 0 && (
							<Button onClick={() => set('ids')([])}>
								{__('Clear', 'siteorigin-panels')}
							</Button>
						)}
					</div>
					<div className="sop-fields">
						<Line
							type="number"
							label={__('Columns', 'siteorigin-panels')}
							value={string(value.columns ?? 3)}
							change={set('columns')}
						/>
						<Select
							label={__('Image size', 'siteorigin-panels')}
							value={string(value.size || 'thumbnail')}
							options={sizes}
							set={set('size')}
						/>
						<Select
							label={__('Link to', 'siteorigin-panels')}
							value={string(value.link || 'post')}
							options={{
								post: __('Attachment page', 'siteorigin-panels'),
								file: __('Media file', 'siteorigin-panels'),
								none: __('None', 'siteorigin-panels'),
							}}
							set={set('link')}
						/>
						<Check value={value.orderby_random} set={set('orderby_random')}>
							{__('Random order', 'siteorigin-panels')}
						</Check>
					</div>
				</>
			);
		}
		const kind = widgetClass.replace('WP_Widget_Media_', '').toLowerCase() as Kind;
		return (
			<>
				<div className="sop-actions">
					<Picker
						kind={kind}
						label={__('Choose media', 'siteorigin-panels')}
						ids={[Number(value.attachment_id)]}
						pick={([file]) =>
							patch({
								attachment_id: file.id,
								url: file.url,
								...(kind === 'image'
									? {
											alt: file.alt || '',
											caption: file.caption || '',
											size: value.size || 'medium',
											width: file.width,
											height: file.height,
										}
									: {}),
							})
						}
					/>
					{Number(value.attachment_id) > 0 && (
						<span>
							{sprintf(
								__('Attachment %d', 'siteorigin-panels'),
								Number(value.attachment_id),
							)}
						</span>
					)}
				</div>
				<Line
					label={__('Media URL', 'siteorigin-panels')}
					value={string(value.url)}
					change={(url) => patch({ url, attachment_id: 0 })}
				/>
				{kind === 'image' ? (
					<>
						<Line
							label={__('Alternative text', 'siteorigin-panels')}
							value={string(value.alt)}
							change={set('alt')}
						/>
						<Line
							label={__('Caption', 'siteorigin-panels')}
							value={string(value.caption)}
							change={set('caption')}
						/>
						<div className="sop-fields">
							<Select
								label={__('Image size', 'siteorigin-panels')}
								value={string(value.size || 'medium')}
								options={{ ...sizes, custom: __('Custom', 'siteorigin-panels') }}
								set={set('size')}
							/>
							<Select
								label={__('Link to', 'siteorigin-panels')}
								options={{
									none: __('None', 'siteorigin-panels'),
									file: __('Media file', 'siteorigin-panels'),
									post: __('Attachment page', 'siteorigin-panels'),
									custom: __('Custom URL', 'siteorigin-panels'),
								}}
								value={string(value.link_type || 'none')}
								set={set('link_type')}
							/>
							{value.size === 'custom' && (
								<>
									<Line
										type="number"
										label={__('Width', 'siteorigin-panels')}
										value={string(value.width)}
										change={set('width')}
									/>
									<Line
										type="number"
										label={__('Height', 'siteorigin-panels')}
										value={string(value.height)}
										change={set('height')}
									/>
								</>
							)}
						</div>
						{value.link_type === 'custom' && (
							<Line
								label={__('Link URL', 'siteorigin-panels')}
								value={string(value.link_url)}
								change={set('link_url')}
							/>
						)}
						{value.link_type !== 'none' && (
							<Check value={value.link_target_blank} set={set('link_target_blank')}>
								{__('Open link in a new tab', 'siteorigin-panels')}
							</Check>
						)}
					</>
				) : (
					<>
						<Check value={value.loop} set={set('loop')}>
							{__('Loop', 'siteorigin-panels')}
						</Check>
						<Check value={value.autoplay} set={set('autoplay')}>
							{__('Autoplay', 'siteorigin-panels')}
						</Check>
						<Select
							label={__('Preload', 'siteorigin-panels')}
							options={{
								none: __('None', 'siteorigin-panels'),
								metadata: __('Metadata', 'siteorigin-panels'),
								auto: __('Auto', 'siteorigin-panels'),
							}}
							value={string(value.preload || 'none')}
							set={set('preload')}
						/>
					</>
				)}
			</>
		);
	}
	return (
		<div className="sop-stack">
			{widgetClass !== 'WP_Widget_Block' && (
				<Line
					label={__('Title', 'siteorigin-panels')}
					value={string(value.title)}
					change={set('title')}
				/>
			)}
			{editor()}
		</div>
	);
}
