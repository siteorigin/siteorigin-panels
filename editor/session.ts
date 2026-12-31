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

/** Core prepares this packet in heartbeat-send before running heartbeat.send.
 * Renew only this tab's open post, even after a login in another tab. */
export function followPostRefresh(form: HTMLFormElement) {
	const input = form.querySelector<HTMLInputElement>('#post_ID');
	const field = form.querySelector<HTMLInputElement>('#_sopanels_nonce');
	const owner = accountId();
	const id = String(config.postId);
	if (!owner || !config.postId || !field || input?.value !== id || !wp.hooks?.addAction) return;
	const name = 'siteorigin-panels/classic-' + id;
	wp.hooks.addAction('heartbeat.send', name, (packet: Record<string, unknown>) => {
		const post = packet?.['wp-refresh-post-nonces'];
		if (record(post) && string(post.post_id) === id && input.value === id && field.isConnected)
			post.so_panels_user = owner;
	});
	return () => wp.hooks.removeAction('heartbeat.send', name);
}
