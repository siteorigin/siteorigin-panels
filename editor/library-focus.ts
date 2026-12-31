import type { MouseEvent } from 'react';
import { canReturn } from './focus.ts';

const { useLayoutEffect, useRef } = wp.element;

/** Both the local picker and directory unmount the chosen item during
 * review. Keep its source key across review, loading and any failed retry. */
export function useLibraryFocus() {
	const ref = useRef<HTMLDivElement>(null);
	const previous = useRef('');
	const request = useRef<{
		button: HTMLButtonElement;
		action: string;
		waiting?: HTMLElement;
	} | null>(null);

	function remember(event: MouseEvent<HTMLDivElement>) {
		const button = (event.target as Element).closest<HTMLButtonElement>(
			'button[data-so-choice],button[data-so-browse]',
		);
		if (
			!button ||
			button.ownerDocument.activeElement !== button ||
			!ref.current?.contains(button)
		)
			return;
		const { soChoice, soBrowse } = button.dataset;
		if (soChoice) previous.current = soChoice;
		request.current = { button, action: soBrowse || 'choose' };
	}

	// The library handles review and tabs, the catalog handles consent,
	// and a separate results list handles requests. Any can finish last.
	function restore() {
		const panel = ref.current;
		const intent = request.current;
		if (!intent || !panel) return;
		const { button, action } = intent;
		const doc = panel.ownerDocument;
		const active = doc.activeElement;
		if (active && active !== doc.body && active !== button && active !== intent.waiting) {
			request.current = null;
			return;
		}
		const consent = action === 'enable' || action === 'disable';
		if (!consent && button.isConnected && !button.disabled) return;
		const loading = panel.querySelector<HTMLElement>(':scope > .sop-busy');
		if (loading && (!consent || button.disabled)) {
			if (intent.waiting !== loading) {
				intent.waiting = loading;
				loading.tabIndex = -1;
				loading.focus({ preventScroll: true });
			}
			return;
		}
		request.current = null;
		const find = (selector: string) => panel.querySelector<HTMLElement>(selector);
		const search = find('.sop-catalog-search input');
		const choices = Array.from(
			panel.querySelectorAll<HTMLElement>('button[data-so-choice]:enabled'),
		);
		const last = choices.find((node) => node.dataset.soChoice === previous.current);
		let next = find('button[data-so-browse="return"],button[data-so-browse="retry"]');
		if (consent) next = action === 'enable' && search ? search : button;
		else if (action === 'reset')
			next =
				button.closest('[role="group"]')?.querySelector<HTMLElement>('select,input') ??
				null;
		else if (action === 'previous' || action === 'next')
			next ||=
				find('button[data-so-browse="' + action + '"]:enabled') ||
				find('.sop-catalog-pager button:enabled');
		else if (action === 'forget') next = find('textarea[data-so-paste]');
		else if (action !== 'retry') next ||= last ?? null;
		next ||= choices[0] || search;
		if (next && canReturn(next, button)) next.focus();
	}
	useLayoutEffect(restore);
	return { body: { ref, onClickCapture: remember }, restore };
}
