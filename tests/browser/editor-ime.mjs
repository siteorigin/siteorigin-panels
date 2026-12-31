import assert from 'node:assert/strict';

// Host keyboards reserve some combinations. Dispatch in the control's
// own realm so the OS never sees browser or assistive navigation keys.
export async function keepControl(field, commands, frame) {
	await field.focus();
	// Live previews disallow scripts. Schedule checks in their parent,
	// using the focused control's document to dispatch the key.
	const change = await (frame || field).evaluate(async (host, commands) => {
		const node = host.tagName === 'IFRAME' ? host.contentDocument.activeElement : host;
		const doc = node.ownerDocument;
		const view = doc.defaultView;
		const state = () => [
			node.value,
			node.getAttribute('aria-selected'),
			node.getAttribute('aria-label'),
		];
		const before = JSON.stringify(state());
		for (const { handled, ...key } of commands) {
			const event = new view.KeyboardEvent('keydown', {
				cancelable: true,
				bubbles: true,
				code: key.key,
				...key,
			});
			if (handled) event.preventDefault();
			node.dispatchEvent(event);
			await new Promise((done) => requestAnimationFrame(done));
			if (
				!host.isConnected ||
				host.ownerDocument.activeElement !== host ||
				!node.isConnected ||
				doc.activeElement !== node ||
				!node.getClientRects().length ||
				JSON.stringify(state()) !== before
			)
				return {
					key,
					selected: node.getAttribute('aria-selected'),
					connected: node.isConnected,
				};
		}
		return null;
	}, commands);
	assert.deepEqual(change, null, 'An unrelated key changed the active field or selection');
}

export function composingInput(field) {
	return keepControl(field, [
		{ key: 'Enter', keyCode: 13, isComposing: true },
		{ key: 'Enter', keyCode: 13, ctrlKey: true, isComposing: true },
		{ key: 'Enter', keyCode: 229, ctrlKey: true },
		{ key: 'Enter', keyCode: 229, metaKey: true },
		{ key: 'Escape', keyCode: 27, isComposing: true },
		{ key: 'Escape', keyCode: 229 },
	]);
}
