import { accountId, config } from './config.ts';
import { record, string } from './layout.ts';

/** Admin-only widget fields use a separate token from the REST API. Wait for
 * core to refresh it. Never resubmit an open form on a background tick. */
export function followFormRefresh() {
	const user = accountId();
	const post = config.postId;
	if (!user || !(config.widgetFormAjax || config.widgetExtensionAjax) || !wp.hooks?.addAction)
		return;
	const key = 'so-panels-widget-form';
	const name = 'siteorigin-panels/widget-form';
	wp.hooks.addAction('heartbeat.send', name, (packet: Record<string, unknown>) => {
		if (record(packet)) packet[key] = { user, post };
	});
	wp.hooks.addAction('heartbeat.tick', name, (packet: Record<string, unknown>) => {
		const next = packet?.[key];
		if (
			!record(next) ||
			next.user !== user ||
			next.post !== post ||
			typeof next.nonce !== 'string' ||
			!next.nonce
		)
			return;
		if (config.widgetFormAjax) config.widgetFormAjax.nonce = next.nonce;
		if (config.widgetExtensionAjax) config.widgetExtensionAjax.nonce = next.nonce;
	});
}

function submitsPost(event: Event, form: HTMLFormElement) {
	if (event.type === 'submit') return event.target === form;
	if (!(event.target instanceof Element)) return false;
	const button = event.target.closest('input,button,#post-preview');
	if (button?.id === 'post-preview') return true;
	return (
		(button instanceof HTMLButtonElement || button instanceof HTMLInputElement) &&
		button.form === form &&
		(button.type === 'submit' || button.type === 'image')
	);
}

/**
 * Core renews its own form token when another author signs in. If that
 * happens without a corresponding layout token, a successful post submission
 * would silently discard the layout edits. Only protect enabled builder
 * fields and let WordPress continue to own the rest of the post form.
 */
export function usePostSession(
	form: HTMLFormElement | null,
	source: HTMLTextAreaElement | HTMLInputElement | null | undefined,
) {
	const [blocked, report] = wp.element.useState(false);
	const warning = wp.element.useRef<HTMLDivElement>(null);
	wp.element.useLayoutEffect(() => {
		if (!form || !source || source.name !== 'panels_data') return;
		const input = form.querySelector<HTMLInputElement>('#post_ID');
		const field = form.querySelector<HTMLInputElement>('#_sopanels_nonce');
		const core = form.querySelector<HTMLInputElement>('#_wpnonce');
		const owner = accountId();
		const id = String(config.postId);
		if (
			!owner ||
			!config.postId ||
			!field ||
			!core?.value ||
			input?.value !== id ||
			!wp.hooks?.addAction
		)
			return;
		const key = 'wp-refresh-post-nonces';
		const name = 'siteorigin-panels/classic-' + id;
		const current = () =>
			input.value === id && field.form === form && source.form === form && field.isConnected;
		let requested = false;
		let unavailable = false;
		let focus: HTMLElement | null = null;
		wp.hooks.addAction('heartbeat.send', name, (packet: Record<string, unknown>) => {
			requested = false;
			if (!record(packet) || !current()) return;
			// Post.js normally omits this during its first five minutes. Include
			// our post in case a login in another tab expires the session then.
			// PHP refreshes tokens only on the regular core nonce rotation.
			if (!(key in packet)) packet[key] = { post_id: id };
			const post = packet[key];
			if (!record(post) || string(post.post_id) !== id) return;
			post.so_panels_user = owner;
			requested = true;
		});
		wp.hooks.addAction('heartbeat.tick', name, (packet: Record<string, unknown>) => {
			if (!requested || !current()) return;
			requested = false;
			const refresh = packet?.[key];
			if (!record(refresh)) return;
			const next = refresh.replace;
			if (!record(next) && refresh.check !== 1) return;
			unavailable =
				!record(next) ||
				!field.value ||
				next._sopanels_nonce !== field.value ||
				next._wpnonce !== core.value;
			if (!unavailable && warning.current === document.activeElement && focus?.isConnected)
				focus.focus({ preventScroll: true });
			report(unavailable);
		});
		const protect = (event: Event) => {
			if (!unavailable || source.disabled || !current() || !submitsPost(event, form)) return;
			event.preventDefault();
			event.stopImmediatePropagation();
			if (
				document.activeElement instanceof HTMLElement &&
				document.activeElement !== warning.current
			)
				focus = document.activeElement;
			warning.current?.focus();
		};
		form.addEventListener('click', protect, true);
		form.addEventListener('submit', protect, true);
		return () => {
			wp.hooks.removeAction('heartbeat.send', name);
			wp.hooks.removeAction('heartbeat.tick', name);
			form.removeEventListener('click', protect, true);
			form.removeEventListener('submit', protect, true);
		};
	}, [form, source]);
	return { blocked, warning };
}
