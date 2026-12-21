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
import { ImageField } from './media.tsx';
import { Button, Confirm, ExtensionGuard, ExtensionNotice, Icon, Search, Tool } from './ui.tsx';
import { editorFilter } from './hooks.ts';

const { sprintf } = wp.i18n;
const { useState } = wp.element;

type ControlProps = {
	spec: StyleField;
	name: string;
	style: Data;
	onChange: (next: Data) => void;
	context: StyleContext;
};

function Color({
	value,
	set,
	label,
}: {
	value: string;
	set: (value: string) => void;
	label: string;
}) {
	const well = /^#[a-f0-9]{6}$/i.test(value) ? value : '#ffffff';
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
					value={well}
					onChange={(e) => set(e.target.value)}
				/>
				<input
					value={value}
					onChange={(e) => set(e.target.value)}
					aria-label={label}
					placeholder={wp.i18n.__('Inherit', 'siteorigin-panels')}
				/>
				{value && (
					<Tool
						icon="close"
						label={sprintf(wp.i18n.__('Clear %s', 'siteorigin-panels'), label)}
						onClick={() => set('')}
					/>
				)}
			</span>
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

const units = ['px', '%', 'em', 'rem', 'vw', 'vh', 'vmin', 'vmax', 'ch', 'pt'];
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
	const values = value.trim().split(/\s+/);
	const suffix = value.trim().match(/[A-Za-z%]+$/)?.[0] || 'px';
	const simple = values.every((x) => !x || /^-?(?:\d+(?:\.\d*)?|\.\d+)(?:[a-z]+|%)?$/i.test(x));
	function changeUnit(next: string) {
		if (!simple || !value.trim()) return;
		set(values.map((x) => x.replace(/[a-z%]*$/i, next)).join(' '));
	}
	const [unit, setUnit] = useState(suffix);
	function addUnits() {
		if (simple && values.some((x) => x !== '' && Number.isFinite(Number(x))))
			set(
				values
					.map((x) =>
						Number.isFinite(Number(x)) && x !== '' && x !== '0' ? x + unit : x,
					)
					.join(' '),
			);
	}
	return (
		<span className="sop-measure">
			<input
				type="text"
				placeholder={multiple ? '0px 0px' : '0px'}
				value={value}
				aria-label={label}
				onChange={(e) => set(e.target.value)}
				onBlur={addUnits}
			/>
			<select
				value={units.includes(suffix) && /[A-Za-z%]$/.test(value.trim()) ? suffix : unit}
				aria-label={sprintf(wp.i18n.__('%s unit', 'siteorigin-panels'), label)}
				onChange={(e) => {
					setUnit(e.target.value);
					changeUnit(e.target.value);
				}}
				disabled={!simple}
			>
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

function Control({ spec, name, style, onChange, context }: ControlProps) {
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
	switch (spec.type) {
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
					{bool(raw) && spec.fields && (
						<div className="sop-fields">
							{Object.entries(spec.fields).map(([id, field]) => (
								<Control
									key={id}
									name={id.startsWith(name + '_') ? id : name + '_' + id}
									spec={field}
									style={style}
									onChange={onChange}
									context={context}
								/>
							))}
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
				<ImageField
					label={label}
					id={raw}
					url={style[name + '_fallback']}
					onChange={(image, url) =>
						onChange({ ...style, [name]: image, [name + '_fallback']: url })
					}
				/>
			);
		case 'color':
			return (
				<div className="sop-field">
					<span>{label}</span>
					<Color value={value} label={label} set={set} />
				</div>
			);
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

function ordered<T extends { priority?: number }>(items: Record<string, T>): [string, T][] {
	return Object.entries(items)
		.filter(([, item]) => !!item)
		.sort(([, a], [, b]) => (a.priority || 0) - (b.priority || 0));
}
// Older layouts may include options from extensions that are disabled
// today. Reset the fields this form can edit, including inactive toggle
// children, and keep all other keys in the draft.
function defaultsFor(style: Data, specs: Record<string, StyleField>) {
	const remaining = { ...style };
	function remove(name: string, spec: StyleField) {
		if (!spec || spec.type === 'hidden') return;
		delete remaining[name];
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
	onChange,
}: StyleContext & { onChange: (next: Data) => void }) {
	// A control may update several related values at once. Never expose the
	// shared row, cell or widget draft to a third-party callback.
	const context = { type, style: detached(style), widgetClass };
	const [search, setSearch] = useState('');
	const [reset, confirmReset] = useState(false);
	let specs = config.styles[type] || {};
	if (
		wp.hooks?.hasFilter?.('siteorigin.panels.styleFields') !== false ||
		wp.hooks?.hasFilter?.('siteorigin.panels.styleControl') !== false
	) {
		const filtered = editorFilter('styleFields', detached(specs), context);
		if (!filtered.ok) return <ExtensionNotice />;
		specs = filtered.value;
	}
	const groups = { ...config.styleGroups[type] };
	const remaining = defaultsFor(style, specs);
	const query = searchCase(search.trim());
	const byGroup = new Map<string, [string, StyleField][]>();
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
			continue;
		if (!groups[group]) groups[group] = { name: group, priority: 100 };
		if (!byGroup.has(group)) byGroup.set(group, []);
		byGroup.get(group)?.push([id, spec]);
	}
	const list = ordered(groups).filter(([id]) => byGroup.has(id));
	return (
		<div className="sop-styles">
			<div className="sop-style-search">
				<Search
					value={search}
					set={setSearch}
					placeholder={wp.i18n.__('Search settings', 'siteorigin-panels')}
				/>
			</div>
			{!list.length && (
				<p>{wp.i18n.__('No settings match your search.', 'siteorigin-panels')}</p>
			)}
			{list.map(([id, group], index) => {
				const entries = byGroup.get(id) || [];
				const count = entries.filter(([key]) =>
					Object.prototype.hasOwnProperty.call(style, key),
				).length;
				return (
					<details
						className="sop-section"
						data-so-style-group={id}
						key={id + Boolean(query)}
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
									className={
										'sop-control sop-control--' +
										spec.type +
										(/^[a-z0-9_-]+$/i.test(key) ? ' so-field-' + key : '')
									}
								>
									<Control
										name={key}
										spec={spec}
										style={style}
										context={context}
										onChange={onChange}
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
						confirmReset(false);
						onChange(remaining);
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
