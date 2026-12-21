import { display, failure, type Config } from './config.ts';
import { bool, string, type Data } from './layout.ts';
import { loopQuery, queryList, queryTerms, queryText } from './loop-query.ts';
import { Button, Busy, Icon, Message } from './ui.tsx';

const { __, sprintf } = wp.i18n;
const { useEffect, useState } = wp.element;
type Settings = NonNullable<Config['postLoop']>;
type Input = {
	settings: Settings;
	value: Data;
	onChange: (instance: Data) => void;
};
type Result = { id: number; title?: string; name?: string; slug?: string; subtype?: string };
type LookupAction = {
	label: string;
	selected: (result: Result) => boolean;
	pick: (result: Result) => void;
};

function Lookup({
	label,
	route,
	actions,
}: {
	label: string;
	route: string;
	actions: LookupAction[];
}) {
	const [term, search] = useState('');
	const [response, update] = useState<{ path: string; results?: Result[]; error?: string }>();
	const path = term.trim()
		? '/wp/v2/' + route + '&per_page=8&search=' + encodeURIComponent(term.trim())
		: '';
	useEffect(() => {
		if (!path) return;
		const controller = new AbortController();
		const { signal } = controller;
		const timer = window.setTimeout(async () => {
			try {
				const results = await wp.apiFetch<Result[]>({ path, signal });
				if (!signal.aborted) update({ path, results });
			} catch (reason) {
				if (!signal.aborted) update({ path, error: failure(reason) });
			}
		}, 250);
		return () => {
			clearTimeout(timer);
			controller.abort();
		};
	}, [path]);
	const matches = response?.path === path ? response : undefined;
	return (
		<div className="sop-span sop-loop-lookup">
			<label className="sop-field">
				<span>{label}</span>
				<input
					value={term}
					type="search"
					onChange={(event) => search(event.currentTarget.value)}
				/>
			</label>
			{path &&
				(!matches ? (
					<Busy />
				) : matches.error ? (
					<Message error>{matches.error}</Message>
				) : matches.results?.length ? (
					<ul className="sop-loop-results" aria-label={label}>
						{matches.results.map((result) => {
							const title = display(
								result.title || result.name || __('Untitled', 'siteorigin-panels'),
							);
							return (
								<li key={result.id}>
									<span>
										{title} <small>#{result.id}</small>
									</span>
									<div className="sop-actions">
										{actions.map((action) => (
											<Button
												key={action.label}
												aria-pressed={action.selected(result)}
												label={sprintf(
													__('%1$s %2$s', 'siteorigin-panels'),
													action.label,
													title,
												)}
												onClick={() => action.pick(result)}
											>
												{action.label}
											</Button>
										))}
									</div>
								</li>
							);
						})}
					</ul>
				) : (
					<p className="sop-help" role="status">
						{__('No matches found.', 'siteorigin-panels')}
					</p>
				))}
		</div>
	);
}

function Choice({
	label,
	value,
	select,
	options,
}: {
	label: string;
	value: string;
	select: (text: string) => void;
	options: Record<string, string>;
}) {
	return (
		<label className="sop-field">
			<span>{label}</span>
			<select value={value} onChange={(event) => select(event.currentTarget.value)}>
				{!Object.prototype.hasOwnProperty.call(options, value) && (
					<option value={value}>{value}</option>
				)}
				{Object.entries(options).map(([key, text]) => (
					<option key={key} value={key}>
						{display(text)}
					</option>
				))}
			</select>
		</label>
	);
}

// Keep the raw draft during typing. A numeric array such as [4,5] cannot
// represent the trailing comma as the user is adding another ID.
function Field({
	label,
	value,
	change,
	numeric = false,
	help,
	placeholder,
}: {
	label: string;
	value: string;
	change: (next: string) => void;
	numeric?: boolean;
	help?: string;
	placeholder?: string;
}) {
	const [editing, edit] = useState<string | null>(null);
	return (
		<div className="sop-control">
			<label className="sop-field">
				<span>{label}</span>
				<input
					type="text"
					inputMode={numeric ? 'numeric' : undefined}
					value={editing ?? value}
					placeholder={placeholder}
					onBlur={() => edit(null)}
					onChange={(event) => {
						const text = event.currentTarget.value;
						edit(text);
						change(text);
					}}
				/>
			</label>
			{help && <p className="sop-help">{help}</p>}
		</div>
	);
}

