import { BlockWidget } from './native-widget.tsx';
import { TextEditor } from './visual.tsx';
import type { ReactNode } from 'react';
import { bool, string, type Data } from './layout.ts';
import { Picker, type Kind } from './media.tsx';
import { Button } from './ui.tsx';

const { useRef } = wp.element;
const { sprintf } = wp.i18n;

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
	const sizes = {
		thumbnail: wp.i18n.__('Thumbnail', 'siteorigin-panels'),
		medium: wp.i18n.__('Medium', 'siteorigin-panels'),
		large: wp.i18n.__('Large', 'siteorigin-panels'),
		full: wp.i18n.__('Full size', 'siteorigin-panels'),
	};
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
		if (widgetClass === 'WP_Widget_Text' || widgetClass === 'AMP_Widget_Text')
			return (
				<>
					<TextEditor
						label={wp.i18n.__('Text', 'siteorigin-panels')}
						value={string(value.text)}
						change={(text) => patch({ text, filter: value.filter ?? true })}
					>
						<Markup
							label={wp.i18n.__('Text', 'siteorigin-panels')}
							value={string(value.text)}
							change={(text) => patch({ text, filter: value.filter ?? true })}
						/>
					</TextEditor>
					<Check value={value.filter ?? true} set={set('filter')}>
						{wp.i18n.__('Automatically add paragraphs', 'siteorigin-panels')}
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
							label={wp.i18n.__('Select images', 'siteorigin-panels')}
							pick={(files) => set('ids')(files.map((file) => file.id))}
						/>
						<span>
							{sprintf(wp.i18n.__('%d selected', 'siteorigin-panels'), ids.length)}
						</span>
						{ids.length > 0 && (
							<Button onClick={() => set('ids')([])}>
								{wp.i18n.__('Clear', 'siteorigin-panels')}
							</Button>
						)}
					</div>
					<div className="sop-fields">
						<Line
							type="number"
							label={wp.i18n.__('Columns', 'siteorigin-panels')}
							value={string(value.columns ?? 3)}
							change={set('columns')}
						/>
						<Select
							label={wp.i18n.__('Image size', 'siteorigin-panels')}
							value={string(value.size || 'thumbnail')}
							options={sizes}
							set={set('size')}
						/>
						<Select
							label={wp.i18n.__('Link to', 'siteorigin-panels')}
							value={string(value.link || 'post')}
							options={{
								post: wp.i18n.__('Attachment page', 'siteorigin-panels'),
								file: wp.i18n.__('Media file', 'siteorigin-panels'),
								none: wp.i18n.__('None', 'siteorigin-panels'),
							}}
							set={set('link')}
						/>
						<Check value={value.orderby_random} set={set('orderby_random')}>
							{wp.i18n.__('Random order', 'siteorigin-panels')}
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
						label={wp.i18n.__('Choose media', 'siteorigin-panels')}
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
								wp.i18n.__('Attachment %d', 'siteorigin-panels'),
								Number(value.attachment_id),
							)}
						</span>
					)}
				</div>
				<Line
					label={wp.i18n.__('Media URL', 'siteorigin-panels')}
					value={string(value.url)}
					change={(url) => patch({ url, attachment_id: 0 })}
				/>
				{kind === 'image' ? (
					<>
						<Line
							label={wp.i18n.__('Alternative text', 'siteorigin-panels')}
							value={string(value.alt)}
							change={set('alt')}
						/>
						<Line
							label={wp.i18n.__('Caption', 'siteorigin-panels')}
							value={string(value.caption)}
							change={set('caption')}
						/>
						<div className="sop-fields">
							<Select
								label={wp.i18n.__('Image size', 'siteorigin-panels')}
								value={string(value.size || 'medium')}
								options={{
									...sizes,
									custom: wp.i18n.__('Custom', 'siteorigin-panels'),
								}}
								set={set('size')}
							/>
							<Select
								label={wp.i18n.__('Link to', 'siteorigin-panels')}
								options={{
									none: wp.i18n.__('None', 'siteorigin-panels'),
									file: wp.i18n.__('Media file', 'siteorigin-panels'),
									post: wp.i18n.__('Attachment page', 'siteorigin-panels'),
									custom: wp.i18n.__('Custom URL', 'siteorigin-panels'),
								}}
								value={string(value.link_type || 'none')}
								set={set('link_type')}
							/>
							{value.size === 'custom' && (
								<>
									<Line
										type="number"
										label={wp.i18n.__('Width', 'siteorigin-panels')}
										value={string(value.width)}
										change={set('width')}
									/>
									<Line
										type="number"
										label={wp.i18n.__('Height', 'siteorigin-panels')}
										value={string(value.height)}
										change={set('height')}
									/>
								</>
							)}
						</div>
						{value.link_type === 'custom' && (
							<Line
								label={wp.i18n.__('Link URL', 'siteorigin-panels')}
								value={string(value.link_url)}
								change={set('link_url')}
							/>
						)}
						{value.link_type !== 'none' && (
							<Check value={value.link_target_blank} set={set('link_target_blank')}>
								{wp.i18n.__('Open link in a new tab', 'siteorigin-panels')}
							</Check>
						)}
					</>
				) : (
					<>
						<Check value={value.loop} set={set('loop')}>
							{wp.i18n.__('Loop', 'siteorigin-panels')}
						</Check>
						<Check value={value.autoplay} set={set('autoplay')}>
							{wp.i18n.__('Autoplay', 'siteorigin-panels')}
						</Check>
						<Select
							label={wp.i18n.__('Preload', 'siteorigin-panels')}
							options={{
								none: wp.i18n.__('None', 'siteorigin-panels'),
								metadata: wp.i18n.__('Metadata', 'siteorigin-panels'),
								auto: wp.i18n.__('Auto', 'siteorigin-panels'),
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
					label={wp.i18n.__('Title', 'siteorigin-panels')}
					value={string(value.title)}
					change={set('title')}
				/>
			)}
			{editor()}
		</div>
	);
}
