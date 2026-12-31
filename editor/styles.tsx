import { bool, detached, record, string, fields, type Data } from './layout.ts';
import { searchCase } from './locale.ts';
import {
	config,
	display,
	legacy,
	type Scope,
	type StyleField,
	type StyleContext,
} from './config.ts';
import { swatches } from './presets.ts';
import { readColor, rgba, shadowAlpha } from './colors.ts';
import { ImageField } from './media.tsx';
import { styleImage } from './style-image.ts';
import { Button, Confirm, ExtensionGuard, ExtensionNotice, Icon, Search, Tool } from './ui.tsx';
import { editorFilter } from './hooks.ts';
import { canReturn } from './focus.ts';
import { ExtensionContext } from './extensions.ts';
import {
	FormStatus,
	MediaValues,
	resetCompanions,
	ServerStyle,
	supplied,
	useStyleForm,
	VideoStyle,
	type StyleForm,
} from './style-extensions.tsx';

const { sprintf } = wp.i18n;
const { useState } = wp.element;

type ControlProps = {
	spec: StyleField;
	name: string;
	parentLabel?: string;
	style: Data;
	onChange: (next: Data) => void;
	context: StyleContext;
	form: StyleForm;
};

function Color({
	value,
	set,
	label,
	alphaLabel,
	separate,
}: {
	value: string;
	set: (value: string) => void;
	label: string;
	alphaLabel?: string;
	separate?: { percent: number; update: (percent: number) => void };
}) {
	const color = readColor(value);
	const opacity =
		alphaLabel && sprintf(wp.i18n.__('%s opacity', 'siteorigin-panels'), alphaLabel);
	const alpha = separate ? separate.percent / 100 : (color?.alpha ?? 1);
	const percent = Math.round(alpha * 100);
	const input = wp.element.useRef<HTMLInputElement>(null);
	const preference = legacy().wpColorPickerOptions?.palettes;
	const palette = wp.element.useMemo(() => {
		const source =
			preference === undefined || preference === true
				? wp.data?.select?.('core/block-editor')?.getSettings?.()?.colors
				: preference;
		return swatches(source).filter(({ color }) => CSS.supports('color', color));
	}, [preference]);
	return (
		<>
			<span className="sop-color-input">
				<input
					type="color"
					aria-label={sprintf(wp.i18n.__('Pick %s', 'siteorigin-panels'), label)}
					className={alpha < 1 ? 'sop-translucent' : undefined}
					style={
						alpha < 1
							? ({ '--sop-color-alpha': alpha } as React.CSSProperties)
							: undefined
					}
					value={color?.hex ?? '#ffffff'}
					onChange={(e) => {
						const chosen = readColor(e.target.value);
						set(
							chosen && color && color.alpha < 1
								? rgba(chosen, color.alpha)
								: e.target.value,
						);
					}}
				/>
				<input
					ref={input}
					value={value}
					onChange={(e) => set(e.target.value)}
					aria-label={label}
					placeholder={wp.i18n.__('Inherit', 'siteorigin-panels')}
				/>
				{value && (
					<Tool
						icon="close"
						label={sprintf(wp.i18n.__('Clear %s', 'siteorigin-panels'), label)}
						onClick={() => {
							input.current?.focus({ preventScroll: true });
							set('');
						}}
					/>
				)}
			</span>
			{opacity && color && (
				<label className="sop-field">
					<span>
						{opacity}{' '}
						<span className="sop-percent" aria-hidden="true">
							{percent}%
						</span>
					</span>
					<input
						type="range"
						min={0}
						max={100}
						value={percent}
						aria-label={opacity}
						aria-valuetext={percent + '%'}
						onChange={(event) => {
							const next = Number(event.target.value);
							if (separate) separate.update(next);
							else set(rgba(color, next / 100));
						}}
					/>
				</label>
			)}
			{!!palette.length && (
				<div
					className="sop-swatches sop-palette"
					role="group"
					aria-label={sprintf(wp.i18n.__('Palette for %s', 'siteorigin-panels'), label)}
				>
					{palette.map(({ color, name }) => (
						<Button
							key={color}
							style={{ backgroundColor: color }}
							label={sprintf(
								wp.i18n.__('Use %1$s for %2$s', 'siteorigin-panels'),
								display(name),
								label,
							)}
							aria-pressed={value.toLowerCase() === color.toLowerCase()}
							onClick={() => set(color)}
						>
							<Icon name="check" size={14} />
						</Button>
					))}
				</div>
			)}
		</>
	);
}

