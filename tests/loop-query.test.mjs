import { test } from 'node:test';
import assert from 'node:assert/strict';
import { loopQuery, queryList, queryTerms, queryText } from '../editor/loop-query.ts';

test('Post Loop preserves old fields and updates additional arguments before the selector', () => {
	const original = {
		title: 'Café',
		pagination_id: 432,
		posts_per_page: 1,
		author: '2',
		posts: {
			posts_per_page: 2,
			additional: 'posts_per_page=3&orderby=ID&plugin=x%2fy',
			vendor: 'AX',
		},
		additional: '?posts_per_page=4&vendor=A%20B&&show=1',
	};
	const query = loopQuery(original);
	assert.equal(query.source.posts_per_page, '4');
	assert.equal(query.source.author, '2');
	assert.deepEqual(query.edit('posts_per_page', '20'), {
		...original,
		additional: '?posts_per_page=20&vendor=A%20B&&show=1',
	});
	const ordered = query.edit('orderby', 'post__in');
	assert.equal(ordered.posts.additional, 'posts_per_page=3&orderby=post__in&plugin=x%2fy');
	assert.deepEqual(query.edit('author', ''), { ...original, author: null });
	assert.equal(original.posts.additional, 'posts_per_page=3&orderby=ID&plugin=x%2fy');
});

test('Post Loop retains query-string and JSON encodings, including nested array shapes', () => {
	const original = { posts: '?post__in[]=1&post__in%5B%5D=9&custom=Rock%20%26%20Jazz&s=one+two' };
	const query = loopQuery(original);
	assert.equal(query.source.s, 'one two');
	assert.deepEqual(queryList(query.source.post__in), ['1', '9']);
	assert.equal(
		query.edit('post__in', '9, 18').posts,
		'?post__in%5B%5D=9&post__in%5B%5D=18&custom=Rock%20%26%20Jazz&s=one+two',
	);
	assert.equal(query.edit('post__in', '').posts, '?custom=Rock%20%26%20Jazz&s=one+two');
	const terms = {
		post_type: ['post', 'page'],
		post__in: [4, 21],
		posts_per_page: 4,
		custom: { object: ['yes'] },
	};
	const parsed = loopQuery({ posts: JSON.stringify(terms) });
	assert.equal(
		parsed.edit('post_type', 'page').posts,
		JSON.stringify({ ...terms, post_type: ['page'] }),
	);
	assert.equal(
		parsed.edit('post__in', '1,2').posts,
		JSON.stringify({ ...terms, post__in: [1, 2] }),
	);
	assert.equal(
		parsed.edit('posts_per_page', '-1').posts,
		JSON.stringify({ ...terms, posts_per_page: -1 }),
	);
	assert.deepEqual(queryList(' 2, 3, ,4,3 '), ['2', '3', '4']);
	assert.equal(queryText([1, 2, 3]), '1,2,3');
});

test('Post Loop recognizes filtered separators and leaves other fields byte-exact', () => {
	const input =
		'?post_type=page&amp;post__in[]=7&amp;post__in%5B%5D=4&amp;label=Rock%20%26amp%3B%20Pop&s=Pine';
	const reader = loopQuery({ posts: input });
	assert.deepEqual(reader.source.post__in, ['7', '4']);
	assert.equal(reader.source.s, 'Pine');
	assert.equal(
		reader.edit('post__in', '6,9').posts,
		'?post_type=page&amp;post__in%5B%5D=6&amp;post__in%5B%5D=9&amp;label=Rock%20%26amp%3B%20Pop&s=Pine',
	);
	assert.equal(reader.edit('post_type', '').posts, input.replace('post_type=page&amp;', ''));
	assert.equal(reader.edit('s', 'Sea & sky').posts, input.replace('&s=Pine', '&s=Sea+%26+sky'));
	const nested = loopQuery({ posts: { additional: 's=Rock+%26amp%3B+Pop&amp;author=5' } });
	assert.equal(nested.source.s, 'Rock &amp; Pop');
	assert.deepEqual(nested.edit('author', '6').posts, {
		additional: 's=Rock+%26amp%3B+Pop&amp;author=6',
	});
});

test('Post Loop does not overwrite malformed imports or complex criteria with a flat value', () => {
	for (const posts of ['{invalid', { additional: '[' }, [{}], 42]) {
		const value = { posts };
		const query = loopQuery(value);
		assert.equal(query.opaque, true);
		assert.equal(query.edit('s', 'ignored'), value);
	}
	for (const posts of [
		{ tax_query: [{ taxonomy: 'genre', terms: ['Jazz'] }] },
		{ tax_query: { relation: 'OR', 0: { taxonomy: 'genre' } } },
		'tax_query[0][taxonomy]=genre&tax_query[0][terms][]=Jazz',
	]) {
		const value = { posts };
		const query = loopQuery(value);
		assert.equal(query.structured('tax_query'), true);
		assert.equal(query.edit('tax_query', 'genre:folk'), value);
		assert.equal(loopQuery(query.edit('order', 'ASC')).structured('tax_query'), true);
		assert.equal(query.edit('vendor', 'overwrite'), value);
	}
});

test('Post Loop edits previous top-level settings without forcing a new query format', () => {
	const legacy = {
		post_type: 'page',
		orderby: 'ID',
		template: 'legacy-loop.php',
		vendor: { ordering: 'newest' },
	};
	assert.deepEqual(loopQuery(legacy).edit('order', 'DESC'), { ...legacy, order: 'DESC' });
	assert.deepEqual(loopQuery(legacy).edit('post_type', 'post,page'), {
		...legacy,
		post_type: 'post,page',
	});
	assert.deepEqual(loopQuery({ title: 'New' }).edit('post_type', 'post,page'), {
		title: 'New',
		posts: { post_type: 'post,page' },
	});
});

test('Post Loop term groups retain their taxonomy when the first term is removed', () => {
	const terms = queryTerms('news,genre:jazz, folk ,post_tag:events,live,genre:live,genre:jazz');
	assert.deepEqual(terms, [
		'category:news',
		'genre:jazz',
		'genre:folk',
		'post_tag:events',
		'post_tag:live',
		'genre:live',
	]);
	assert.equal(queryTerms(terms.slice(2).join(','))[0], 'genre:folk');
});
