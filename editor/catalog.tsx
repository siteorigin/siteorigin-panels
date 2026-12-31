import { config, display, endpoint, failure, layoutTab, post } from './config.ts';
import { usePostId } from './context.ts';
import { ownsMovementKey } from './focus.ts';
import { searchCase } from './locale.ts';
import { record, string } from './layout.ts';
import { Starters } from './patterns.tsx';
import { Busy, Button, Icon, Message, Search } from './ui.tsx';

const { sprintf } = wp.i18n;
const { useEffect, useLayoutEffect, useState, useRef } = wp.element;

type Criteria = { category: string; niches: string[] };
export type CatalogView = {
	source: string;
	page: number;
	query: string;
	requested: boolean;
	criteria?: Criteria;
};
export const localView: CatalogView = { source: '', page: 1, query: '', requested: false };
type Input = {
	view: CatalogView;
	change: (view: CatalogView) => void;
	load: (request: () => Promise<unknown>) => void;
	pick: (value: unknown) => void;
	restore: () => void;
};
type Item = {
	id: string | number;
	title: string;
	type?: string;
	description?: string;
	screenshot?: string;
	preview?: string;
	access?: string;
	category?: string;
	niches?: string | string[];
};
type Term = { id: string; label: string };
type Results = { items: Item[]; max_num_pages: number; categories: Term[]; niches: Term[] };
function path(route: string, params: Record<string, string | number>) {
	const query = new URLSearchParams();
	for (const [key, value] of Object.entries(params)) query.set(key, String(value));
	return endpoint + route + '?' + query;
}

function text(value: unknown) {
	return display(string(value).replace(/<[^>]*>/g, ' ')).trim();
}

function terms(raw: unknown): Term[] {
	if (!record(raw)) return [];
	return Object.entries(raw)
		.map(([id, name]) => ({ id, label: text(name) }))
		.filter((term) => term.id && term.label);
}

function matches(item: Item, criteria: Criteria) {
	if (criteria.category && criteria.category !== item.category) return false;
	if (!criteria.niches.length) return true;
	const labels = Array.isArray(item.niches) ? item.niches : string(item.niches).split(/\s+/);
	return criteria.niches.every((id) => labels.includes(id));
}

function DirectoryFilters({
	categories,
	niches,
	criteria,
	change,
	count,
}: Pick<Results, 'categories' | 'niches'> & {
	criteria: Criteria;
	change: (filter?: Criteria) => void;
	count: number;
}) {
	if (!categories.length && !niches.length) return null;
	const active = !!criteria.category || criteria.niches.length > 0;
	return (
		<div
			className="sop-stack"
			role="group"
			aria-label={wp.i18n.__('Filter this page', 'siteorigin-panels')}
		>
			<div className="sop-catalog-filter">
				{!!categories.length && (
					<label className="sop-field">
						<span>{wp.i18n.__('Category', 'siteorigin-panels')}</span>
						<select
							value={criteria.category}
							onChange={(event) =>
								change({ ...criteria, category: event.target.value })
							}
						>
							<option value="">
								{wp.i18n.__('All categories', 'siteorigin-panels')}
							</option>
							{categories.map((term) => (
								<option key={term.id} value={term.id}>
									{term.label}
								</option>
							))}
						</select>
					</label>
				)}
				{!!niches.length && (
					<fieldset className="sop-field">
						<legend>{wp.i18n.__('Niches', 'siteorigin-panels')}</legend>
						<div className="sop-actions">
							{niches.map(({ id, label }) => (
								<label className="sop-check" key={id}>
									<input
										type="checkbox"
										checked={criteria.niches.includes(id)}
										onChange={(event) =>
											change({
												...criteria,
												niches: event.target.checked
													? [...criteria.niches, id]
													: criteria.niches.filter((tag) => tag !== id),
											})
										}
									/>
									{label}
								</label>
							))}
						</div>
					</fieldset>
				)}
			</div>
			<div className="sop-section-head">
				<span role="status">
					{sprintf(
						/* translators: %d is the number of layouts visible on the current results page. */
						wp.i18n._n(
							'%d layout on this page',
							'%d layouts on this page',
							count,
							'siteorigin-panels',
						),
						count,
					)}
				</span>
				<Button
					tone="plain"
					data-so-browse="reset"
					disabled={!active}
					onClick={() => change()}
				>
					{wp.i18n.__('Clear filters', 'siteorigin-panels')}
				</Button>
			</div>
		</div>
	);
}

function resource(value: unknown, external: boolean) {
	try {
		if (typeof value !== 'string' || !value.trim()) return;
		const url = new URL(value, location.href);
		if (url.origin === location.origin || (external && url.protocol === 'https:'))
			return url.href;
	} catch {
		// Missing or invalid optional artwork should never hide a layout.
	}
}