const defaultUnits = ['px', '%', 'em', 'rem', 'vw', 'vh', 'vmin', 'vmax', 'ch', 'pt'];
function Measure({
	value,
	set,
	label,
	multiple,
}: {
	value: string;
	set: (value: string) => void;
	label: string;
	multiple?: boolean;
}) {
	const units = config.measurements ?? defaultUnits;
	const values = value.trim().split(/\s+/);
	const simple = values.every((x) => !x || /^-?(?:\d+(?:\.\d*)?|\.\d+)(?:[a-z]+|%)?$/i.test(x));
	const suffix = simple ? value.trim().match(/[A-Za-z%]+$/)?.[0] : undefined;
	const [unit, setUnit] = useState(units[0] ?? '');
	const editedFrom = wp.element.useRef<string | null>(null);
	function changeUnit(next: string) {
		if (!simple || !value.trim()) return;
		set(values.map((x) => x.replace(/[a-z%]*$/i, next)).join(' '));
	}
	function addUnits() {
		// Merely tabbing through a field must not reformat saved spacing or a numeric zero.
		const original = editedFrom.current;
		editedFrom.current = null;
		if (original === null || original === value || !simple || !unit) return;
		const next = value.replace(/\S+/g, (x) =>
			Number.isFinite(Number(x)) && Number(x) !== 0 ? x + unit : x,
		);
		if (next !== value) set(next);
	}
	return (
		<span className="sop-measure">
			<input
				type="text"
				placeholder={multiple ? '0px 0px' : '0px'}
				value={value}
				aria-label={label}
				onChange={(e) => {
					editedFrom.current ??= value;
					if (suffix && units.includes(suffix)) setUnit(suffix);
					set(e.target.value);
				}}
				onBlur={addUnits}
			/>
			<select
				value={suffix ?? unit}
				aria-label={sprintf(wp.i18n.__('%s unit', 'siteorigin-panels'), label)}
				onChange={(e) => {
					setUnit(e.target.value);
					changeUnit(e.target.value);
				}}
				disabled={!simple || units.length === 0}
			>
				{suffix && !units.includes(suffix) && (
					<option value={suffix} disabled>
						{suffix}
					</option>
				)}
				{units.map((u) => (
					<option key={u} value={u}>
						{u}
					</option>
				))}
			</select>
		</span>
	);
}

let nextRadio = 0;
function Radio({
	label,
	options,
	value,
	set,
}: {
	label: string;
	options: [string, string][];
	value: string;
	set: (value: string) => void;
}) {
	// useId is not present in WordPress versions that include React 17.
	const [group] = useState(() => 'sop-radio-' + ++nextRadio);
	return (
		<fieldset className="sop-field">
			<legend>{label}</legend>
			{options.map(([id, title]) => (
				<label className="sop-check" key={id}>
					<input
						type="radio"
						name={group}
						value={id}
						checked={value === id}
						onChange={() => set(id)}
					/>
					{display(title)}
				</label>
			))}
		</fieldset>
	);
}

