import { failure, post, textWidget, widgetTitle } from './config.ts';
import { read, type Page } from './layout.ts';
import { classicPage } from './transfer.ts';
import { Busy, Button, Confirm, Icon, Message, rowName } from './ui.tsx';

const { __, _n, sprintf } = wp.i18n;
const { useEffect, useState } = wp.element;

type Props = {
	content: string;
	accept: (page: Page) => void;
	cancel: () => void;
};
type Result = { panelsData: unknown; warnings?: unknown };
type Review = { page: Page | null; warnings: string[]; error?: string };

// This is only a hint to offer a check. The server validates the full
// fragment. In particular, a valid layout inside other content is unsafe
// to extract because doing so would discard that surrounding content.
export function mayContainLayout(content: string) {
	return content.includes('panel-layout') || content.includes('so-content');
}

function Outline({ page }: { page: Page }) {
	const widgets = page.rows.reduce(
		(count, row) => count + row.columns.reduce((n, column) => n + column.widgets.length, 0),
		0,
	);
	const countRows = sprintf(
		_n('%d row', '%d rows', page.rows.length, 'siteorigin-panels'),
		page.rows.length,
	);
	const countWidgets = sprintf(
		_n('%d widget', '%d widgets', widgets, 'siteorigin-panels'),
		widgets,
	);
	return (
		<details className="sop-section sop-outline">
			<summary>
				<Icon name="chevron" />
				{sprintf(__('Review %1$s and %2$s', 'siteorigin-panels'), countRows, countWidgets)}
			</summary>
			<ol>
				{page.rows.map((row, index) => (
					<li key={row.key}>
						<strong>{rowName(index, row.fields.label)}</strong>
						<div className="sop-outline-cells">
							{row.columns.map((column) => (
								<div key={column.key}>
									{column.widgets.length ? (
										column.widgets.map((widget) => (
											<div key={widget.key}>{widgetTitle(widget)}</div>
										))
									) : (
										<span>{__('Empty column', 'siteorigin-panels')}</span>
									)}
								</div>
							))}
						</div>
					</li>
				))}
			</ol>
		</details>
	);
}

export function ExistingContent({ content, accept, cancel }: Props) {
	const check = mayContainLayout(content);
	const [result, review] = useState<Review | null>(null);
	const [rebuild, choose] = useState(false);
	const [attempt, retry] = useState(0);
	useEffect(() => {
		if (!check) return;
		const controller = new AbortController();
		const signal = controller.signal;
		review(null);
		choose(false);
		post<Result>('reconstruct', { html: content }, signal)
			.then((data) => {
				if (signal.aborted) return;
				const warnings = Array.isArray(data.warnings)
					? data.warnings.filter((text): text is string => typeof text === 'string')
					: [];
				const page = data.panelsData ? read(data.panelsData, false) : null;
				if (page && (!page.rows.length || page.rows.some((row) => !row.columns.length)))
					throw Error(__('The recovered layout is incomplete.', 'siteorigin-panels'));
				review({ page, warnings });
			})
			.catch((reason) => {
				if (!signal.aborted) review({ page: null, warnings: [], error: failure(reason) });
			});
		return () => controller.abort();
	}, [attempt, check, content]);
	const page = rebuild ? result?.page : null;
	return (
		<Confirm
			title={__('Use the existing content?', 'siteorigin-panels')}
			ok={() => accept(page || classicPage(content, textWidget()))}
			cancel={cancel}
			accept={
				page
					? __('Import layout', 'siteorigin-panels')
					: __('Import content', 'siteorigin-panels')
			}
		>
			<div className="sop-stack">
				{result?.page ? (
					<fieldset className="sop-field sop-import">
						<legend>
							{__('Choose how to import this page.', 'siteorigin-panels')}
						</legend>
						<label className={'sop-choice' + (!rebuild ? ' is-selected' : '')}>
							<input
								type="radio"
								name="so-import-content"
								checked={!rebuild}
								onChange={() => choose(false)}
							/>
							<span>
								<strong>
									{__('Keep the original HTML together', 'siteorigin-panels')}
								</strong>
								<small>
									{__(
										'Place all the WordPress content in a single widget.',
										'siteorigin-panels',
									)}
								</small>
							</span>
						</label>
						<label className={'sop-choice' + (rebuild ? ' is-selected' : '')}>
							<input
								type="radio"
								name="so-import-content"
								checked={rebuild}
								onChange={() => choose(true)}
							/>
							<span>
								<strong>
									{__('Recover rows and widgets', 'siteorigin-panels')}
								</strong>
								<small>
									{__(
										'Rebuild the layout from the settings found in the HTML. Review it before saving.',
										'siteorigin-panels',
									)}
								</small>
							</span>
						</label>
					</fieldset>
				) : (
					<p>
						{__(
							'The existing WordPress content will become a single widget. Review it before saving the page.',
							'siteorigin-panels',
						)}
					</p>
				)}
				{check && !result && (
					<Busy>{__('Checking the HTML for a layout…', 'siteorigin-panels')}</Busy>
				)}
				{result?.error && (
					<Message error>
						{result.error}
						<Button tone="plain" onClick={() => retry((n) => n + 1)}>
							{__('Try again', 'siteorigin-panels')}
						</Button>
					</Message>
				)}
				{result && !result.page && !result.error && !result.warnings.length && (
					<Message>
						{__(
							'No complete layout was found. Keep the HTML together to preserve the page.',
							'siteorigin-panels',
						)}
					</Message>
				)}
				{result?.warnings.map((message, index) => (
					<Message key={index}>{message}</Message>
				))}
				{result?.page && <Outline page={result.page} />}
			</div>
		</Confirm>
	);
}
