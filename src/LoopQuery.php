<?php
namespace SiteOrigin\Panels;

/** Translate the pre-selector fields, Widgets Bundle queries and the additional query string. */
final class LoopQuery {
	const SELECTOR = array(
		'post_type',
		'posts_per_page',
		'posts_limit',
		'order',
		'orderby',
		'offset',
		'author',
		'author_name',
		'post__in',
		'post__not_in',
		'tag__in',
		'tag__not_in',
		'category__in',
		'category__not_in',
		'cat',
		'tag',
		'tag_id',
		'category_name',
		'year',
		'monthnum',
		'day',
		'post_parent',
		'p',
		's',
		'meta_key',
		'meta_value',
		'meta_query',
		'tax_query',
		'tax_query_relation',
		'date_query',
		'sticky',
		'post_status',
		'post_mime_type',
		'ignore_sticky_posts',
		'additional',
		'fields',
	);

	public static function presets(): array {
		$types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			$types[ $type->name ] = $type->labels->name;
		}
		$taxonomies = array();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			$entry = array(
				'label' => $taxonomy->labels->name,
				'types' => array_values( array_intersect( (array) $taxonomy->object_type, array_keys( $types ) ) ),
			);
			if ( $taxonomy->show_in_rest ) {
				$entry['restBase'] = $taxonomy->rest_base ?: $taxonomy->name;
			}
			$taxonomies[ $taxonomy->name ] = $entry;
		}
		$labels = LoopTemplates::labels();
		return array(
			'templates'       => (object) $labels,
			'defaultTemplate' => isset( $labels['loop.php'] ) ? 'loop.php' : '',
			'types'           => (object) $types,
			'taxonomies'      => (object) $taxonomies,
		);
	}

	/** Only recognize HTML escaping between query arguments. Do not decode the values twice. */
	public static function parameters( string $input ): array {
		$input = ltrim( $input, " \t\r\n?" );
		if ( false !== strpos( $input, '&amp;' ) ) {
			// PHP-style bracket groups occur in selected IDs and nested tax and meta queries.
			$input = preg_replace( '/&amp;(?=[\w-]+(?:(?:%5b|\[)[\w-]*(?:%5d|\])){0,12}=)/i', '&', $input );
		}
		return wp_parse_args( $input );
	}

	public static function settings( $input ): array {
		if ( is_string( $input ) && substr( ltrim( $input ), 0, 1 ) === '{' ) {
			$decoded = json_decode( $input, true );
			return is_array( $decoded ) ? $decoded : array();
		}
		if ( is_string( $input ) ) {
			return self::parameters( $input );
		}
		return is_array( $input ) ? wp_parse_args( $input ) : array();
	}

	public static function selector( array $instance ): array {
		$fields   = array_intersect_key( $instance, array_flip( self::SELECTOR ) );
		$selector = self::settings( $instance['posts'] ?? array() );
		$values   = $selector + $fields;
		$values   = self::settings( $values['additional'] ?? array() ) + $values;
		$values   = self::settings( $instance['additional'] ?? array() ) + $values;
		unset( $values['additional'] );
		return $values;
	}

	private static function ids( $raw ): array {
		$items = is_array( $raw ) ? $raw : ( is_numeric( $raw ) || is_string( $raw ) ? explode( ',', (string) $raw ) : array() );
		return array_values( array_unique( array_filter( array_map( 'absint', array_filter( $items, 'is_numeric' ) ) ) ) );
	}

	/** Without Widgets Bundle, handle persisted selector slugs portably. */
	private static function taxonomy( $terms, $relation ) {
		$clauses  = array( 'relation' => $relation === 'AND' ? 'AND' : 'OR' );
		$taxonomy = 'category';
		foreach ( explode( ',', $terms ) as $term ) {
			if ( strpos( $term, ':' ) !== false ) {
				list( $taxonomy, $term ) = explode( ':', $term, 2 );
			}
			if ( $term !== '' && taxonomy_exists( $taxonomy ) ) {
				$clauses[] = array(
					'taxonomy' => $taxonomy,
					'field'    => 'slug',
					'terms'    => sanitize_title( $term ),
				);
			}
		}
		return count( $clauses ) > 1 ? $clauses : array();
	}

	private static function page( array $instance, &$pagination ): int {
		$pagination = null;
		$name       = 'paged';
		if ( ! empty( $instance['pagination_id'] ) && is_numeric( $instance['pagination_id'] ) &&
			apply_filters( 'siteorigin_panels_post_loop_custom_pagination', false, $instance ) ) {
			$pagination = absint( $instance['pagination_id'] );
			$name       = 'page-' . $pagination;
		}
		$requested = $_GET[ $name ] ?? null;
		if ( $pagination || is_numeric( $requested ) ) {
			return is_numeric( $requested ) ? max( 1, (int) $requested ) : 1;
		}
		$page = (int) get_query_var( 'paged' );
		if ( ! $page && isset( $_SERVER['REQUEST_URI'] ) ) {
			$path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
			$base = preg_quote( $GLOBALS['wp_rewrite']->pagination_base ?? 'page', '~' );
			if ( is_string( $path ) && preg_match( '~/' . $base . '/([0-9]+)/?$~', $path, $matches ) ) {
				$page = (int) $matches[1];
			}
		}
		return max( 1, $page );
	}

	public static function args( array $instance, &$pagination, bool $excludeOwner = true ): array {
		$source = self::selector( $instance );
		$query  = array_intersect_key( $source, array_flip( self::SELECTOR ) );
		if ( ! empty( $instance['posts'] ) && function_exists( 'siteorigin_widget_post_selector_process_query' ) ) {
			// The surrounding builder, not WordPress's last global post, is the owner.
			$fromBundle = siteorigin_widget_post_selector_process_query( $source, false );
			if ( is_array( $fromBundle ) ) {
				$query = $fromBundle + $query;
			}
		}
		$types    = $source['post_type'] ?? $query['post_type'] ?? 'post';
		$types    = is_string( $types ) ? explode( ',', $types ) : (array) $types;
		$public   = get_post_types( array( 'public' => true ) );
		$selected = in_array( '_all', $types, true ) ? $public : array_intersect( array_filter( $types, 'is_string' ), $public );
		if ( in_array( 'any', $types, true ) ) {
			$selected = array_intersect( $public, get_post_types( array( 'exclude_from_search' => false ) ) );
		}
		$selected                = array_values( $selected ?: array( 'post' ) );
		$query['post_type']      = count( $selected ) === 1 ? $selected[0] : $selected;
		$count                   = $source['posts_per_page'] ?? $query['posts_per_page'] ?? get_option( 'posts_per_page' );
		$count                   = is_numeric( $count ) ? (int) $count : 10;
		$query['posts_per_page'] = $count === -1 ? -1 : max( 1, min( 500, $count ) );
		if ( ! in_array( $query['fields'] ?? '', array( 'ids', 'id=>parent' ), true ) ) {
			unset( $query['fields'] );
		}
		if ( is_string( $query['tax_query'] ?? null ) ) {
			$query['tax_query'] = self::taxonomy( $query['tax_query'], $source['tax_query_relation'] ?? '' );
		}
		foreach ( array( 'meta_query', 'tax_query', 'date_query' ) as $rule ) {
			if ( ! is_array( $query[ $rule ] ?? null ) ) {
				unset( $query[ $rule ] );
			}
		}
		foreach ( array( 'post__in', 'post__not_in', 'tag__in', 'tag__not_in', 'category__in', 'category__not_in' ) as $key ) {
			if ( isset( $query[ $key ] ) ) {
				$query[ $key ] = self::ids( $query[ $key ] );
			}
		}
		$sticky  = $source['sticky'] ?? '';
		$exclude = $query['post__not_in'] ?? array();
		if ( in_array( $sticky, array( 'only', 'exclude', 'ignore' ), true ) ) {
			$query['ignore_sticky_posts'] = true;
			$pinned                       = self::ids( get_option( 'sticky_posts' ) );
			if ( $sticky === 'only' ) {
				$query['post__in'] = ! empty( $source['post__in'] ) ? array_intersect( $pinned, self::ids( $source['post__in'] ) ) : $pinned;
			} elseif ( $sticky === 'exclude' ) {
				$exclude = array_merge( $exclude, $pinned );
			}
		}
		$owner = $GLOBALS['siteorigin_panels_current_post'] ?? 0;
		if ( $excludeOwner && apply_filters( 'siteorigin_panels_postloop_exclude_current_post', true, $instance ) && is_numeric( $owner ) && $owner > 0 ) {
			$exclude[] = (int) $owner;
		}
		if ( $exclude ) {
			$query['post__not_in'] = array_values( array_unique( $exclude ) );
		}
		if ( isset( $query['post__in'] ) ) {
			// An empty include list makes WP_Query return all posts.
			$query['post__in'] = array_values( array_diff( $query['post__in'], $exclude ) ) ?: array( 0 );
		}
		$query['paged'] = self::page( $instance, $pagination );
		unset( $query['sticky'], $query['tax_query_relation'], $query['additional'] );
		$query = apply_filters( 'siteorigin_panels_postloop_query_args', $query, $instance );
		return (array) apply_filters( 'siteorigin_panels_post_loop_query_args', $query, $instance );
	}

	/** Core treats an offset as absolute, even on the second and later pages. */
	public static function run( array $query ): \WP_Query {
		$offset = max( 0, (int) ( $query['offset'] ?? 0 ) );
		$limit  = (int) ( $query['posts_limit'] ?? 0 );
		if ( $limit < 1 && ! $offset ) {
			unset( $query['offset'] );
			return new \WP_Query( $query );
		}
		$page    = max( 1, (int) ( $query['paged'] ?? 1 ) );
		$perPage = (int) ( $query['posts_per_page'] ?? get_option( 'posts_per_page' ) );
		$from    = max( 0, $perPage ) * ( $page - 1 );
		if ( $limit > 0 && $from >= $limit ) {
			$empty = new \WP_Query();
			$empty->parse_query( $query );
			$empty->posts = array();
			return $empty;
		}
		if ( $perPage < 1 && $limit > 0 ) {
			$query['posts_per_page'] = $limit;
		}
		$query['offset'] = $offset + $from;
		$loop            = new \WP_Query( $query );
		$total           = max( 0, (int) $loop->found_posts - $offset );
		if ( $limit > 0 ) {
			$total            = min( $total, $limit );
			$loop->posts      = array_slice( (array) $loop->posts, 0, $limit - $from );
			$loop->post_count = count( $loop->posts );
		}
		$loop->found_posts   = $total;
		$loop->max_num_pages = $perPage > 0 ? (int) ceil( $total / $perPage ) : (int) ( $total > 0 );
		return $loop;
	}
}
