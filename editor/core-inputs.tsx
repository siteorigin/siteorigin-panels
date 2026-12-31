import type { ReactNode, Ref } from 'react';
import { bool } from './layout.ts';

export type TextInput = {
	label: string;
	value: string;
	change: (value: string) => void;
	type?: string;
};
export function Line({
	label,
	value,
	change,
	type = 'text',
	inputRef,
}: TextInput & { inputRef?: Ref<HTMLInputElement> }) {
	return (
		<label className="sop-field">
			<span>{label}</span>
			<input
				ref={inputRef}
				value={value}
				type={type}
				onChange={(e) => change(e.target.value)}
			/>
		</label>
	);
}
export function Check({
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
export function Select({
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
				{!Object.prototype.hasOwnProperty.call(options, value) && (
					<option value={value}>{value}</option>
				)}
				{Object.entries(options).map(([id, title]) => (
					<option key={id} value={id}>
						{title}
					</option>
				))}
			</select>
		</label>
	);
}
