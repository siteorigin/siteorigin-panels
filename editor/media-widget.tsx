import { config } from './config.ts';
import { Check, Line, Select } from './core-inputs.tsx';
import { string, type Data } from './layout.ts';
import { Picker, type Attachment, type Kind } from './media.tsx';
import { MediaSelection } from './media-selection.tsx';
import { Button } from './ui.tsx';

const { sprintf } = wp.i18n;

type Props = { widgetClass: string; value: Data; onChange: (value: Data) => void };
type Choices = Record<string, string>;

/** WordPress adds registered image sizes and plugins may adjust any
 * widget's choices. The selected value can outlive its registration. */
function choices(keys: string[] | undefined, labels: Choices) {
	if (!Array.isArray(keys)) return labels;
	return Object.fromEntries(
		keys.map((key) => [
			key,
			Object.prototype.hasOwnProperty.call(labels, key) ? labels[key] : key,
		]),
	);
}

function counts(first = 1, last = 9) {
	const labels: Choices = {};
	if (Number.isSafeInteger(first) && Number.isSafeInteger(last) && last - first <= 100)
		for (let n = first; n <= last; n++) labels[n] = String(n);
	return labels;
}

export function MediaWidget({ widgetClass, value, onChange }: Props) {
	const schema = config.mediaWidgets?.[widgetClass];
	const picker = wp.element.useRef<HTMLDivElement>(null);
	const current = (key: string, fallback: unknown = '') =>
		value[key] ?? schema?.[key]?.default ?? fallback;
	const patch = (input: Data) => onChange({ ...value, ...input });
	const set = (key: string) => (v: unknown) => patch({ [key]: v });
	const kind = widgetClass.replace('WP_Widget_Media_', '').toLowerCase() as Kind | 'gallery';
	const gallery = kind === 'gallery';
	const size = string(current('size', gallery ? 'thumbnail' : 'medium'));
	const link = string(current('link_type', gallery ? 'post' : 'custom'));
	const linked = link !== 'none';
	function sizeControl() {
		const labels = Object.values(config.styles.widget).find(
			(field) => field.type === 'image_size',
		)?.options;
		const sizes = choices(schema?.size?.enum, {
			...labels,
			thumbnail: wp.i18n.__('Thumbnail', 'siteorigin-panels'),
			medium: wp.i18n.__('Medium', 'siteorigin-panels'),
			large: wp.i18n.__('Large', 'siteorigin-panels'),
			full: wp.i18n.__('Full size', 'siteorigin-panels'),
			custom: wp.i18n.__('Custom', 'siteorigin-panels'),
		});
		// Core includes "custom" in both lists, but only the Image widget
		// has individual width and height fields.
		if (gallery) delete sizes.custom;
		return (
			<Select
				label={wp.i18n.__('Image size', 'siteorigin-panels')}
				options={sizes}
				value={size}
				set={set('size')}
			/>
		);
	}
	function linkControl() {
		const links: Choices = {
			none: wp.i18n.__('None', 'siteorigin-panels'),
			file: wp.i18n.__('Media file', 'siteorigin-panels'),
			post: wp.i18n.__('Attachment page', 'siteorigin-panels'),
		};
		if (!gallery) links.custom = wp.i18n.__('Custom URL', 'siteorigin-panels');
		return (
			<Select
				label={wp.i18n.__('Link to', 'siteorigin-panels')}
				options={choices(schema?.link_type?.enum, links)}
				value={link}
				set={set('link_type')}
			/>
		);
	}
	if (gallery) {
		const selected = current('ids', []);
		const ids = (Array.isArray(selected) ? selected : string(selected).split(','))
			.map(Number)
			.filter((id) => Number.isSafeInteger(id) && id > 0);
		const change = (next: number[]) => {
			if (!next.length) picker.current?.querySelector('button')?.focus();
			if (next.length !== ids.length || next.some((id, i) => id !== ids[i]))
				patch({ ids: next });
		};
		const columns = counts(schema?.columns?.minimum, schema?.columns?.maximum);
		const label = wp.i18n.__('Columns', 'siteorigin-panels');
		const count = string(current('columns', 3));
		return (
			<>
				<div className="sop-actions" ref={picker}>
					<Picker
						multiple
						ids={ids}
						label={wp.i18n.__('Select images', 'siteorigin-panels')}
						pick={(files) => change(files.map((file) => file.id))}
					/>
					<span>
						{sprintf(wp.i18n.__('%d selected', 'siteorigin-panels'), ids.length)}
					</span>
					{ids.length > 0 && (
						<Button onClick={() => change([])}>
							{wp.i18n.__('Clear', 'siteorigin-panels')}
						</Button>
					)}
				</div>
				<MediaSelection ids={ids} change={change} />
				<div className="sop-fields">
					{Object.keys(columns).length ? (
						<Select
							label={label}
							options={columns}
							value={count}
							set={(next) => patch({ columns: Number(next) })}
						/>
					) : (
						<Line type="number" label={label} value={count} change={set('columns')} />
					)}
					{sizeControl()}
					{linkControl()}
					<Check value={current('orderby_random')} set={set('orderby_random')}>
						{wp.i18n.__('Random order', 'siteorigin-panels')}
					</Check>
				</div>
			</>
		);
	}
	const id = Number(current('attachment_id'));
	const attached = Number.isSafeInteger(id) && id > 0;
	const url = string(current('url'));
	const external = !!url && !attached;
	function pick([file]: Attachment[]) {
		// Accepting a preselected attachment must not reset a custom crop,
		// caption, alt text or the URL saved on an older site.
		if (!file?.id || file.id === id || !file.url) return;
		patch({
			attachment_id: file.id,
			url: file.url,
			...(kind === 'image'
				? {
						alt: file.alt || '',
						caption: file.caption || '',
						size,
						width: size === 'custom' && value.width ? value.width : file.width,
						height: size === 'custom' && value.height ? value.height : file.height,
					}
				: {}),
		});
	}
	function line(key: string, label: string, type = 'text') {
		if (schema && !schema[key]) return null;
		return (
			<Line
				key={key}
				label={label}
				value={string(current(key))}
				type={type}
				change={set(key)}
			/>
		);
	}
	function image() {
		return (
			<>
				{line('alt', wp.i18n.__('Alternative text', 'siteorigin-panels'))}
				{(!schema || schema.caption) && (
					<label className="sop-field">
						<span>{wp.i18n.__('Caption', 'siteorigin-panels')}</span>
						<textarea
							rows={2}
							value={string(current('caption'))}
							onChange={(event) => set('caption')(event.target.value)}
						/>
					</label>
				)}
				<div className="sop-fields">
					{!external && sizeControl()}
					{linkControl()}
					{(external || size === 'custom') && (
						<>
							{line('width', wp.i18n.__('Width', 'siteorigin-panels'), 'number')}
							{line('height', wp.i18n.__('Height', 'siteorigin-panels'), 'number')}
						</>
					)}
				</div>
				{link === 'custom' && line('link_url', wp.i18n.__('Link URL', 'siteorigin-panels'))}
				{linked && (
					<Check value={current('link_target_blank')} set={set('link_target_blank')}>
						{wp.i18n.__('Open link in a new tab', 'siteorigin-panels')}
					</Check>
				)}
				<details>
					<summary>{wp.i18n.__('Advanced image settings', 'siteorigin-panels')}</summary>
					<div className="sop-fields">
						{line(
							'image_title',
							wp.i18n.__('Image title attribute', 'siteorigin-panels'),
						)}
						{line(
							'image_classes',
							wp.i18n.__('Image CSS classes', 'siteorigin-panels'),
						)}
						{linked &&
							line(
								'link_classes',
								wp.i18n.__('Link CSS classes', 'siteorigin-panels'),
							)}
						{linked &&
							line('link_rel', wp.i18n.__('Link relationship', 'siteorigin-panels'))}
					</div>
				</details>
			</>
		);
	}
	function playback() {
		const video = kind === 'video';
		const formats = video
			? ['mp4', 'm4v', 'webm', 'ogv', 'flv']
			: ['mp3', 'ogg', 'flac', 'm4a', 'wav'];
		return (
			<>
				<Check value={current('loop')} set={set('loop')}>
					{wp.i18n.__('Loop', 'siteorigin-panels')}
				</Check>
				{schema?.autoplay && (
					<Check value={current('autoplay')} set={set('autoplay')}>
						{wp.i18n.__('Autoplay', 'siteorigin-panels')}
					</Check>
				)}
				<Select
					label={wp.i18n.__('Preload', 'siteorigin-panels')}
					options={choices(schema?.preload?.enum, {
						none: wp.i18n.__('None', 'siteorigin-panels'),
						metadata: wp.i18n.__('Metadata', 'siteorigin-panels'),
						auto: wp.i18n.__('Auto', 'siteorigin-panels'),
					})}
					value={string(current('preload', video ? 'metadata' : 'none'))}
					set={set('preload')}
				/>
				<details>
					<summary>{wp.i18n.__('Alternative sources', 'siteorigin-panels')}</summary>
					<div className="sop-fields">
						{formats.map((format) => line(format, format.toUpperCase(), 'url'))}
					</div>
					{video && (!schema || schema.content) && (
						<label className="sop-field">
							<span>{wp.i18n.__('Video tracks (HTML)', 'siteorigin-panels')}</span>
							<textarea
								className="sop-code"
								rows={3}
								value={string(value.content)}
								onChange={(event) => set('content')(event.target.value)}
							/>
						</label>
					)}
				</details>
			</>
		);
	}
	return (
		<>
			<div className="sop-actions" ref={picker}>
				<Picker
					kind={kind}
					label={wp.i18n.__('Choose media', 'siteorigin-panels')}
					ids={attached ? [id] : []}
					pick={pick}
				/>
				{attached && kind !== 'image' && (
					<span>{sprintf(wp.i18n.__('Attachment %d', 'siteorigin-panels'), id)}</span>
				)}
				{attached && (
					<Button
						onClick={() => {
							picker.current?.querySelector('button')?.focus();
							patch({ attachment_id: 0, url: '' });
						}}
					>
						{wp.i18n.__('Remove media', 'siteorigin-panels')}
					</Button>
				)}
			</div>
			{attached && kind === 'image' && <MediaSelection ids={[id]} />}
			<Line
				label={wp.i18n.__('Media URL', 'siteorigin-panels')}
				value={url}
				change={(url) => patch({ url, attachment_id: 0 })}
			/>
			{kind === 'image' ? image() : playback()}
		</>
	);
}
