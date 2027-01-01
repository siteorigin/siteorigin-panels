import assert from 'node:assert/strict';
import { test } from 'node:test';
import { session, skip } from './session.mjs';
import {
	addText,
	apply,
	control,
	dialog,
	draft,
	focused,
	getBlocks,
	gutenberg,
	insert,
	layout,
	saveBlock,
	saveClassic,
	stayOnPage,
	textbox,
} from './editor-page.mjs';

for (const mode of ['Classic', 'Gutenberg']) {
	test(
		mode +
			' keeps changes and returns focus across nested Live Editor previews and header closes',
		{ skip, timeout: 65000 },
		async (t) => {
			const page = await session(t, {
				viewport: { width: 1340, height: 898 },
				reducedMotion: 'reduce',
			});
			const classic = mode === 'Classic';
			const board = classic ? await draft(page) : await gutenberg(page);
			if (!classic) await insert(page);
			const modal = dialog(page);
			const pane = modal.locator('[data-so-editor="field"]').first();
			const preview = modal.frameLocator('iframe.sop-frame[aria-busy="false"]');
			const item = preview.locator('[data-so-edit="0"]');
			// An update can replace the iframe document between seeing the
			// new title and focus returning. Follow the current visible frame.
			const focusedItem = () =>
				page.waitForFunction(
					() => {
						const top = Array.from(document.querySelectorAll('.sop-modal')).pop();
						const frame = top?.querySelector('iframe.sop-frame[aria-busy="false"]');
						const active = frame?.contentDocument?.activeElement;
						return (
							document.activeElement === frame &&
							active?.matches('[data-so-edit="0"]') &&
							active.textContent.includes('Cape Point')
						);
					},
					undefined,
					{ timeout: 5500 },
				);
			const header = modal.locator('.components-modal__header button').first();
			const title = textbox(page, 'Title');
			const content = async () =>
				JSON.stringify(classic ? await layout(page) : await getBlocks(page));
			const guarded = () =>
				page.evaluate(
					() => !window.dispatchEvent(new Event('beforeunload', { cancelable: true })),
				);

			await control(board, 'One column').click();
			await board.locator('.sop-add-widget').click();
			await modal.locator('[data-so-widget="SiteOrigin_Panels_Widgets_Layout"]').click();
			await control(pane, 'One column').click();
			await addText(page, pane, 'Cape', 'Windswept beach');
			await apply(page);
			await board.locator('.sop-card-main').waitFor();
			if (classic) await saveClassic(page);
			else await saveBlock(page);
			const launcher = control(board, 'Live editor');
			const inner = control(pane, 'Live editor');
			await launcher.press('Enter');
			await item.press('Enter');
			await inner.press('Enter');
			await item.press('Enter');
			await title.waitFor();
			assert.equal(
				await guarded(),
				false,
				'Opening nested previews leaves the saved page clean',
			);
			await title.fill('Cape Point');
			await stayOnPage(page);
			assert.equal(await title.inputValue(), 'Cape Point');

			// The close icon must ask about this widget only. Cancel from the
			// keyboard, then check both the draft and the control we came from.
			await header.press('Enter');
			await control(modal, 'Discard changes').waitFor();
			await page.keyboard.press('Escape');
			await title.waitFor();
			await focused(header);
			assert.equal(await title.inputValue(), 'Cape Point');
			await control(modal, 'Preview').press('Enter');
			await preview.getByText('Cape Point', { exact: true }).waitFor();
			await control(modal, 'Content').press('Enter');
			assert.equal(await title.inputValue(), 'Cape Point');
			await title.press('Control+Enter');
			await item.getByText('Cape Point', { exact: true }).waitFor();
			await focusedItem();
			await page.keyboard.press('Escape');
			await focused(inner);

			// Applying to the inner layout cannot commit the containing widget.
			assert.doesNotMatch(await content(), /Cape Point/);
			assert.equal(await guarded(), true, 'The outer widget still owns uncommitted changes');
			await control(modal, 'Preview').press('Enter');
			await preview.getByText('Cape Point', { exact: true }).waitFor();
			await control(modal, 'Content').press('Enter');
			await inner.waitFor();
			await header.press('Enter');
			await control(modal, 'Discard changes').waitFor();
			await control(modal, 'Cancel').press('Enter');
			await inner.waitFor();
			await focused(header);
			await modal.locator('.sop-main-actions .sop-primary').press('Enter');
			await item.getByText('Cape Point', { exact: true }).waitFor();
			await focusedItem();
			await control(modal.locator('.sop-live > header'), 'Close').press('Enter');
			await focused(launcher);
			assert.match(await content(), /Cape Point/);
		},
	);
}
