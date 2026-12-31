<?php
namespace SiteOrigin\Panels;

/**
 * Sharing a document through a theme, loop or block bypasses the normal
 * template redirect. Resolve the source document before running its widgets.
 */
final class DocumentAccess {
	const EMPTY_EXCERPT = '<!-- siteorigin-panels-withheld -->';

	private static $removed = array();

	/** Preserve ownership while core deletes the layout metadata. A theme
	 * may still have the query result when it renders its loop or header. */
	public static function deleting( $id, $post = null ) {
		if ( $post instanceof \WP_Post && $id > 0 && 'revision' !== $post->post_type &&
			( metadata_exists( 'post', $id, 'panels_data' ) || IndexPatterns::hasLayout( $post->post_content ) ) ) {
			self::$removed[ get_current_blog_id() ][ $id ] = true;
		}
	}

	/** Restrict the early WordPress filters to pages that include our content.
	 * A theme can pass an earlier WP_Post, or request a different loop's post. */
	private static function withheld( $post ): bool {
		if ( ! $post instanceof \WP_Post || $post->ID <= 0 ) {
			return false;
		}
		$current = get_post( $post->ID );
		if ( ! $current ) {
			return isset( self::$removed[ get_current_blog_id() ][ $post->ID ] );
		}
		if ( ( $current->post_status === 'publish' && $current->post_password === '' && ! metadata_exists( 'post', $post->ID, 'siteorigin_premium_meta' ) ) ||
			self::visible( $current ) ) {
			return false;
		}
		return metadata_exists( 'post', $post->ID, 'panels_data' ) ||
			Sources::hasLayout( $post->post_content ) || IndexPatterns::layouts( $post->post_content ) !== null;
	}

	/** Check before do_blocks, shortcodes and the theme's optional content replacement. */
	public static function beforeBlocks( $body ) {
		$post = $GLOBALS['post'] ?? null;
		if ( ! is_string( $body ) || $body === '' || ! $post instanceof \WP_Post ) {
			return $body;
		}
		$filters = $GLOBALS['wp_current_filter'] ?? array();
		if ( 'the_content' === current_filter() && 'get_the_excerpt' === ( $filters[ count( $filters ) - 2 ] ?? null ) ) {
			// Core may be trimming a different post. Its source is checked by
			// beforeExcerpt. Nested calls still need their own access checks.
			return $body;
		}
		if ( $post->post_password !== '' && $body !== $post->post_content && post_password_required( $post ) ) {
			// WordPress and themes can provide a password prompt instead of the body.
			return $body;
		}
		if ( self::withheld( $post ) ) {
			return '';
		}
		// REST and themes may filter raw post_content without going through
		// get_the_content and its pagination filters first.
		if ( false !== stripos( $body, '[toggle_visibility' ) && ! shortcode_exists( 'toggle_visibility' ) && Sources::owns( $post ) ) {
			return VisibilityShortcodes::read( $body, false );
		}
		return $body;
	}

	/** Core treats an empty string as a request to render the source again.
	 * Keep the fallback out of wp_trim_excerpt until its turn has passed. */
	public static function beforeExcerpt( $text, $post = null ) {
		if ( ! self::withheld( $post ) ) {
			if ( ! is_string( $text ) || '' === $text ) {
				return $text;
			}
			$blocks = Audience::mayHaveRule( $text ) && Sources::hasBlocks( $text );
			if ( ( ! $blocks && false === stripos( $text, '[toggle_visibility' ) ) || ! Sources::owns( $post ) ) {
				return $text;
			}
			$public = $blocks ? Audience::manual( $text ) : VisibilityShortcodes::read( $text, true );
			if ( trim( $public ) !== '' ) {
				return $public;
			}
		}
		return false !== has_filter( 'get_the_excerpt', 'wp_trim_excerpt' ) ? self::EMPTY_EXCERPT : '';
	}

	/** A layout with no public text must not fall back to a pre-upgrade copy. */
	public static function fallbackExcerpt( $text, $post = null ) {
		if ( ! $post instanceof \WP_Post ) {
			return $text;
		}
		if ( is_string( $text ) && trim( $text ) === '' && $post->ID > 0 && false !== has_filter( 'get_the_excerpt', 'wp_trim_excerpt' ) ) {
			$classic = Sources::classic( $post->ID );
			if ( $classic && Audience::contains( $classic ) ) {
				return self::EMPTY_EXCERPT;
			}
			return self::legacyExcerpt( $text, $post );
		}
		return $text;
	}

