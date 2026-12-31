<?php
namespace SiteOrigin\Panels;

/** Use authored text for search results. Reading an excerpt must never run live widgets. */
final class Excerpts {
	private static $reading = array();

	private static function leading( array $blocks, int $depth = 0 ) {
		if ( $depth >= Layout::MAX_DEPTH ) {
			return null;
		}
		foreach ( $blocks as $item ) {
			if ( Audience::blockRestricted( $item['attrs'] ?? null ) ) {
				continue;
			}
			$name = $item['blockName'] ?? null;
			if ( ! $name && ! empty( $item['innerBlocks'] ) ) {
				return self::leading( $item['innerBlocks'], $depth + 1 );
			}
			if ( ! $name && trim( $item['innerHTML'] ?? '' ) === '' ) {
				continue;
			}
			if ( $name === Editor::BLOCK ) {
				return Layout::decode( $item['attrs']['panelsData'] ?? null );
			}
			if ( in_array( $name, array( 'core/group', 'core/column', 'core/columns' ), true ) ) {
				return self::leading( $item['innerBlocks'] ?? array(), $depth + 1 );
			}
			// A paragraph or other leading content belongs to the native excerpt.
			break;
		}
		return null;
	}

	public static function forPost( $text, $post ) {
		if ( $text !== '' || ! $post instanceof \WP_Post || ! $post->ID || isset( self::$reading[ $post->ID ] ) ||
			$post->post_password !== '' || post_password_required( $post ) || $post->post_excerpt !== '' || Audience::document( $post->ID ) ) {
			return $text;
		}
		self::$reading[ $post->ID ] = true;
		try {
			$doc = Layout::decode( PostPreview::layout( $post->ID ) );
			if ( ! $doc ) {
				$doc = self::leading( IndexPatterns::layouts( $post->post_content ) ?? array() );
			}
			$doc = Layout::validate( $doc, true );
			if ( ! $doc || empty( $doc['widgets'] ) ) {
				return $text;
			}
			$doc     = Audience::publicLayout( $doc );
			$classes = apply_filters(
				'siteorigin_panels_excerpt_widgets',
				array( 'SiteOrigin_Widget_Editor_Widget', 'WP_Widget_Text', 'WP_Widget_Black_Studio_TinyMCE' ),
				$post
			);
			if ( ! is_array( $classes ) || ! $classes ) {
				return $text;
			}
			$rows  = array_slice( $doc['grids'], 0, 2, true );
			$parts = array();
			foreach ( $doc['widgets'] as $widget ) {
				$info  = Layout::info( $widget );
				$class = Layout::widgetClass( $info['class'] );
				if ( ! isset( $rows[ $info['grid'] ] ) || ( ! in_array( $class, $classes, true ) && ! in_array( Widgets::displayClass( $class ), $classes, true ) ) ||
					! is_string( $widget['text'] ?? null ) || $widget['text'] === '' ) {
					continue;
				}
				// Find the cut while the marker is still present. A conditional
				// range that continues past it is private up to the end of main.
				$copy    = Audience::markup( WidgetShortcode::withoutSettings( $widget['text'] ) );
				$part    = get_extended( $copy );
				$parts[] = Audience::text( $part['main'] );
				if ( $part['extended'] !== '' || $part['more_text'] !== '' || strpos( $copy, '<!--more-->' ) !== false ) {
					break;
				}
			}
			if ( ! $parts && trim( $post->post_content ) === '' ) {
				// Very old pages could have no mirror. Match the core fallback for registered
				// widgets without running a query, sending a form or executing a shortcode.
				foreach ( $doc['widgets'] as $widget ) {
					$class = Layout::widgetClass( Layout::info( $widget )['class'] );
					if ( Widgets::registered( $class ) ) {
						$parts[] = Portable::widget( $class, Widgets::values( $widget ) );
					}
				}
			}
			if ( ! $parts ) {
				return $text;
			}
			return self::summary( strip_shortcodes( implode( ' ', $parts ) ) );
		} finally {
			unset( self::$reading[ $post->ID ] );
		}
	}

	/** Prepare an independent post for the original visibility add-on.
	 * WordPress runs wp_trim_excerpt and its third-party formatters once at 10. */
	public static function native( \WP_Post $post ): string {
		if ( isset( self::$reading[ $post->ID ] ) ) {
			return '';
		}
		self::$reading[ $post->ID ] = true;
		try {
			$body = excerpt_remove_blocks( strip_shortcodes( get_the_content( '', false, $post ) ) );
			return self::summary( function_exists( 'excerpt_remove_footnotes' ) ? excerpt_remove_footnotes( $body ) : $body );
		} finally {
			unset( self::$reading[ $post->ID ] );
		}
	}

	private static function summary( string $html ): string {
		$plain = preg_replace( '~</?(?:p|div|li|h[1-6]|br|section|article|blockquote|td|th)\b[^>]*>~i', ' ', $html );
		$limit = max( 0, (int) apply_filters( 'excerpt_length', 55 ) );
		$tail  = apply_filters( 'excerpt_more', ' [&hellip;]' );
		return wp_trim_words( str_replace( ']]>', ']]&gt;', $plain ), $limit, $tail );
	}

	/** A classic builder stores the More marker inside a widget, out of core's reach. */
	public static function more( string $html, \WP_Post $post ): string {
		if ( strpos( $html, '<!--more' ) === false || ! preg_match( '/<!--more.*?-->/', $html ) ) {
			return $html;
		}
		$anchor = 'more-' . $post->ID;
		if ( is_singular() ) {
			return preg_replace( '/<!--more.*?-->/', '<span id="' . esc_attr( $anchor ) . '"></span>', $html, 1 );
		}
		$part  = get_extended( $html );
		$label = trim( wp_strip_all_tags( $part['more_text'] ) );
		if ( $label === '' ) {
			$label = __( 'Read More', 'siteorigin-panels' );
		}
		$url  = get_permalink( $post ) . '#' . $anchor;
		$link = ' <a class="more-link" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		return force_balance_tags( $part['main'] ) . '<p>' . apply_filters( 'the_content_more_link', $link, $label ) . '</p>';
	}
}
