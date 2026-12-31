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
};
export function Picker({ kind = 'image', multiple = false, pick, label, ids = [] }: PickerInput) {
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
	function open() {
		if (!wp.media) {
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
			<Button icon="image" onClick={open}>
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
	onChange,
}: {
	label: string;
	id: unknown;
	url: unknown;
	onChange: (id: number | string, url: string) => void;
}) {
	const { attachment, external, fallback, present } = styleImage(id, url);
	const actions = useRef<HTMLDivElement>(null);
	const [preview, setPreview] = useState('');
	useEffect(() => {
		setPreview('');
		if (!attachment || !wp.media?.attachment) return;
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
					label={
						present
							? wp.i18n.__('Replace image', 'siteorigin-panels')
							: wp.i18n.__('Choose image', 'siteorigin-panels')
					}
					ids={[attachment]}
					pick={([file]) => onChange(file.id, file.url)}
				/>
				{(present || (!!id && id !== '0' && id !== 'false')) && (
					<Tool
						icon="remove"
						label={wp.i18n.__('Remove image', 'siteorigin-panels')}
						onClick={() => {
							// The removal button itself disappears on the next render.
							actions.current
								?.querySelector('button')
								?.focus({ preventScroll: true });
							onChange('', '');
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
					{external
						? wp.i18n.__('Fallback image URL', 'siteorigin-panels')
						: wp.i18n.__('Image URL', 'siteorigin-panels')}
				</span>
				<input
					type="url"
					placeholder="https://"
					value={fallback}
					onChange={(e) => onChange(external, e.target.value)}
				/>
			</label>
		</fieldset>
	);
}
