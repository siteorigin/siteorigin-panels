import { announce } from './hooks.ts';
import { Message, Switch, Tool } from './ui.tsx';

const { useRef, useState } = wp.element;

type Block = {
	clientId: string;
	name: string;
	isValid?: boolean;
	innerBlocks: Block[];
	attributes: { metadata?: { bindings?: unknown } };
};
type Props = { value: string; change: (next: string) => void };

const allowed = [
	'core/paragraph',
	'core/heading',
	'core/list',
	'core/list-item',
	'core/quote',
	'core/pullquote',
	'core/code',
	'core/preformatted',
	'core/verse',
	'core/table',
	'core/buttons',
	'core/button',
	'core/group',
	'core/columns',
	'core/column',
	'core/separator',
	'core/spacer',
	'core/details',
];

// Binding and server-rendered blocks need their original entity context.
// Keep their complete source in this field until the user converts the layout.
function compatible(block: Block): boolean {
	return (
		allowed.includes(block.name) &&
		block.isValid !== false &&
		!block.attributes.metadata?.bindings &&
		block.innerBlocks.every(compatible)
	);
}

type CommentBlock = {
	blockName: string | null;
	attrs?: Record<string, unknown>;
	innerBlocks: CommentBlock[];
	innerHTML: string;
};

// The high-level block parser discards unknown comment attributes. Inspect
// the raw tree first, keeping unsupported extensions in the source editor.
function recognized(block: CommentBlock): boolean {
	if (!block.blockName) return !block.innerHTML.trim();
	const schema = wp.blocks.getBlockType(block.blockName)?.attributes;
	return (
		!!schema &&
		allowed.includes(block.blockName) &&
		Object.keys(block.attrs || {}).every((key) =>
			Object.prototype.hasOwnProperty.call(schema, key),
		) &&
		block.innerBlocks.every(recognized)
	);
}

function parse(value: string): Block[] | null {
	if (
		!wp.blockEditor?.BlockEditorProvider ||
		!wp.blockEditor.BlockList ||
		!wp.components?.SlotFillProvider ||
		!wp.blocks?.getBlockType?.('core/paragraph')
	)
		return null;
	try {
		if (value.trim() && !wp.blockSerializationDefaultParser?.parse?.(value)?.every(recognized))
			return null;
		const blocks: Block[] = value.trim()
			? wp.blocks.parse(value)
			: [wp.blocks.createBlock('core/paragraph')];
		return blocks.length && blocks.every(compatible) ? blocks : null;
	} catch {
		return null;
	}
}

const settings = {
	allowedBlockTypes: allowed,
	hasFixedToolbar: false,
	canLockBlocks: false,
	hasUploadPermissions: false,
};

class Recovery extends wp.element.Component<
	{ failure: () => void; children: React.ReactNode },
	{ failed: boolean }
> {
	state = { failed: false };
	static getDerivedStateFromError() {
		return { failed: true };
	}
	componentDidCatch(error: Error) {
		this.props.failure();
		announce('editorError', error);
	}
	render() {
		return this.state.failed ? null : this.props.children;
	}
}

function shape(blocks: Block[]): string {
	return blocks.map((block) => block.clientId + '[' + shape(block.innerBlocks) + ']').join(',');
}

