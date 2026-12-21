<?php
namespace SiteOrigin\Panels;

/**
 * Report what is already stored in post_content. Never render a widget or
 * resolve a shortcode to predict what a visitor might see when plugins stop.
 */
final class CopyReview {
	const BATCH = 20;

	/** Count actual, independently saved widget blocks, including those in Groups. */
	public static function bundleBlocks( array $blocks, int $depth = 0 ): int {
		if ( $depth > 128 ) {
			return 0;
		}
		$count = 0;
		foreach ( $blocks as $block ) {
			$name = $block['blockName'] ?? '';
			if ( strpos( $name, 'sowb/' ) === 0 ) {
				++$count;
			} elseif ( $name !== Editor::BLOCK && ! empty( $block['innerBlocks'] ) ) {
				$count += self::bundleBlocks( $block['innerBlocks'], $depth + 1 );
			}
		}
		return $count;
	}

	public static function bundleNotice( int $count ): string {
		/* translators: %d is the number of separate Widgets Bundle blocks in this document. */
		return sprintf( _n( 'This page also has %d separate Widgets Bundle block. Check its saved copy in Widgets Bundle.', 'This page also has %d separate Widgets Bundle blocks. Check their saved copies in Widgets Bundle.', $count, 'siteorigin-panels' ), $count );
	}

	/** Limit work and memory per request. The cursor advances past skipped IDs. */
	public static function batch( int $after = 0, int $limit = self::BATCH ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'so_copies_denied', __( 'Only site administrators can check saved copies across the site.', 'siteorigin-panels' ) );
		}
		if ( $after < 0 || $limit < 1 || $limit > 100 ) {
			return new \WP_Error( 'so_copies_range', __( 'Use a nonnegative starting ID and a batch size from 1 to 100.', 'siteorigin-panels' ) );
		}

		global $wpdb;
		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.* FROM {$wpdb->posts} p WHERE p.ID > %d
				AND p.post_status NOT IN ('trash','auto-draft')
				AND p.post_type NOT IN ('revision','attachment','customize_changeset','oembed_cache')
				AND (p.post_content LIKE %s OR EXISTS
				(SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s))
				ORDER BY p.ID LIMIT %d",
				$after,
				'%' . $wpdb->esc_like( 'wp:' . Editor::BLOCK ) . '%',
				'panels_data',
				$limit + 1
			)
		);
		if ( $wpdb->last_error || ! is_array( $posts ) ) {
			return new \WP_Error( 'so_copies_query', __( 'The saved copies could not be read. Try again.', 'siteorigin-panels' ) );
		}
		$next = 0;
		if ( count( $posts ) > $limit ) {
			array_pop( $posts );
			$next = (int) end( $posts )->ID;
		}
		update_post_caches( $posts, 'any', false, true );
		$items = array();
		foreach ( $posts as $post ) {
			if ( ! post_type_exists( $post->post_type ) || ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}
			$item = self::inspect( get_post( $post->ID ) );
			if ( $item ) {
				$items[] = $item;
			}
		}
		return array(
			'items'      => $items,
			'next_after' => $next,
		);
	}

	/** Source and copy state are independent on mixed and recovered pages. */
	private static function inspect( \WP_Post $post ): array {
		$id      = (int) $post->ID;
		$content = $post->post_content;
		$classic = get_post_meta( $id, 'panels_data', true );
		$flags   = array(
			'invalid'     => 0,
			'media'       => 0,
			'missing'     => 0,
			'other'       => 0,
			'conditional' => 0,
			'present'     => 0,
			'empty'       => 0,
		);
		$hidden  = Audience::document( $id );
		if ( $classic !== '' && ! Sources::secondary( $post, $classic ) ) {
			$source = 'builder';
			self::classify( $flags, $classic, $content, $hidden );
		} else {
			$blocks = parse_blocks( $content );
			$roots  = 0;
			$single = false;
			foreach ( $blocks as $block ) {
				if ( ! empty( $block['blockName'] ) || trim( $block['innerHTML'] ?? '' ) !== '' ) {
					++$roots;
					$single = ( $block['blockName'] ?? '' ) === Editor::BLOCK;
				}
			}
			self::walk( $blocks, $flags, $hidden );
			$source = $classic !== '' ? 'secondary' : ( $single && $roots === 1 ? 'block' : 'mixed' );
		}
		$issues = array_keys( array_filter( $flags ) );
		if ( ! $issues && $source !== 'secondary' ) {
			return array();
		}
		return array(
			'id'               => $id,
			'type'             => $post->post_type,
			'source'           => $source,
			'status'           => $issues[0] ?? 'archived',
			'layouts'          => array_sum( $flags ),
			'missing'          => $flags['missing'],
			'restricted_media' => $flags['media'],
			'conditional'      => $flags['conditional'],
			'bundle_blocks'    => isset( $blocks ) && strpos( $content, 'wp:sowb/' ) !== false ? self::bundleBlocks( $blocks ) : 0,
		);
	}

	private static function walk( array $blocks, array &$flags, bool $hidden, int $depth = 0 ) {
		if ( $depth > 128 ) {
			++$flags['invalid'];
			return;
		}
		foreach ( $blocks as $block ) {
			$attrs      = (array) ( $block['attrs'] ?? array() );
			$restricted = $hidden || Audience::conditional( $attrs['siteoriginPremium'] ?? null );
			if ( ( $block['blockName'] ?? '' ) !== Editor::BLOCK ) {
				if ( ! empty( $block['innerBlocks'] ) ) {
					self::walk( $block['innerBlocks'], $flags, $restricted, $depth + 1 );
				}
				continue;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				++$flags['invalid'];
				continue;
			}
			$html = trim( $block['innerHTML'] ?? '' );
			self::classify( $flags, $attrs['panelsData'] ?? null, $html, $restricted, $html === ( $attrs['contentPreview'] ?? '' ) );
		}
	}

	private static function classify( array &$flags, $value, string $html, bool $hidden, bool $matches = true ) {
		$layout = Layout::complete( Layout::decode( $value ) );
		$html   = trim( $html );
		if ( ! $layout ) {
			++$flags['invalid'];
		} elseif ( MediaReview::stale( $layout, $html ) ) {
			++$flags['media'];
		} elseif ( $hidden || Audience::contains( $layout ) ) {
			// An empty or partial copy can be intentional for this layout.
			++$flags['conditional'];
		} elseif ( ! $layout['widgets'] && $html === '' ) {
			++$flags['empty'];
		} elseif ( $html === '' || ( trim( wp_strip_all_tags( $html ) ) === '' && ! preg_match( '/<(?:img|video|audio|svg|picture|hr)\b/i', $html ) ) ) {
			++$flags['missing'];
		} elseif ( ! $matches || ! Portable::recognizes( $html ) ) {
			++$flags['other'];
		} else {
			++$flags['present'];
		}
	}
}