function Control({ spec, name, parentLabel, style, onChange, context, form }: ControlProps) {
	const label = display(spec.label || spec.name || name);
	const raw = style[name] ?? spec.default;
	const value = string(raw);
	const set = (input: unknown) => {
		const next = { ...style };
		if (input === '' && spec.default === undefined) delete next[name];
		else next[name] = input;
		onChange(next);
	};
	const options = Object.entries(spec.options || {});
	const custom = editorFilter<React.ReactNode>('styleControl', null, {
		spec,
		name,
		label,
		style: context.style,
		value: context.style[name] ?? detached(spec.default),
		onChange: (input: unknown) => set(detached(input)),
		onChangeStyle: (next: Data) => {
			if (record(next)) onChange(detached(next));
		},
		context,
	});
	if (!custom.ok) return <ExtensionNotice />;
	if (custom.value) return <ExtensionGuard name="styleControl">{custom.value}</ExtensionGuard>;
	if (supplied(spec)) {
		if (!form.ready) return null;
		const markup = form.markup?.[name];
		if (typeof markup === 'string' && markup)
			return <ServerStyle name={name} label={label} patch={form.patch} markup={markup} />;
	}
	switch (spec.type) {
		case 'video_background':
			return <VideoStyle name={name} label={label} style={style} onChange={onChange} />;
		case 'toggle':
		case 'checkbox':
			return (
				<div className="sop-group-toggle">
					<label className="sop-check">
						<input
							type="checkbox"
							checked={bool(raw)}
							onChange={(e) => set(e.target.checked)}
						/>
						{label}
					</label>
					{spec.fields && (
						<div className="sop-fields" hidden={!bool(raw)}>
							{Object.entries(spec.fields).map(([id, field]) => {
								const child = id.startsWith(name + '_') ? id : name + '_' + id;
								return (
									<div
										key={id}
										className={fieldClass(child, field)}
										data-so-style-field={child}
									>
										<Control
											name={child}
											parentLabel={id === 'color' ? label : undefined}
											spec={field}
											style={style}
											onChange={onChange}
											context={context}
											form={form}
										/>
									</div>
								);
							})}
						</div>
					)}
				</div>
			);
		case 'multi-select':
		case 'checkboxes': {
			const selected = Array.isArray(raw)
				? raw.map(String)
				: Object.values(fields(raw)).map(String);
			return (
				<fieldset className="sop-field">
					<legend>{label}</legend>
					{options.map(([id, title]) => (
						<label className="sop-check" key={id}>
							<input
								type="checkbox"
								checked={selected.includes(id)}
								onChange={(e) => {
									const next = e.target.checked
										? [...selected, id]
										: selected.filter((i) => i !== id);
									set(
										spec.type === 'multi-select'
											? Object.fromEntries(next.map((id) => [id, id]))
											: next,
									);
								}}
							/>
							{display(title)}
						</label>
					))}
				</fieldset>
			);
		}
		case 'image':
			return (
				<>
					<MediaValues name={name} id={raw} url={style[name + '_fallback']} />
					<ImageField
						label={label}
						id={raw}
						url={style[name + '_fallback']}
						select={(image) => onChange({ ...style, [name]: image })}
						setUrl={(url) => onChange({ ...style, [name + '_fallback']: url })}
					/>
				</>
			);
		case 'color': {
			const pair = shadowAlpha(name, value, style);
			return (
				<div className="sop-field">
					<span>{label}</span>
					<Color
						value={value}
						label={label}
						set={set}
						alphaLabel={bool(spec.alpha) ? (parentLabel ?? label) : undefined}
						separate={
							pair && {
								percent: pair.percent,
								update: (percent) => onChange({ ...style, [pair.key]: percent }),
							}
						}
					/>
				</div>
			);
		}
		case 'measurement':
		case 'multi-measurement':
			return (
				<div className="sop-field">
					<span>{label}</span>
					<Measure
						label={label}
						value={value}
						set={set}
						multiple={spec.multiple || spec.type === 'multi-measurement'}
					/>
				</div>
			);
		case 'radio':
			return <Radio options={options} set={set} label={label} value={value} />;
		case 'image_size':
		case 'select':
			return (
				<label className="sop-field">
					<span>{label}</span>
					<select value={value} onChange={(e) => set(e.target.value)}>
						{!Object.prototype.hasOwnProperty.call(spec.options || {}, value) && (
							<option value={value}>
								{value || wp.i18n.__('Default', 'siteorigin-panels')}
							</option>
						)}
						{options.map(([id, title]) => (
							<option key={id} value={id}>
								{display(title)}
							</option>
						))}
					</select>
				</label>
			);
		case 'textarea':
		case 'code':
			return (
				<label className="sop-field sop-span">
					<span>{label}</span>
					<textarea
						className={spec.type === 'code' ? 'sop-code' : ''}
						rows={4}
						spellCheck={spec.type !== 'code'}
						value={value}
						onChange={(e) => set(e.target.value)}
					/>
				</label>
			);
		case 'slider':
		case 'range':
			return (
				<label className="sop-field">
					<span>
						{label} <output>{value}</output>
					</span>
					<input
						type="range"
						min={spec.min ?? 0}
						max={spec.max ?? 100}
						step={spec.step ?? 1}
						value={value}
						onChange={(e) => set(Number(e.target.value))}
					/>
				</label>
			);
		case 'hidden':
			return null;
		default:
			return (
				<label className="sop-field">
					<span>{label}</span>
					<input
						data-so-style-input={name}
						name={'style[' + name + ']'}
						type={
							['number', 'url', 'date', 'time', 'email', 'datetime-local'].includes(
								spec.type,
							)
								? spec.type
								: 'text'
						}
						value={value}
						placeholder={spec.placeholder}
						min={spec.min}
						max={spec.max}
						step={spec.step}
						onChange={(e) => set(e.target.value)}
					/>
				</label>
			);
	}
}

