import assert from 'node:assert/strict';
import { control, dialog, draft } from './editor-page.mjs';
import { session } from './session.mjs';

// Vary complete documents and remove or alter one structural element at
// a time. Every sample has a stable index, independent of batch boundaries.
export function paneSamples(count) {
	const cases = [];
	const add = (kind, value, state = 'locked') => cases.push({ kind, value, state });
	for (const value of ['', '""', 'false', '{}', '[]']) add('empty pane', value, 'empty');
	for (const value of [' ', ' ""', '"" ', 'null', '"null"', 'true', '0', '"0"', '[null]'])
		add('near empty', value);
	for (let n = 1; cases.length < count; n++) {
		const id = n % 2 ? 0 : '0';
		const widget = {
			title: 'Île ' + n + ' – البحر',
			languages: { fr: {}, en: { 0: 'Harbour ' + n }, ar: [] },
			panels_info: { class: 'WP_Widget_Text', grid: id, cell: id, id: n },
		};
		const row = { cells: 1, label: 'Route ' + n, style: n % 2 ? {} : [] };
		const cell = { grid: id, weight: 1 };
		const data = { grids: [row], grid_cells: [cell], widgets: [widget] };
		const document = JSON.stringify(data);
		const layout = (changes) => JSON.stringify({ ...data, ...changes });
		const placement = (changes) => ({
			...widget,
			panels_info: { ...widget.panels_info, ...changes },
		});
		add('single', document, 'ready');
		add('missing optional list', layout({ widgets: undefined }), 'ready');
		add(
			'old placement',
			layout({ widgets: [{ ...widget, info: widget.panels_info, panels_info: undefined }] }),
			'ready',
		);
		add('extension fields', layout({ translations: widget.languages }), 'ready');
		add('Unicode signature', '\uFEFF' + document, 'ready');
		add('extra JSON layer', JSON.stringify(document), 'ready');
		add('keyed widgets', layout({ widgets: { ['item-' + n]: widget } }), 'ready');
		add('missing key', JSON.stringify({ ['part' + n]: widget }));
		add('partial JSON', document.slice(0, -1 - (n % 23)));
		add('unrelated text', 'Site ' + n);
		add('wrong container', '[' + document + ']');
		for (const field of ['grids', 'grid_cells', 'widgets']) {
			if (field !== 'widgets') add('missing ' + field, layout({ [field]: undefined }));
			add('scalar ' + field, layout({ [field]: n }));
			add('invalid entry in ' + field, layout({ [field]: [...data[field], null] }));
		}
		add('wrong parent', layout({ grid_cells: [{ ...cell, grid: 1 + (n % 3) }] }));
		add('unplaced sibling', layout({ widgets: [widget, placement({ grid: 2 })] }));
		add('missing column', layout({ widgets: [placement({ cell: 3 })] }));
		add('ambiguous column', layout({ widgets: [placement({ cell: '0-' + n })] }));
		add('lost placement', layout({ widgets: [{ title: widget.title }] }));
		add(
			'missing provider',
			layout({ widgets: [placement({ class: 'Unavailable_' + n })] }),
			'ready',
		);
	}
	return cases.slice(0, count);
}

// Exercise the public third-party field interface. Read the input and model
// independently, before any user edits. Mount in batches to bound DOM size.
export async function inspectPanes(host, values) {
	return host.evaluate(async (owner, entries) => {
		const $ = window.jQuery;
		const box = document.createElement('div');
		owner.append(box);
		const panes = entries.map((value, index) => {
			const pane = document.createElement('section');
			pane.className = 'siteorigin-page-builder-widget';
			pane.dataset.type = 'layout_widget';
			const action = document.createElement('p');
			const button = document.createElement('button');
			button.type = 'button';
			button.className = 'siteorigin-panels-display-builder';
			button.textContent = 'Edit pane';
			action.append(button);
			const input = document.createElement('input');
			input.type = 'hidden';
			input.className = 'panels-data';
			input.name = 'pane[' + index + ']';
			input.value = value;
			pane.append(action, input);
			box.append(pane);
			$(pane).soPanelsSetupBuilderWidget();
			return { pane, input, value, immediate: !!$(input).data('builder') };
		});
		const view = ({ input }) => $(input).data('builder');
		const ready = (item) => {
			const root = item.pane.querySelector('[data-so-root]');
			return view(item) && (!root || root.firstElementChild);
		};
		try {
			for (let frame = 0; frame < 60 && !panes.every(ready); frame++)
				await new Promise(requestAnimationFrame);
			return panes.map((item) => {
				if (!ready(item)) throw new Error('Pane did not mount');
				const { input, value, immediate } = item;
				const { model } = view(item);
				const snapshot = model.getPanelsData();
				const state = model.loadFailed
					? 'locked'
					: Object.keys(snapshot.grids).length
						? 'ready'
						: 'empty';
				let original = null;
				try {
					const record = JSON.parse(value);
					if (record && typeof record === 'object') original = record;
				} catch {}
				const retained = JSON.stringify(snapshot) === JSON.stringify(original);
				if (Array.isArray(snapshot)) snapshot.push('edited');
				else if (snapshot) snapshot.edited = true;
				const fresh = model.getPanelsData();
				let refreshed = false;
				if (model.loadFailed) {
					model.once('refresh_panels_data', () => {
						refreshed = true;
					});
					model.refreshPanelsData();
				}
				return {
					state,
					immediate,
					refreshed,
					trusted: model.trustedData,
					disabled: input.disabled,
					changed: input.value !== value,
					retained,
					independent: !(
						fresh?.edited ||
						(Array.isArray(fresh) && fresh.includes('edited'))
					),
				};
			});
		} finally {
			for (const item of panes) view(item)?.remove();
			box.remove();
		}
	}, values);
}

export async function checkPaneInputs(t) {
	const page = await session(t);
	const main = await draft(page);
	await control(main, 'One column').click();
	await main.locator('.sop-add-widget').click();
	await dialog(page).locator('[data-so-widget="WP_Widget_Categories"]').click();
	const form = dialog(page).locator('.sop-legacy-form');
	await form.waitFor();
	await page.evaluate(() => {
		const section = document.createElement('div');
		section.className = 'widget-content';
		section.id = 'sidebar-panes';
		document.body.append(section);
	});
	const samples = paneSamples(2000);
	for (const [host, count] of [
		[form, samples.length],
		[page.locator('#sidebar-panes'), 300],
	]) {
		for (let offset = 0; offset < count; offset += 20) {
			const batch = samples.slice(offset, offset + 20);
			const states = await inspectPanes(
				host,
				batch.map((input) => input.value),
			);
			for (const [index, value] of states.entries()) {
				const input = batch[index];
				const label = offset + index + ' ' + input.kind + ' ' + JSON.stringify(value);
				assert.equal(value.state, input.state, label);
				assert.equal(value.disabled, input.state === 'locked', label);
				assert.ok(value.immediate && !value.changed && value.independent, label);
				if (value.disabled) assert.ok(value.retained && !value.refreshed, label);
				const unreadable =
					input.kind === 'partial JSON' ||
					input.kind === 'unrelated text' ||
					input.value === ' ';
				assert.equal(value.trusted, !unreadable, label);
			}
		}
	}
}