function Entries({ view, change, load, restore }: Omit<Input, 'pick'>) {
	const postId = usePostId();
	const [entries, receive] = useState<Results | null>(null);
	const [error, fail] = useState('');
	const [attempt, refresh] = useState(0);
	const { source, page, query } = view;
	const external = !!config.layoutSources?.[source]?.external;
	useLayoutEffect(restore);

	useEffect(() => {
		const controller = new AbortController();
		receive(null);
		fail('');
		wp.apiFetch<
			Pick<Results, 'items' | 'max_num_pages'> & { categories?: unknown; niches?: unknown }
		>({
			path: path('library', { postId, source, page, search: query }),
			signal: controller.signal,
		})
			.then((result) => {
				if (controller.signal.aborted) return;
				if (!Array.isArray(result?.items))
					throw new Error(
						wp.i18n.__('The layout list could not be read.', 'siteorigin-panels'),
					);
				const items = result.items.filter(
					(item) => record(item) && string(item.id) && string(item.title),
				);
				const pages = Number(result.max_num_pages);
				receive({
					items,
					max_num_pages: Number.isSafeInteger(pages) && pages > 0 ? pages : 1,
					categories: external ? terms(result.categories) : [],
					niches: external ? terms(result.niches) : [],
				});
			})
			.catch((reason) => {
				if (!controller.signal.aborted) fail(failure(reason));
			});
		return () => controller.abort();
	}, [postId, source, page, query, attempt, external]);
	if (error)
		return (
			<Message error>
				{error}{' '}
				<Button data-so-browse="retry" onClick={() => refresh((value) => value + 1)}>
					{wp.i18n.__('Retry', 'siteorigin-panels')}
				</Button>
			</Message>
		);
	if (!entries) return <Busy>{wp.i18n.__('Finding layouts…', 'siteorigin-panels')}</Busy>;
	const total = entries.max_num_pages;
	// Directory pages already arrive paginated. Only refine the returned page,
	// retaining every result on a new page or search. A category and all
	// selected niches must match the tokens supplied by the directory.
	const criteria: Criteria = {
		category: entries.categories.find((term) => term.id === view.criteria?.category)?.id || '',
		niches: entries.niches
			.filter((term) => view.criteria?.niches.includes(term.id))
			.map((term) => term.id),
	};
	const visible = entries.items.filter((item) => matches(item, criteria));
	return (
		<>
			{(total > 1 || page > 1) && (
				<div className="sop-catalog-pager">
					<Button
						icon="left"
						data-so-browse="previous"
						disabled={page <= 1}
						onClick={() => change({ ...view, page: page - 1, criteria: undefined })}
					>
						{wp.i18n.__('Previous', 'siteorigin-panels')}
					</Button>
					<span role="status">
						{sprintf(
							wp.i18n.__('Page %1$d of %2$d', 'siteorigin-panels'),
							page,
							Math.max(total, page),
						)}
					</span>
					<Button
						icon="right"
						data-so-browse="next"
						disabled={page >= total}
						onClick={() => change({ ...view, page: page + 1, criteria: undefined })}
					>
						{wp.i18n.__('Next', 'siteorigin-panels')}
					</Button>
				</div>
			)}
			<DirectoryFilters
				categories={entries.categories}
				niches={entries.niches}
				criteria={criteria}
				change={(criteria) => change({ ...view, criteria })}
				count={visible.length}
			/>
			{!visible.length && (
				<p role="status">{wp.i18n.__('No matching layouts found.', 'siteorigin-panels')}</p>
			)}
			<div className="sop-catalog-items">
				{visible.map((item) => {
					const image = resource(item.screenshot, external);
					const preview = resource(item.preview, external);
					const title = text(item.title);
					return (
						<div key={item.id} className="sop-catalog-item">
							<button
								className="sop-choice"
								data-so-choice={'item:' + item.id}
								type="button"
								onClick={() =>
									load(
										async () =>
											(
												await wp.apiFetch<{ panelsData: unknown }>({
													path: path('library/item', {
														postId,
														source,
														id: item.id,
													}),
												})
											).panelsData,
									)
								}
							>
								{image ? (
									<img
										src={image}
										alt=""
										loading="lazy"
										referrerPolicy="no-referrer"
									/>
								) : (
									<Icon name={external ? 'grid' : 'copy'} />
								)}
								<span>
									<strong>{title}</strong>
									{item.description && <small>{text(item.description)}</small>}
									{item.access && <small>{text(item.access)}</small>}
								</span>
							</button>
							{preview && (
								<a
									href={preview}
									rel="noopener noreferrer"
									target="_blank"
									referrerPolicy="no-referrer"
									aria-label={sprintf(
										wp.i18n.__('Preview %s in a new tab', 'siteorigin-panels'),
										title,
									)}
								>
									{wp.i18n.__('Preview', 'siteorigin-panels')}
								</a>
							)}
						</div>
					);
				})}
			</div>
		</>
	);
}

