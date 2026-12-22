<?php
namespace SiteOrigin\Panels;

/**
 * Sharing a document through a theme, loop or block bypasses the normal
 * template redirect. Resolve the source document before running its widgets.
 */
final class DocumentAccess {
	const EMPTY_EXCERPT = '<!-- siteorigin-panels-withheld -->';

	/** Restrict the early WordPress filters to pages that include our content.
	 * A theme can pass an earlier WP_Post, or request a different loop's post. */
	private static function withheld( $post ): bool {
		if ( ! $post instanceof \WP_Post || $post->ID <= 0 ) {
			return false;
		}
		$current = get_post( $post->ID );
		if ( ! $current || ( $current->post_status === 'publish' && $current->post_password === '' && ! metadata_exists( 'post', $post->ID, 'siteorigin_premium_meta' ) ) ||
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
		return self::withheld( $post ) ? '' : $body;
	}

	/** Core treats an empty string as a request to render the source again.
	 * Keep the fallback out of wp_trim_excerpt until its turn has passed. */
	public static function beforeExcerpt( $text, $post = null ) {
		if ( ! self::withheld( $post ) ) {
			return $text;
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
		if ( false === has_filter( 'the_content', array( $active, 'content_visibility' ) ) || ! isset( $active->premiumMeta ) ) {
			return $text;
		}
		$meta = $active->premiumMeta;
		try {
			$GLOBALS['post'] = $post;
			$summary         = wp_trim_excerpt( '', $post );
			return $summary === '' ? self::EMPTY_EXCERPT : $summary;
		} finally {
			$GLOBALS['post']     = $host;
			$active->premiumMeta = $meta;
		}
	}

	public static function afterExcerpt( $text, $post = null ) {
		return $text === self::EMPTY_EXCERPT || self::withheld( $post ) ? '' : $text;
	}

	/** Password cookies can authorize an ordinary request, never a shared index. */
	public static function visible( \WP_Post $post, bool $shared = false ): bool {
		$shared = $shared || Seo::indexing() || doing_action( 'wpseo_head' );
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
			$advanced = $rule['advanced'] ?? array();
			if ( ! is_array( $advanced ) || ! is_array( $advanced['scheduling'] ?? array() ) || ! is_array( $advanced['user_roles'] ?? array() ) ) {
				return false;
			}
			return false === $provider->maybe_hide_context( $rule['target'] );
		} finally {
			$GLOBALS['post'] = $previous;
		}
	}
}