function fieldClass(key: string, spec: StyleField) {
	return (
		'style-field-wrapper sop-control sop-control--' +
		spec.type +
		(/^[a-z0-9_-]+$/i.test(key) ? ' so-field-' + key : '')
	);
}

function ordered<T extends { priority?: number }>(items: Record<string, T>): [string, T][] {
	return Object.entries(items)
		.filter(([, item]) => !!item)
		.sort(([, a], [, b]) => (a.priority || 0) - (b.priority || 0));
}
// Older layouts may include options from extensions that are disabled
// today. Reset the fields this form can edit, including inactive toggle
// children, and keep all other keys in the draft.
function defaultsFor(style: Data, specs: Record<string, StyleField>, form: StyleForm) {
	const remaining = { ...style };
	function remove(name: string, spec: StyleField) {
		if (!spec || spec.type === 'hidden' || (!form.ready && supplied(spec))) return;
		delete remaining[name];
		if (spec.type === 'image' || spec.type === 'video_background')
			delete remaining[name + '_fallback'];
		if (spec.type === 'color' && bool(spec.alpha)) {
			const pair = shadowAlpha(name, string(style[name]), style);
			if (pair) {
				// This field also edits the old split opacity. A stale zero
				// would hide the next hex color after a reset. Explicitly
				// registered companion fields keep their own reset rules.
				const siblings = specs[name.replace(/_color$/, '')]?.fields;
				if (!specs[pair.key] && !siblings?.opacity && !siblings?.[pair.key])
					delete remaining[pair.key];
			}
		}
		if (spec.type === 'toggle' || spec.type === 'checkbox') {
			for (const [id, child] of Object.entries(spec.fields || {})) {
				remove(id.startsWith(name + '_') ? id : name + '_' + id, child);
			}
		}
	}
	for (const [name, spec] of Object.entries(specs)) remove(name, spec);
	return remaining;
}

