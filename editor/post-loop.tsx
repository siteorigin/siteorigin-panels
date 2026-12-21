import { display, failure, type Config } from './config.ts';
import { bool, string, type Data } from './layout.ts';
import { loopQuery, queryList, queryTerms, queryText } from './loop-query.ts';
import { Button, Busy, Icon, Message } from './ui.tsx';

const { sprintf } = wp.i18n;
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
								result.title ||
									result.name ||
									wp.i18n.__('Untitled', 'siteorigin-panels'),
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
													wp.i18n.__('%1$s %2$s', 'siteorigin-panels'),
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
						{wp.i18n.__('No matches found.', 'siteorigin-panels')}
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
		_all: wp.i18n.__('All public types', 'siteorigin-panels'),
		any: wp.i18n.__('All searchable types', 'siteorigin-panels'),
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
			{wp.i18n.__(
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
								wp.i18n.__(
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
								<legend>{wp.i18n.__('Post types', 'siteorigin-panels')}</legend>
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
							wp.i18n.__('Posts per page', 'siteorigin-panels'),
							true,
							wp.i18n.__(
								'Enter −1 to show every matching post.',
								'siteorigin-panels',
							),
							wp.i18n.__('Site default', 'siteorigin-panels'),
						)}
						{field(
							'offset',
							wp.i18n.__('Skip posts', 'siteorigin-panels'),
							true,
							undefined,
							'0',
						)}
						{choice(
							'orderby',
							wp.i18n.__('Order by', 'siteorigin-panels'),
							{
								date: wp.i18n.__('Publish date', 'siteorigin-panels'),
								modified: wp.i18n.__('Last modified', 'siteorigin-panels'),
								title: wp.i18n.__('Title', 'siteorigin-panels'),
								author: wp.i18n.__('Author', 'siteorigin-panels'),
								name: wp.i18n.__('Slug', 'siteorigin-panels'),
								parent: wp.i18n.__('Parent', 'siteorigin-panels'),
								comment_count: wp.i18n.__('Comment count', 'siteorigin-panels'),
								menu_order: wp.i18n.__('Menu order', 'siteorigin-panels'),
								post__in: wp.i18n.__(
									'Order of included posts',
									'siteorigin-panels',
								),
								rand: wp.i18n.__('Random', 'siteorigin-panels'),
								ID: wp.i18n.__('Post ID', 'siteorigin-panels'),
								meta_value: wp.i18n.__('Custom field text', 'siteorigin-panels'),
								meta_value_num: wp.i18n.__(
									'Custom field number',
									'siteorigin-panels',
								),
							},
							'date',
						)}
						{choice(
							'order',
							wp.i18n.__('Order', 'siteorigin-panels'),
							{
								DESC: wp.i18n.__('Descending', 'siteorigin-panels'),
								ASC: wp.i18n.__('Ascending', 'siteorigin-panels'),
							},
							'DESC',
						)}
						{queryText(source.orderby).startsWith('meta_value') &&
							field('meta_key', wp.i18n.__('Custom field key', 'siteorigin-panels'))}
						{choice('sticky', wp.i18n.__('Sticky posts', 'siteorigin-panels'), {
							'': wp.i18n.__('Show first', 'siteorigin-panels'),
							ignore: wp.i18n.__('Keep normal order', 'siteorigin-panels'),
							only: wp.i18n.__('Only sticky posts', 'siteorigin-panels'),
							exclude: wp.i18n.__('Exclude sticky posts', 'siteorigin-panels'),
						})}
						{field('s', wp.i18n.__('Search keywords', 'siteorigin-panels'))}
					</div>
					<details className="sop-section">
						<summary>
							<Icon name="chevron" />
							{wp.i18n.__('Include or exclude posts', 'siteorigin-panels')}
						</summary>
						<div className="sop-fields">
							{!structured('post__in') && !structured('post__not_in') && (
								<Lookup
									label={wp.i18n.__('Find posts by title', 'siteorigin-panels')}
									route={'search?type=post' + searchTypes}
									actions={[
										action(
											'post__in',
											wp.i18n.__('Include', 'siteorigin-panels'),
											'post__not_in',
										),
										action(
											'post__not_in',
											wp.i18n.__('Exclude', 'siteorigin-panels'),
											'post__in',
										),
									]}
								/>
							)}
							{field(
								'post__in',
								wp.i18n.__('Included post IDs', 'siteorigin-panels'),
							)}
							{field(
								'post__not_in',
								wp.i18n.__('Excluded post IDs', 'siteorigin-panels'),
							)}
							<p className="sop-help sop-span">
								{wp.i18n.__(
									'Separate IDs with commas. When you include specific posts, other posts are hidden.',
									'siteorigin-panels',
								)}
							</p>
						</div>
					</details>
					<details className="sop-section">
						<summary>
							<Icon name="chevron" />
							{wp.i18n.__('Categories, tags and authors', 'siteorigin-panels')}
						</summary>
						<div className="sop-fields">
							{!structured('tax_query') && (
								<>
									{taxonomy && (
										<>
											<Choice
												label={wp.i18n.__('Taxonomy', 'siteorigin-panels')}
												value={taxonomy}
												select={selectTaxonomy}
												options={taxonomies}
											/>
											{choice(
												'tax_query_relation',
												wp.i18n.__('Match terms', 'siteorigin-panels'),
												{
													OR: wp.i18n.__('Any term', 'siteorigin-panels'),
													AND: wp.i18n.__(
														'Every term',
														'siteorigin-panels',
													),
												},
												'OR',
											)}
											<Lookup
												key={taxonomy}
												label={wp.i18n.__(
													'Find terms',
													'siteorigin-panels',
												)}
												route={
													settings.taxonomies[taxonomy].restBase +
													'?hide_empty=false'
												}
												actions={[
													action(
														'tax_query',
														wp.i18n.__('Select', 'siteorigin-panels'),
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
											wp.i18n.__('Taxonomy terms', 'siteorigin-panels'),
											false,
											wp.i18n.__(
												'Use comma-separated taxonomy and slug pairs, such as category:news,post_tag:music.',
												'siteorigin-panels',
											),
										)}
									</div>
								</>
							)}
							{!structured('author') && (
								<Lookup
									label={wp.i18n.__('Find authors', 'siteorigin-panels')}
									route="users?context=view"
									actions={[
										action('author', wp.i18n.__('Select', 'siteorigin-panels')),
									]}
								/>
							)}
							{field('author', wp.i18n.__('Author IDs', 'siteorigin-panels'))}
							{field('author_name', wp.i18n.__('Author slug', 'siteorigin-panels'))}
						</div>
					</details>
				</>
			)}
			<details className="sop-section">
				<summary>
					<Icon name="chevron" />
					{wp.i18n.__('Advanced query settings', 'siteorigin-panels')}
				</summary>
				<div className="sop-fields">
					{!query.opaque && (
						<>
							{field(
								'post_parent',
								wp.i18n.__('Parent post ID', 'siteorigin-panels'),
								true,
							)}
							{field('cat', wp.i18n.__('Category filter', 'siteorigin-panels'))}
							{field(
								'category__in',
								wp.i18n.__('Included category IDs', 'siteorigin-panels'),
							)}
							{field(
								'category__not_in',
								wp.i18n.__('Excluded category IDs', 'siteorigin-panels'),
							)}
							{field('tag__in', wp.i18n.__('Included tag IDs', 'siteorigin-panels'))}
							{field(
								'tag__not_in',
								wp.i18n.__('Excluded tag IDs', 'siteorigin-panels'),
							)}
							{field(
								'category_name',
								wp.i18n.__('Category slug', 'siteorigin-panels'),
							)}
							{field('tag', wp.i18n.__('Tag slug', 'siteorigin-panels'))}
							{!queryText(source.orderby).startsWith('meta_value') &&
								field(
									'meta_key',
									wp.i18n.__('Custom field key', 'siteorigin-panels'),
								)}
							{field(
								'meta_value',
								wp.i18n.__('Custom field value', 'siteorigin-panels'),
							)}
							{field('year', wp.i18n.__('Year', 'siteorigin-panels'), true)}
							{field(
								'monthnum',
								wp.i18n.__('Month number', 'siteorigin-panels'),
								true,
							)}
							{field('day', wp.i18n.__('Day of month', 'siteorigin-panels'), true)}
						</>
					)}
					{value.additional == null || typeof value.additional === 'string' ? (
						<div className="sop-span">
							<Field
								label={wp.i18n.__(
									'Additional query arguments',
									'siteorigin-panels',
								)}
								value={string(value.additional)}
								change={(additional) => onChange({ ...value, additional })}
								placeholder="post_status=publish"
								help={wp.i18n.__(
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
					label={wp.i18n.__('Title', 'siteorigin-panels')}
					value={string(value.title)}
					change={(title) => onChange({ ...value, title })}
				/>
				<Choice
					label={wp.i18n.__('Template', 'siteorigin-panels')}
					value={string(value.template)}
					options={{
						'': wp.i18n.__('Title and excerpt', 'siteorigin-panels'),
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
					{wp.i18n.__('Follow the more tag', 'siteorigin-panels')}
				</label>
			</div>
			<Editor {...props} />
		</div>
	);
}