function toggle(values: string[], key: string) {
	return values.includes(key) ? values.filter((value) => value !== key) : [...values, key];
}

function Editor({ value, settings, onChange }: Input) {
	const query = loopQuery(value);
	const [selectedTaxonomy, selectTaxonomy] = useState('');
	const { source, structured } = query;
	const set = (key: string, text: string) => onChange(query.edit(key, text));
	const field = (
		key: string,
		label: string,
		numeric = false,
		help?: string,
		placeholder?: string,
	) =>
		structured(key) ? null : (
			<Field
				key={key}
				value={queryText(source[key])}
				change={(next) => set(key, next)}
				{...{ label, numeric, help, placeholder }}
			/>
		);
	const choice = (key: string, label: string, options: Record<string, string>, fallback = '') =>
		structured(key) ? null : (
			<Choice
				label={label}
				value={queryText(source[key]) || fallback}
				options={options}
				select={(text) => set(key, text)}
			/>
		);
	const types = queryList(source.post_type);
	if (!types.length) types.push('post');
	const wildcard = (type: string) => type === '_all' || type === 'any';
	const typeNames = {
		...settings.types,
		...Object.fromEntries(
			types
				.filter((type) => !Object.prototype.hasOwnProperty.call(settings.types, type))
				.map((type) => [type, type]),
		),
		_all: __('All public types', 'siteorigin-panels'),
		any: __('All searchable types', 'siteorigin-panels'),
	};
	const taxonomies = Object.fromEntries(
		Object.entries(settings.taxonomies)
			.filter(
				([, taxonomy]) =>
					taxonomy.restBase &&
					/^[a-z0-9_-]+$/i.test(taxonomy.restBase) &&
					(types.some(wildcard) || types.some((type) => taxonomy.types.includes(type))),
			)
			.map(([name, taxonomy]) => [name, taxonomy.label]),
	);
	const taxonomy = Object.prototype.hasOwnProperty.call(taxonomies, selectedTaxonomy)
		? selectedTaxonomy
		: Object.keys(taxonomies)[0];
	const searchTypes = types.some(wildcard)
		? ''
		: '&subtype=' + encodeURIComponent(types.join(','));
	const chosen = (key: string) =>
		key === 'tax_query' ? queryTerms(source[key]) : queryList(source[key]);
	const action = (
		key: string,
		label: string,
		opposite = '',
		identify = (item: Result) => String(item.id),
	): LookupAction => ({
		label,
		selected: (result) => chosen(key).includes(identify(result)),
		pick: (result) => {
			const id = identify(result);
			const selected = toggle(chosen(key), id);
			let next = query.edit(key, selected.join(','));
			const other = queryList(source[opposite]);
			if (opposite && selected.includes(id) && other.includes(id))
				next = loopQuery(next).edit(
					opposite,
					other.filter((value) => value !== id).join(','),
				);
			onChange(next);
		},
	});

	const warning = query.opaque ? (
		<Message>
			{__(
				'The saved query uses a custom format. Its original value will be preserved.',
				'siteorigin-panels',
			)}
		</Message>
	) : null;
	if (warning && value.additional != null && typeof value.additional !== 'string') return warning;
	const advanced = [
		'tax_query',
		'meta_query',
		'date_query',
		'orderby',
		'post_type',
		'author',
		'post__in',
		'post__not_in',
	].filter(structured);
	return (
		<>
			{warning || (
				<>
					{advanced.length > 0 && (
						<Message>
							{sprintf(
								__(
									'Advanced rules are preserved as supplied for %s.',
									'siteorigin-panels',
								),
								advanced.join(', '),
							)}
						</Message>
					)}
					<div className="sop-fields sop-loop-main">
						{!structured('post_type') && (
							<fieldset className="sop-field sop-span">
								<legend>{__('Post types', 'siteorigin-panels')}</legend>
								<div className="sop-actions">
									{Object.entries(typeNames).map(([key, name]) => (
										<Button
											key={key}
											aria-pressed={types.includes(key)}
											disabled={types.length === 1 && types.includes(key)}
											onClick={() =>
												set(
													'post_type',
													wildcard(key)
														? key
														: toggle(
																types.filter(
																	(type) => !wildcard(type),
																),
																key,
															).join(','),
												)
											}
										>
											{display(name)}
										</Button>
									))}
								</div>
							</fieldset>
						)}
						{field(
							'posts_per_page',
							__('Posts per page', 'siteorigin-panels'),
							true,
							__('Enter −1 to show every matching post.', 'siteorigin-panels'),
							__('Site default', 'siteorigin-panels'),
						)}
						{field(
							'offset',
							__('Skip posts', 'siteorigin-panels'),
							true,
							undefined,
							'0',
						)}
						{choice(
							'orderby',
							__('Order by', 'siteorigin-panels'),
							{
								date: __('Publish date', 'siteorigin-panels'),
								modified: __('Last modified', 'siteorigin-panels'),
								title: __('Title', 'siteorigin-panels'),
								author: __('Author', 'siteorigin-panels'),
								name: __('Slug', 'siteorigin-panels'),
								parent: __('Parent', 'siteorigin-panels'),
								comment_count: __('Comment count', 'siteorigin-panels'),
								menu_order: __('Menu order', 'siteorigin-panels'),
								post__in: __('Order of included posts', 'siteorigin-panels'),
								rand: __('Random', 'siteorigin-panels'),
								ID: __('Post ID', 'siteorigin-panels'),
								meta_value: __('Custom field text', 'siteorigin-panels'),
								meta_value_num: __('Custom field number', 'siteorigin-panels'),
							},
							'date',
						)}
						{choice(
							'order',
							__('Order', 'siteorigin-panels'),
							{
								DESC: __('Descending', 'siteorigin-panels'),
								ASC: __('Ascending', 'siteorigin-panels'),
							},
							'DESC',
						)}
						{queryText(source.orderby).startsWith('meta_value') &&
							field('meta_key', __('Custom field key', 'siteorigin-panels'))}
						{choice('sticky', __('Sticky posts', 'siteorigin-panels'), {
							'': __('Show first', 'siteorigin-panels'),
							ignore: __('Keep normal order', 'siteorigin-panels'),
							only: __('Only sticky posts', 'siteorigin-panels'),
							exclude: __('Exclude sticky posts', 'siteorigin-panels'),
						})}
						{field('s', __('Search keywords', 'siteorigin-panels'))}
					</div>
					<details className="sop-section">
						<summary>
							<Icon name="chevron" />
							{__('Include or exclude posts', 'siteorigin-panels')}
						</summary>
						<div className="sop-fields">
							{!structured('post__in') && !structured('post__not_in') && (
								<Lookup
									label={__('Find posts by title', 'siteorigin-panels')}
									route={'search?type=post' + searchTypes}
									actions={[
										action(
											'post__in',
											__('Include', 'siteorigin-panels'),
											'post__not_in',
										),
										action(
											'post__not_in',
											__('Exclude', 'siteorigin-panels'),
											'post__in',
										),
									]}
								/>
							)}
							{field('post__in', __('Included post IDs', 'siteorigin-panels'))}
							{field('post__not_in', __('Excluded post IDs', 'siteorigin-panels'))}
							<p className="sop-help sop-span">
								{__(
									'Separate IDs with commas. When you include specific posts, other posts are hidden.',
									'siteorigin-panels',
								)}
							</p>
						</div>
					</details>
					<details className="sop-section">
						<summary>
							<Icon name="chevron" />
							{__('Categories, tags and authors', 'siteorigin-panels')}
						</summary>
						<div className="sop-fields">
							{!structured('tax_query') && (
								<>
									{taxonomy && (
										<>
											<Choice
												label={__('Taxonomy', 'siteorigin-panels')}
												value={taxonomy}
												select={selectTaxonomy}
												options={taxonomies}
											/>
											{choice(
												'tax_query_relation',
												__('Match terms', 'siteorigin-panels'),
												{
													OR: __('Any term', 'siteorigin-panels'),
													AND: __('Every term', 'siteorigin-panels'),
												},
												'OR',
											)}
											<Lookup
												key={taxonomy}
												label={__('Find terms', 'siteorigin-panels')}
												route={
													settings.taxonomies[taxonomy].restBase +
													'?hide_empty=false'
												}
												actions={[
													action(
														'tax_query',
														__('Select', 'siteorigin-panels'),
														'',
														(item) => taxonomy + ':' + item.slug,
													),
												]}
											/>
										</>
									)}
									<div className="sop-span">
										{field(
											'tax_query',
											__('Taxonomy terms', 'siteorigin-panels'),
											false,
											__(
												'Use comma-separated taxonomy and slug pairs, such as category:news,post_tag:music.',
												'siteorigin-panels',
											),
										)}
									</div>
								</>
							)}
							{!structured('author') && (
								<Lookup
									label={__('Find authors', 'siteorigin-panels')}
									route="users?context=view"
									actions={[action('author', __('Select', 'siteorigin-panels'))]}
								/>
							)}
							{field('author', __('Author IDs', 'siteorigin-panels'))}
							{field('author_name', __('Author slug', 'siteorigin-panels'))}
						</div>
					</details>
				</>
			)}
			<details className="sop-section">
				<summary>
					<Icon name="chevron" />
					{__('Advanced query settings', 'siteorigin-panels')}
				</summary>
				<div className="sop-fields">
					{!query.opaque && (
						<>
							{field('post_parent', __('Parent post ID', 'siteorigin-panels'), true)}
							{field('cat', __('Category filter', 'siteorigin-panels'))}
							{field(
								'category__in',
								__('Included category IDs', 'siteorigin-panels'),
							)}
							{field(
								'category__not_in',
								__('Excluded category IDs', 'siteorigin-panels'),
							)}
							{field('tag__in', __('Included tag IDs', 'siteorigin-panels'))}
							{field('tag__not_in', __('Excluded tag IDs', 'siteorigin-panels'))}
							{field('category_name', __('Category slug', 'siteorigin-panels'))}
							{field('tag', __('Tag slug', 'siteorigin-panels'))}
							{!queryText(source.orderby).startsWith('meta_value') &&
								field('meta_key', __('Custom field key', 'siteorigin-panels'))}
							{field('meta_value', __('Custom field value', 'siteorigin-panels'))}
							{field('year', __('Year', 'siteorigin-panels'), true)}
							{field('monthnum', __('Month number', 'siteorigin-panels'), true)}
							{field('day', __('Day of month', 'siteorigin-panels'), true)}
						</>
					)}
					{value.additional == null || typeof value.additional === 'string' ? (
						<div className="sop-span">
							<Field
								label={__('Additional query arguments', 'siteorigin-panels')}
								value={string(value.additional)}
								change={(additional) => onChange({ ...value, additional })}
								placeholder="post_status=publish"
								help={__(
									'These arguments override matching fields above.',
									'siteorigin-panels',
								)}
							/>
						</div>
					) : null}
				</div>
			</details>
		</>
	);
}

export function PostLoop(props: Input) {
	const { onChange, settings, value } = props;
	return (
		<div className="sop-loop">
			<div className="sop-fields">
				<Field
					label={__('Title', 'siteorigin-panels')}
					value={string(value.title)}
					change={(title) => onChange({ ...value, title })}
				/>
				<Choice
					label={__('Template', 'siteorigin-panels')}
					value={string(value.template)}
					options={{
						'': __('Title and excerpt', 'siteorigin-panels'),
						...settings.templates,
					}}
					select={(template) => onChange({ ...value, template })}
				/>
				<label className="sop-check sop-span">
					<input
						type="checkbox"
						checked={bool(value.more)}
						onChange={(event) =>
							onChange({ ...value, more: event.currentTarget.checked })
						}
					/>
					{__('Follow the more tag', 'siteorigin-panels')}
				</label>
			</div>
			<Editor {...props} />
		</div>
	);
}
