import { failure, post, textWidget, widgetDefinition, widgetTitle } from './config.ts';
import { useReviewUrl } from './context.ts';
import { widgetVisible } from './widget-catalog.ts';
import { read, type Page } from './layout.ts';
import { classicPage } from './transfer.ts';
import { Busy, Button, Confirm, Dialog, Icon, Message, rowName } from './ui.tsx';

const { sprintf } = wp.i18n;
const { useEffect, useState } = wp.element;

type Props = {
	content: string;
	accept: (page: Page) => void;
	cancel: () => void;
};
type Result = { panelsData: unknown; warnings?: unknown };
type Review = { page: Page | null; warnings: string[]; error?: string };

type Target = { widget: string; check: boolean } | { blocked: 'layout' | 'widget' };

function sourceKind(content: string) {
	if (/<!--\s+wp:siteorigin-panels\/layout-block(?=\s|\/|-->|$)/.test(content)) return 'layout';
	return /<!--\s+wp:[a-z]/.test(content) ? 'blocks' : 'html';
}

export function BlockAdvice({ content }: { content: string }) {
	if (sourceKind(content) !== 'blocks') return null;
	return (
		<p>
			{wp.i18n.__(
				'Keep the Block widget for live content such as the latest posts. A static HTML copy cannot update automatically.',
				'siteorigin-panels',
			)}
		</p>
	);
}

/** Keep Gutenberg's serialized source intact. A Text widget cannot render
 * dynamic blocks, and extracting an existing Layout would discard its
 * wrapper attributes or surrounding content. */
export function existingTarget(content: string): Target {
	const kind = sourceKind(content);
	if (kind === 'layout') return { blocked: 'layout' };
	if (kind === 'blocks') {
		const name = 'WP_Widget_Block';
		const widget = widgetDefinition(name);
		return widget && widgetVisible(name, widget)
			? { widget: name, check: false }
			: { blocked: 'widget' };
	}
	// The server validates whether a complete HTML layout can be recovered.
	return {
		widget: textWidget(),
		check: content.includes('panel-layout') || content.includes('so-content'),
	};
}

function Outline({ page }: { page: Page }) {
	const widgets = page.rows.reduce(
		(count, row) => count + row.columns.reduce((n, column) => n + column.widgets.length, 0),
		0,
	);
	const countRows = sprintf(
		wp.i18n._n('%d row', '%d rows', page.rows.length, 'siteorigin-panels'),
		page.rows.length,
	);
	const countWidgets = sprintf(
		wp.i18n._n('%d widget', '%d widgets', widgets, 'siteorigin-panels'),
		widgets,
	);
	return (
		<details className="sop-section sop-outline">
			<summary>
				<Icon name="chevron" />
				{sprintf(
					wp.i18n.__('Review %1$s and %2$s', 'siteorigin-panels'),
					countRows,
					countWidgets,
				)}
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
										<span>
											{wp.i18n.__('Empty column', 'siteorigin-panels')}
										</span>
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

export function ExistingContent(props: Props) {
	const target = existingTarget(props.content);
	const review = useReviewUrl();
	if ('widget' in target) return <ImportContent {...props} {...target} />;
	return (
		<Dialog
			title={wp.i18n.__('Use existing content', 'siteorigin-panels')}
			close={props.cancel}
			size="small"
			actions={
				<Button onClick={props.cancel}>{wp.i18n.__('Close', 'siteorigin-panels')}</Button>
			}
		>
			<div className="sop-inset sop-stack">
				<p>
					{target.blocked === 'layout'
						? wp.i18n.__(
								'This page already includes a SiteOrigin Layout block. Edit it in the block editor to keep its settings and surrounding content.',
								'siteorigin-panels',
							)
						: wp.i18n.__(
								'The WordPress Block widget is unavailable here. Use the block editor to keep all the blocks on this page.',
								'siteorigin-panels',
							)}
				</p>
				{review && (
					<a href={review} target="_blank" rel="noopener noreferrer">
						{wp.i18n.__('Review conversion options', 'siteorigin-panels')}
					</a>
				)}
			</div>
		</Dialog>
	);
}

function ImportContent({
	content,
	accept,
	cancel,
	widget,
	check,
}: Props & { widget: string; check: boolean }) {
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
					throw Error(
						wp.i18n.__('The recovered layout is incomplete.', 'siteorigin-panels'),
					);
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
			title={wp.i18n.__('Use the existing content?', 'siteorigin-panels')}
			ok={() => accept(page || classicPage(content, widget))}
			cancel={cancel}
			accept={
				page
					? wp.i18n.__('Import layout', 'siteorigin-panels')
					: wp.i18n.__('Import content', 'siteorigin-panels')
			}
		>
			<div className="sop-stack">
				{result?.page ? (
					<fieldset className="sop-field sop-import">
						<legend>
							{wp.i18n.__('Choose how to import this page.', 'siteorigin-panels')}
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
									{wp.i18n.__(
										'Keep the original HTML together',
										'siteorigin-panels',
									)}
								</strong>
								<small>
									{wp.i18n.__(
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
									{wp.i18n.__('Recover rows and widgets', 'siteorigin-panels')}
								</strong>
								<small>
									{wp.i18n.__(
										'Rebuild the layout from the settings found in the HTML. Review it before saving.',
										'siteorigin-panels',
									)}
								</small>
							</span>
						</label>
					</fieldset>
				) : (
					<p>
						{wp.i18n.__(
							'The existing WordPress content will become a single widget. Review it before saving the page.',
							'siteorigin-panels',
						)}
					</p>
				)}
				<BlockAdvice content={content} />
				{check && !result && (
					<Busy>
						{wp.i18n.__('Checking the HTML for a layout…', 'siteorigin-panels')}
					</Busy>
				)}
				{result?.error && (
					<Message error>
						{result.error}
						<Button tone="plain" onClick={() => retry((n) => n + 1)}>
							{wp.i18n.__('Try again', 'siteorigin-panels')}
						</Button>
					</Message>
				)}
				{result && !result.page && !result.error && !result.warnings.length && (
					<Message>
						{wp.i18n.__(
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