export function Catalog({ view, change, load, pick, restore }: Input) {
	const postId = usePostId();
	const sources = Object.entries(config.layoutSources || {});
	const source = config.layoutSources?.[view.source];
	const external = !!source?.external;
	const [enabled, setEnabled] = useState(!!config.directoryEnabled);
	const [waiting, setWaiting] = useState(false);
	const [error, fail] = useState('');
	const [draft, setDraft] = useState(view.query);
	const request = useRef<AbortController | null>(null);
	useLayoutEffect(restore);
	useEffect(() => () => request.current?.abort(), []);
	const consent = async (value: boolean) => {
		if (waiting) return;
		const controller = new AbortController();
		request.current = controller;
		// Stop browsing as soon as the author opts out. Leave a failed
		// preference change available to retry without reloading results.
		if (!value) change({ ...view, requested: false, criteria: undefined });
		fail('');
		setWaiting(true);
		try {
			const result = await post<{ enabled: boolean }>(
				'library/directory',
				{ postId, enabled: value },
				controller.signal,
			);
			if (controller.signal.aborted) return;
			if (result?.enabled !== value)
				throw new Error(
					wp.i18n.__('The directory preference could not be saved.', 'siteorigin-panels'),
				);
			config.directoryEnabled = value;
			setEnabled(value);
			change({ ...view, requested: value, criteria: undefined });
		} catch (reason) {
			if (!controller.signal.aborted) fail(failure(reason));
		} finally {
			if (!controller.signal.aborted) setWaiting(false);
		}
	};
	const search = () =>
		change({ ...view, query: draft.trim(), page: 1, requested: true, criteria: undefined });
	const saved = layoutTab(
		'prebuilt',
		wp.i18n.__('Saved and starter layouts', 'siteorigin-panels'),
	);
	const needle = searchCase(view.query.trim());
	const layouts = Object.entries(config.layouts).filter(
		([, entry]) =>
			saved && searchCase(entry.name + ' ' + (entry.description || '')).includes(needle),
	);
	return (
		<>
			<div className="sop-catalog-filter">
				{!!sources.length && (
					<label className="sop-field">
						<span className="sop-sr-only">
							{wp.i18n.__('Browse layouts', 'siteorigin-panels')}
						</span>
						<select
							value={view.source}
							disabled={waiting}
							onChange={(event) => {
								setDraft('');
								fail('');
								change({ ...localView, source: event.target.value });
							}}
						>
							<option value="">
								{saved || wp.i18n.__('Starter layouts', 'siteorigin-panels')}
							</option>
							{sources.map(([id, item]) => (
								<option key={id} value={id}>
									{text(item.title)}
								</option>
							))}
						</select>
					</label>
				)}
				{(!external || (enabled && !waiting)) && (
					<div
						className="sop-catalog-search"
						onKeyDown={(event) => {
							if (
								event.key === 'Enter' &&
								!event.repeat &&
								ownsMovementKey(event) &&
								(event.target as Element).matches('input[type="search"]')
							) {
								event.preventDefault();
								event.stopPropagation();
								if (source) search();
							}
						}}
					>
						<Search
							placeholder={wp.i18n.__('Search layouts', 'siteorigin-panels')}
							value={source ? draft : view.query}
							set={(input) => {
								if (source) setDraft(input);
								else change({ ...view, query: input });
							}}
						/>
						{source && (
							<Button onClick={search} disabled={waiting}>
								{external && !view.requested
									? wp.i18n.__('Browse', 'siteorigin-panels')
									: wp.i18n.__('Search', 'siteorigin-panels')}
							</Button>
						)}
					</div>
				)}
			</div>
			{error && (
				<Message error onClose={() => fail('')}>
					{error}
				</Message>
			)}
			{external && (
				<div className="sop-catalog-consent">
					<p>
						{enabled
							? wp.i18n.__(
									'Online layout searches use the selected directory.',
									'siteorigin-panels',
								)
							: wp.i18n.__(
									'Allow this site to contact the online layout directory for listings and search results. This preference applies to your account. You can turn it off here.',
									'siteorigin-panels',
								)}
					</p>
					<Button
						tone={enabled ? 'plain' : 'primary'}
						data-so-browse={enabled ? 'disable' : 'enable'}
						onClick={() => consent(!enabled)}
						disabled={waiting}
					>
						{enabled
							? wp.i18n.__('Disable online layouts', 'siteorigin-panels')
							: wp.i18n.__('Enable and browse', 'siteorigin-panels')}
					</Button>
				</div>
			)}
			{waiting ? (
				<Busy />
			) : source ? (
				(!external || (enabled && view.requested)) && (
					<Entries
						key={JSON.stringify([view.source, view.page, view.query])}
						view={view}
						change={change}
						load={load}
						restore={restore}
					/>
				)
			) : (
				<>
					{saved && !sources.length && config.layoutTabs && !!layouts.length && (
						<h2 className="sop-heading">{saved}</h2>
					)}
					{layouts.map(([slug, entry]) => (
						<button
							key={slug}
							className="sop-choice"
							data-so-choice={'saved:' + slug}
							type="button"
							onClick={() =>
								load(
									async () =>
										(
											await wp.apiFetch<{ panelsData: unknown }>({
												path: path('layouts/' + encodeURIComponent(slug), {
													postId,
												}),
											})
										).panelsData,
								)
							}
						>
							<Icon name="grid" />
							<span>
								<strong>{text(entry.name)}</strong>
								{entry.description && <small>{text(entry.description)}</small>}
							</span>
						</button>
					))}
					<Starters query={view.query} onSelect={pick} otherResults={!!layouts.length} />
				</>
			)}
		</>
	);
}