function Canvas({ value, change, initial }: { initial: Block[] } & Props) {
	const { BlockEditorProvider, BlockList } = wp.blockEditor;
	const Tools = wp.blockEditor.BlockTools || wp.element.Fragment;
	const Flow = wp.blockEditor.WritingFlow || wp.element.Fragment;
	const Typing = wp.blockEditor.ObserveTyping || wp.element.Fragment;
	const { SlotFillProvider, Popover } = wp.components;
	const [data, update] = useState(initial);
	const [original] = useState(() => ({ value, serialized: wp.blocks.serialize(initial) }));
	const previous = useRef(original.serialized);
	const [error, fail] = useState(false);
	const latest = useRef(initial);
	const undo = useRef<Block[][]>([]);
	const redo = useRef<Block[][]>([]);
	const lastTyped = useRef(0);
	function edit(blocks: Block[], replay = false) {
		if (!blocks.every(compatible)) {
			fail(true);
			return;
		}
		const serialized = wp.blocks.serialize(blocks);
		update(blocks);
		if (serialized === previous.current) return;
		if (!replay) {
			const now = Date.now();
			const typing = shape(blocks) === shape(latest.current);
			if (!typing || now - lastTyped.current > 700)
				undo.current = [...undo.current.slice(-49), latest.current];
			lastTyped.current = typing ? now : 0;
			redo.current = [];
		}
		latest.current = blocks;
		previous.current = serialized;
		fail(false);
		// Opening an old block or undoing every change must not modernize
		// otherwise untouched comment spacing or old block syntax.
		change(serialized === original.serialized ? original.value : serialized);
	}
	function step(back: boolean) {
		const target = back ? undo : redo;
		const next = target.current.pop();
		if (!next) return;
		(back ? redo : undo).current.push(latest.current);
		lastTyped.current = 0;
		edit(next, true);
	}
	function keys(event: React.KeyboardEvent) {
		if (!(event.ctrlKey || event.metaKey) || event.altKey) return;
		const key = event.key.toLowerCase();
		if (key !== 'z' && key !== 'y') return;
		event.preventDefault();
		event.stopPropagation();
		step(key === 'z' && !event.shiftKey);
	}
	return (
		<div onKeyDownCapture={keys} className="sop-native-host">
			<div className="sop-actions">
				<Tool
					icon="undo"
					label={wp.i18n.__('Undo block change', 'siteorigin-panels')}
					disabled={!undo.current.length}
					onClick={() => step(true)}
				/>
				<Tool
					icon="redo"
					label={wp.i18n.__('Redo block change', 'siteorigin-panels')}
					disabled={!redo.current.length}
					onClick={() => step(false)}
				/>
			</div>
			<SlotFillProvider>
				<BlockEditorProvider
					value={data}
					onInput={(blocks: Block[]) => edit(blocks)}
					onChange={(blocks: Block[]) => edit(blocks)}
					settings={settings}
				>
					{error && (
						<Message error>
							{wp.i18n.__(
								'This block needs the full WordPress editor. Your widget has not changed.',
								'siteorigin-panels',
							)}
						</Message>
					)}
					<div className="sop-native editor-styles-wrapper">
						<Tools>
							<Flow>
								<Typing>
									<BlockList />
								</Typing>
							</Flow>
						</Tools>
					</div>
					{Popover?.Slot && <Popover.Slot />}
				</BlockEditorProvider>
			</SlotFillProvider>
		</div>
	);
}

export function BlockWidget({ value, change }: Props) {
	const [initial, select] = useState(() => parse(value));
	const [unavailable, notice] = useState(!initial);
	return (
		<>
			{wp.blocks?.getBlockType?.('core/paragraph') && (
				<Switch
					label={wp.i18n.__('Block editor', 'siteorigin-panels')}
					choices={[
						{ id: 'blocks', label: wp.i18n.__('Blocks', 'siteorigin-panels') },
						{ id: 'markup', label: wp.i18n.__('Markup', 'siteorigin-panels') },
					]}
					value={initial ? 'blocks' : 'markup'}
					onChange={(next) => {
						const blocks = next === 'blocks' ? parse(value) : null;
						select(blocks);
						notice(next === 'blocks' && !blocks);
					}}
				/>
			)}
			{initial ? (
				<Recovery
					failure={() => {
						select(null);
						notice(true);
					}}
				>
					<Canvas initial={initial} value={value} change={change} />
				</Recovery>
			) : (
				<>
					{unavailable && (
						<Message>
							{wp.i18n.__(
								'This widget needs the full WordPress editor for visual changes. Edit the original markup here or convert the layout to WordPress blocks.',
								'siteorigin-panels',
							)}
						</Message>
					)}
					<label className="sop-field">
						<span>{wp.i18n.__('Block markup', 'siteorigin-panels')}</span>
						<textarea
							className="sop-code"
							rows={12}
							spellCheck={false}
							value={value}
							onChange={(event) => change(event.target.value)}
						/>
					</label>
				</>
			)}
		</>
	);
}
