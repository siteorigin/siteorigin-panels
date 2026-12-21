/** Only hide the message after WordPress has saved the reader's preference. */
document.querySelectorAll<HTMLElement>('[data-so-classic-notice]').forEach((notice) => {
	const dismiss = notice.querySelector<HTMLButtonElement>('[data-so-notice-token]');
	if (!dismiss) return;
	const { soNoticeToken, soNoticeUrl } = dismiss.dataset;
	if (!soNoticeToken || !soNoticeUrl) return;
	dismiss.addEventListener('click', async () => {
		dismiss.disabled = true;
		try {
			const result = await fetch(soNoticeUrl, {
				method: 'POST',
				body: new URLSearchParams({
					action: 'so_panels_dismiss_post_notice',
					_ajax_nonce: soNoticeToken,
				}),
				credentials: 'same-origin',
			});
			if (result.ok && (await result.text()).trim() === '1') notice.remove();
		} catch {
			// Keep the control available for a retry when connectivity returns.
		} finally {
			dismiss.disabled = false;
		}
	});
});
export {};