	/** Core flattens Groups before rendering individual excerpt blocks. Remove
	 * denied ranges from the read copy before flattening or choosing a page. */
	public static function excerptPages( $pages, $post = null ) {
		if ( ! $post instanceof \WP_Post || ! is_array( $pages ) || ! $pages ) {
			return $pages;
		}
		$body = $post->post_content;
		if ( count( $pages ) === 1 && ! Audience::mayHaveRule( $body ) &&
			false === stripos( $body, '[toggle_visibility' ) ) {
			return $pages;
		}
		if ( ! Sources::hasLayout( $body ) && ! metadata_exists( 'post', $post->ID, 'panels_data' ) && null === IndexPatterns::layouts( $body ) ) {
			return $pages;
		}
		return Audience::pages( $pages );
	}

	/** The original visibility add-on looks up the current loop post even
	 * when WordPress asked for a different post's automatic excerpt. */
	private static function legacyExcerpt( $text, \WP_Post $post ) {
		$host  = $GLOBALS['post'] ?? null;
		$class = 'SiteOrigin_Premium_Plugin_Toggle_Visibility_Metabox';
		if ( $text !== '' || ! $host instanceof \WP_Post || $host->ID === $post->ID ||
			function_exists( 'siteorigin_premium_document_restricted' ) || ! class_exists( $class, false ) ||
			! is_callable( array( $class, 'single' ) ) || false === has_filter( 'get_the_excerpt', 'wp_trim_excerpt' ) ||
			! self::withheld( $host ) || ! self::visible( $post ) ) {
			return $text;
		}
		$active = $class::single();
		if ( false === has_filter( 'the_content', array( $active, 'content_visibility' ) ) ) {
			return $text;
		}
		$summary = Excerpts::native( $post );
		return $summary === '' ? self::EMPTY_EXCERPT : $summary;
	}

	public static function afterExcerpt( $text, $post = null ) {
		return $text === self::EMPTY_EXCERPT || self::withheld( $post ) ? '' : $text;
	}

	/** Password cookies can authorize an ordinary request, never a shared index. */
	public static function visible( \WP_Post $post, bool $shared = false ): bool {
		$shared = $shared || Seo::indexing() || doing_action( 'wpseo_head' );
		// A WP_Post from a theme can predate a visibility change. Keep stricter
		// restrictions on previews, including virtual posts with no stored row.
		$current = $post->ID > 0 ? get_post( $post->ID ) : null;
		if ( ! $current && isset( self::$removed[ get_current_blog_id() ][ $post->ID ] ) ) {
			return false;
		}
		if ( $current && ( $current->post_status !== $post->post_status || $current->post_password !== $post->post_password ||
			$current->post_type !== $post->post_type ) && ! self::readable( $current, $shared ) ) {
			return false;
		}
		return self::readable( $post, $shared );
	}

	private static function readable( \WP_Post $post, bool $shared ): bool {
		$status = get_post_status_object( get_post_status( $post ) );
		if ( ( ! $status || ! $status->public ) && ( $shared || ! current_user_can( 'read_post', $post->ID ) ) ) {
			return false;
		}
		if ( $post->post_password === '0' || ( $shared && $post->post_password !== '' ) || post_password_required( $post ) ) {
			return false;
		}
		if ( ! Audience::document( (int) $post->ID ) ) {
			return true;
		}
		if ( $shared ) {
			return false;
		}
		// A block grant is specific to a block. Only the document provider
		// knows whether this visitor may see the page that contains it.
		if ( false !== has_filter( 'siteorigin_premium_document_visible' ) ) {
			return (bool) apply_filters( 'siteorigin_premium_document_visible', true, $post );
		}
		return self::legacy( $post );
	}

	/** A numeric layout ID may also be a temporary ID supplied by a theme. */
	public static function layout( int $id, bool $shared = false ): bool {
		$post = $id > 0 ? get_post( $id ) : null;
		return ! $post || self::visible( $post, $shared );
	}

