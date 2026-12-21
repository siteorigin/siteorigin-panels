import { string } from './layout.ts';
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
	const value = string(url);
	const [preview, setPreview] = useState('');
	useEffect(() => {
		setPreview('');
		if (!Number.isSafeInteger(Number(id)) || Number(id) <= 0 || !wp.media?.attachment) return;
		let active = true;
		const model = wp.media.attachment(Number(id));
		function ready() {
			if (active) setPreview(model.get('sizes')?.thumbnail?.url || model.get('url') || '');
		}
		if (model.get('url')) ready();
		else model.fetch().done(ready);
		return () => {
			active = false;
		};
	}, [id]);
	return (
		<fieldset className="sop-field sop-image-field">
			<legend>{label}</legend>
			{preview && <img src={preview} alt="" />}
			<div className="sop-actions">
				<Picker
					label={
						id
							? wp.i18n.__('Replace image', 'siteorigin-panels')
							: wp.i18n.__('Choose image', 'siteorigin-panels')
					}
					ids={[Number(id)]}
					pick={([file]) => onChange(file.id, file.url)}
				/>
				{(!!id || value !== '') && (
					<Tool
						icon="remove"
						label={wp.i18n.__('Remove image', 'siteorigin-panels')}
						onClick={() => onChange('', '')}
					/>
				)}
			</div>
			<label className="sop-url">
				<span>{wp.i18n.__('Image URL', 'siteorigin-panels')}</span>
				<input
					type="url"
					placeholder="https://"
					value={value}
					onChange={(e) => onChange('', e.target.value)}
				/>
			</label>
		</fieldset>
	);
}
