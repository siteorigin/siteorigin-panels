import event from './patterns/event.json';
import { searchCase } from './locale.ts';
import feature from './patterns/feature.json';
import services from './patterns/services.json';
import profile from './patterns/profile.json';
import {
	cloneRow,
	fields,
	read,
	string,
	weights,
	write,
	type Layout,
	type Page,
} from './layout.ts';

const starters = [feature, services, event, profile].map((document) => ({
	name: document.name,
	description: document.description,
	page: read(document.panels_data),
}));

/** Render a diagram of the actual columns, never the widget markup. */
function Diagram({ page }: { page: Page }) {
	return (
		<span aria-hidden="true" className="sop-diagram">
			{page.rows.map(({ key, columns, fields: row }, index) => {
				const rowStyle = fields(row.style);
				const values = weights(page.rows[index]);
				return (
					<span key={key} className="sop-diagram__row">
						{columns.map((column, i) => {
							const style = fields(column.fields.style);
							return (
								<span
									key={column.key}
									className="sop-diagram__column"
									style={{
										flex: values[i],
										backgroundColor:
											string(style.background || rowStyle.background) ||
											'#eef2f6',
										color:
											string(style.font_color || rowStyle.font_color) ||
											'#3a5368',
									}}
								>
									<span />
									<span />
									<span />
								</span>
							);
						})}
					</span>
				);
			})}
		</span>
	);
}
export function Starters({
	query,
	onSelect,
	otherResults,
}: {
	query: string;
	onSelect: (layout: Layout) => void;
	otherResults: boolean;
}) {
	const words = searchCase(query.trim()).split(/\s+/);
	const available = starters.filter((item) => {
		const text = searchCase(item.name + ' ' + item.description);
		return words.every((word) => text.includes(word));
	});
	if (!available.length)
		return otherResults ? null : (
			<p role="status">{wp.i18n.__('No matching layouts.', 'siteorigin-panels')}</p>
		);
	return (
		<section className="sop-starters">
			<h2 className="sop-heading">{wp.i18n.__('Starter layouts', 'siteorigin-panels')}</h2>
			<div className="sop-starter-grid">
				{available.map(({ name, description, page }) => (
					<button
						key={name}
						type="button"
						className="sop-starter"
						data-so-choice={'starter:' + name}
						onClick={() => onSelect(write({ ...page, rows: page.rows.map(cloneRow) }))}
					>
						<Diagram page={page} />
						<span className="sop-starter__caption">
							<strong>{name}</strong>
							<small>{description}</small>
						</span>
					</button>
				))}
			</div>
		</section>
	);
}
