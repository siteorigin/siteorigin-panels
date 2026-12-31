import { config } from './config.ts';
import { attachmentId } from './media-ids.ts';
import { styleImage } from './style-image.ts';
import { Button, Tool, Message } from './ui.tsx';
const { useEffect, useRef, useState } = wp.element;
export type Attachment = {
	id: number;
	url: string;
	title?: string;
	alt?: string;
	caption?: string;
	width?: number;
	height?: number;
	filename?: string;
	sizes?: Record<string, { url: string; width: number; height: number }>;
};
export type Kind = 'image' | 'audio' | 'video';
type PickerInput = {
	kind?: Kind;
	multiple?: boolean;
	pick: (files: Attachment[]) => void;
	label: string;
	ids?: number[];
	showAttachment?: boolean;
};

/** Removal unmounts its own button. Return focus to the action that can
 * supply a replacement, or to the gallery's access note. */
export function focusMedia(actions: HTMLElement | null, url?: HTMLInputElement | null) {
	const target =
		config.canUpload === false && url
			? url
			: actions?.querySelector<HTMLElement>('[data-so-media-picker]');
	target?.focus({ preventScroll: true });
}

export function Picker({
	kind = 'image',
	multiple = false,
	pick,
	label,
	ids = [],
	showAttachment = false,
}: PickerInput) {
	const frame = useRef<any>(null);
	const [error, setError] = useState(false);
	useEffect(
		() => () => {
			frame.current?.off('select');
			frame.current?.remove();
			frame.current = null;
		},
		[],
	);
	if (config.canUpload === false)
		return (
			<>
				{showAttachment && ids[0] > 0 && (
					<span>
						{wp.i18n.sprintf(wp.i18n.__('Attachment %d', 'siteorigin-panels'), ids[0])}
					</span>
				)}
				<span data-so-media-picker tabIndex={-1}>
					{wp.i18n.__(
						'Your account cannot choose files from the Media Library.',
						'siteorigin-panels',
					)}
				</span>
			</>
		);
	function open() {
		if (typeof wp.media !== 'function') {
			setError(true);
			return;
		}
		frame.current?.remove();
		const picker = wp.media({
			title: label,
			library: { type: kind },
			button: { text: wp.i18n.__('Use selection', 'siteorigin-panels') },
			// In a gallery, a plain click should extend the selection. The
			// default multi-select mode replaces it unless a modifier is held.
			multiple: multiple ? 'add' : false,
		});
		frame.current = picker;
		picker.on('open', () => {
			const selected = picker.state().get('selection');
			ids.filter((id) => Number.isSafeInteger(id) && id > 0).forEach((id) =>
				selected.add(wp.media.attachment(id)),
			);
		});
		picker.on('select', () => {
			const files = picker
				.state()
				.get('selection')
				.map((model: any) => model.toJSON());
			if (files.length) pick(files);
		});
		picker.open();
	}
	return (
		<>
			<Button data-so-media-picker icon="image" onClick={open}>
				{label}
			</Button>
			{error && (
				<Message error>
					{wp.i18n.__('The media library could not be opened.', 'siteorigin-panels')}
				</Message>
			)}
		</>
	);
}
export function ImageField({
	label,
	id,
	url,
	select,
	setUrl,
}: {
	label: string;
	id: unknown;
	url: unknown;
	select: (id: number | '') => void;
	setUrl: (url: string) => void;
}) {
	const { attachment, external, fallback, present } = styleImage(id, url);
	const primary = !!(attachment || external || (id && id !== '0' && id !== 'false'));
	const actions = useRef<HTMLDivElement>(null);
	const address = useRef<HTMLInputElement>(null);
	const [preview, setPreview] = useState('');
	useEffect(() => {
		setPreview('');
		if (!attachment || config.canUpload === false || !wp.media?.attachment) return;
		let active = true;
		const model = wp.media.attachment(attachment);
		function ready() {
			if (active) setPreview(model.get('sizes')?.thumbnail?.url || model.get('url') || '');
		}
		if (model.get('url')) ready();
		else model.fetch().done(ready);
		return () => {
			active = false;
		};
	}, [attachment]);
	return (
		<fieldset className="sop-field sop-image-field">
			<legend>{label}</legend>
			{preview && <img src={preview} alt="" />}
			<div className="sop-actions" ref={actions}>
				<Picker
					showAttachment
					label={
						present
							? wp.i18n.__('Replace image', 'siteorigin-panels')
							: wp.i18n.__('Choose image', 'siteorigin-panels')
					}
					ids={[attachment]}
					pick={([file]) => {
						// Selection owns only the ID. The fallback is a separate
						// author-supplied URL, never a copy of a library URL.
						const next = attachmentId(file.id);
						if (next && next !== attachment) select(next);
					}}
				/>
				{(primary || fallback) && (
					<Tool
						icon="remove"
						label={
							primary && fallback
								? wp.i18n.__('Use fallback image only', 'siteorigin-panels')
								: wp.i18n.__('Remove image', 'siteorigin-panels')
						}
						onClick={() => {
							focusMedia(actions.current, address.current);
							if (primary) select('');
							else setUrl('');
						}}
					/>
				)}
			</div>
			{external && (
				<label className="sop-url">
					<span>{wp.i18n.__('Image URL', 'siteorigin-panels')}</span>
					<input value={external} readOnly />
				</label>
			)}
			<label className="sop-url">
				<span>
					{attachment || external
						? wp.i18n.__('Fallback image URL', 'siteorigin-panels')
						: wp.i18n.__('Image URL', 'siteorigin-panels')}
				</span>
				<input
					ref={address}
					type="url"
					placeholder="https://"
					value={fallback}
					onChange={(e) => setUrl(e.target.value)}
				/>
			</label>
		</fieldset>
	);
}