export function Styles({
	type,
	style,
	widgetClass,
	cellIndex,
	onChange,
}: StyleContext & { onChange: (next: Data) => void }) {
	// A control may update several related values at once. Never expose the
	// shared row, cell or widget draft to a third-party callback.
	const builderType = wp.element.useContext(ExtensionContext)?.owner.config?.builderType;
	const context = { type, style: detached(style), widgetClass, cellIndex, builderType };
	const [search, setSearch] = useState('');
	const [reset, confirmReset] = useState(false);
	let specs = config.styles[type] || {};
	const scoped = builderType && config.styleOverrides?.[builderType]?.[type];
	if (scoped) specs = { ...specs, ...scoped };
	let failed = false;
	if (
		wp.hooks?.hasFilter?.('siteorigin.panels.styleFields') !== false ||
		wp.hooks?.hasFilter?.('siteorigin.panels.styleControl') !== false
	) {
		const filtered = editorFilter('styleFields', detached(specs), context);
		if (!filtered.ok) failed = true;
		else specs = filtered.value;
	}
	const form = useStyleForm(specs, context, onChange);
	wp.element.useEffect(() => {
		if (!form.version) return;
		// Both reset and retry rebuild the controls, removing the active
		// button. Wait for WordPress to release any confirmation dialog.
		const frame = requestAnimationFrame(() => {
			const search =
				form.root.current?.querySelector<HTMLInputElement>('.sop-style-search input');
			// WebKit restores the parent modal itself after a pointer click.
			const owner = search?.closest<HTMLElement>('.sop-modal');
			if (search && canReturn(search, owner ?? undefined)) search.focus();
		});
		return () => cancelAnimationFrame(frame);
	}, [form.root, form.version]);
	if (failed) return <ExtensionNotice />;
	function change(next: Data) {
		// Older add-ons render an absent trigger as “enter”, even when
		// their slide form shows “slide display”. Record that selection
		// only when the author actually chooses a slide animation.
		if (
			scoped &&
			scoped.animation_event &&
			specs.animation_event?.default === 'slide_display' &&
			next.animation_event === undefined &&
			style.animation_event === undefined &&
			['animation_type', 'animation_type_slide_out'].some(
				(key) => next[key] && next[key] !== style[key],
			)
		)
			return onChange({ ...next, animation_event: 'slide_display' });
		onChange(next);
	}
	const groups = { ...config.styleGroups[type] };
	const remaining = defaultsFor(style, specs, form);
	const query = searchCase(search.trim());
	const byGroup = new Map<string, [string, StyleField][]>();
	const hidden = new Set<string>();
	// Keep inactive settings in the document. A direct search can still
	// locate them before an image or border color has been chosen.
	if (!query) {
		const source = specs.background_image_attachment;
		if (
			source?.type === 'image' &&
			!styleImage(
				style.background_image_attachment ?? source.default,
				style.background_image_attachment_fallback,
			).present
		) {
			for (const key of [
				'background_display',
				'background_image_size',
				'background_image_opacity',
				'background_image_alt',
			])
				hidden.add(key);
		}
		const border = specs.border_color;
		if (border?.type === 'color' && !string(style.border_color ?? border.default).trim())
			hidden.add('border_thickness');
	}
	for (const [id, spec] of ordered<StyleField>(specs)) {
		if (!spec || spec.type === 'hidden') continue;
		const group = spec.group || 'theme';
		if (
			query &&
			!searchCase(
				[
					id,
					id.replace(/[_-]+/g, ' '),
					spec.label,
					spec.name,
					group,
					groups[group]?.name,
					groups[group]?.label,
				].join(' '),
			).includes(query)
		)
			hidden.add(id);
		if (!groups[group]) groups[group] = { name: group, priority: 100 };
		if (!byGroup.has(group)) byGroup.set(group, []);
		byGroup.get(group)?.push([id, spec]);
	}
	const list = ordered(groups).filter(([id]) => byGroup.has(id));
	return (
		<div className="sop-styles" ref={form.root} key={form.version}>
			<div className="sop-style-search">
				<Search
					value={search}
					set={setSearch}
					placeholder={wp.i18n.__('Search settings', 'siteorigin-panels')}
				/>
			</div>
			<FormStatus form={form} />
			{(!list.length ||
				[...byGroup.values()].every((entries) =>
					entries.every(([id]) => hidden.has(id)),
				)) && <p>{wp.i18n.__('No settings match your search.', 'siteorigin-panels')}</p>}
			{list.map(([id, group], index) => {
				const entries = byGroup.get(id) || [];
				const count = entries.filter(([key]) =>
					Object.prototype.hasOwnProperty.call(style, key),
				).length;
				return (
					<details
						className="sop-section"
						data-so-style-group={id}
						key={id}
						hidden={entries.every(([key]) => hidden.has(key))}
						open={!!query || index === 0}
					>
						<summary>
							<Icon name="chevron" />
							{group.label || group.name || id}
							{count > 0 && <span className="sop-counter">{count}</span>}
						</summary>
						<div className="sop-fields">
							{entries.map(([key, spec]) => (
								<div
									key={key}
									data-so-style-field={key}
									className={fieldClass(key, spec)}
									hidden={hidden.has(key)}
								>
									<Control
										name={key}
										spec={spec}
										style={style}
										context={context}
										form={form}
										onChange={change}
									/>
									{spec.description && (
										<p className="sop-help">{display(spec.description)}</p>
									)}
								</div>
							))}
						</div>
					</details>
				);
			})}
			{Object.keys(style).length > Object.keys(remaining).length && (
				<Button tone="plain" icon="undo" onClick={() => confirmReset(true)}>
					{wp.i18n.__('Reset styles', 'siteorigin-panels')}
				</Button>
			)}
			{reset && (
				<Confirm
					title={wp.i18n.__('Reset styles?', 'siteorigin-panels')}
					accept={wp.i18n.__('Reset styles', 'siteorigin-panels')}
					warning
					ok={() => {
						const restored = resetCompanions(remaining, form);
						confirmReset(false);
						form.refresh();
						onChange(restored);
					}}
					cancel={() => confirmReset(false)}
				>
					{wp.i18n.__(
						'Restore the defaults for all editable settings, including tablet and mobile styles? Hidden fields and settings from unavailable extensions will be kept.',
						'siteorigin-panels',
					)}
				</Confirm>
			)}
		</div>
	);
}