	/**
	 * The original Premium provider reads the active loop post. Isolate its
	 * per-post state from a surrounding loop and leave the live instance alone.
	 */
	private static function legacy( \WP_Post $post ): bool {
		$class = 'SiteOrigin_Premium_Plugin_Toggle_Visibility_Metabox';
		if ( function_exists( 'siteorigin_premium_document_restricted' ) || ! class_exists( $class, false ) || ! is_callable( array( $class, 'single' ) ) ) {
			return false;
		}
		$active = $class::single();
		if ( false === has_filter( 'the_content', array( $active, 'content_visibility' ) ) ||
			! is_callable( array( $active, 'load_meta' ) ) || ! is_callable( array( $active, 'maybe_hide_context' ) ) ) {
			return false;
		}
		$previous = $GLOBALS['post'] ?? null;
		try {
			$GLOBALS['post'] = $post;
			$provider        = clone $active;
			$provider->load_meta();
			$rule = $provider->premiumMeta ?? null;
			if ( ! is_array( $rule ) || ! in_array( $rule['target'] ?? null, array( 'page', 'content' ), true ) ||
				! in_array( $rule['action'] ?? null, array( 'show', 'disabled', 'disable_logged_in', 'disable_logged_out' ), true ) ) {
				return false;
			}
			if ( ! self::recognized( $rule ) ) {
				return false;
			}
			return false === $provider->maybe_hide_context( $rule['target'] );
		} finally {
			$GLOBALS['post'] = $previous;
		}
	}

	/** An old provider can grant access only for rules it could represent.
	 * Missing dates and partial imports must not turn into a public layout. */
	private static function recognized( array $rule ): bool {
		$advanced = $rule['advanced'] ?? array();
		if ( ! is_array( $advanced ) ) {
			return false;
		}
		$schedule = $advanced['scheduling'] ?? array();
		if ( ! is_array( $schedule ) ) {
			return false;
		}
		$login = in_array( $rule['action'], array( 'disable_logged_in', 'disable_logged_out' ), true );
		$dates = array_filter( array( $schedule['toggle_date_from'] ?? '', $schedule['toggle_date_to'] ?? '' ) );
		if ( count( $dates ) === 2 ) {
			foreach ( $dates as $date ) {
				if ( ! is_string( $date ) || strpos( $date, "\0" ) !== false ) {
					return false;
				}
				// Validate the same combined input the old provider will use.
				// Its picker could include the day of the week, e.g. Sat Mar 5 2005.
				$parsed = date_parse( $date . ' 00:00' );
				unset( $parsed['relative']['weekday'] );
				if ( $parsed['error_count'] || $parsed['warning_count'] || ! $parsed['year'] || ! $parsed['month'] || ! $parsed['day'] ||
					! empty( $parsed['is_localtime'] ) || array_filter( $parsed['relative'] ?? array() ) ) {
					return false;
				}
			}
			foreach ( array( 'toggle_time_from', 'toggle_time_to' ) as $key ) {
				if ( ! empty( $schedule[ $key ] ) && ( ! is_string( $schedule[ $key ] ) || strpos( $schedule[ $key ], "\0" ) !== false || false === strtotime( $schedule[ $key ] ) ) ) {
					return false;
				}
			}
		} elseif ( $dates && ! $login ) {
			return false;
		}
		if ( $login ) {
			return true;
		}
		if ( $rule['action'] === 'show' && empty( $advanced['user_roles'] ) ) {
			return count( $dates ) === 2;
		}
		return self::originalForm( $rule, $advanced );
	}

	/** Premium 1 saved a single role as a string or several as a flat list.
	 * Its reader used a different format. Match the historical decision for
	 * a complete original record, never a revised or ambiguous selection. */
	private static function originalForm( array $rule, array $advanced ): bool {
		$values = $advanced['user_roles'] ?? '';
		if ( ! is_string( $values ) && ! is_array( $values ) && false !== $values ) {
			return false;
		}
		if ( is_array( $values ) ) {
			foreach ( $values as $index => $role ) {
				if ( ! is_int( $index ) || ! is_string( $role ) || trim( $role ) === '' ) {
					return false;
				}
			}
		}
		if ( array_key_exists( 'siteorigin_role_policy', $rule ) ) {
			return $rule['siteorigin_role_policy'] === 'original';
		}
		$copied = $rule['content'] ?? null;
		return array_key_exists( 'user_roles', $advanced ) && isset( $advanced['scheduling'] ) && array_key_exists( 'redirect', $rule ) &&
			is_array( $copied ) && ! array_diff( array( 'content_type', 'message_tinymce', 'message_builder' ), array_keys( $copied ) );
	}
}
