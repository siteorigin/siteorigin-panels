<?php
namespace SiteOrigin\Panels;

/** Keep a theme's featured video selection separate from the URLs in Layout settings. */
final class ThemeVideo {
	public static function register() {
		$name   = get_template();
		$prefix = str_replace( '-', '_', $name );
		if ( ! Unwind::theme() || ! function_exists( $prefix . '_get_video' ) || ! function_exists( $prefix . '_filter_video' ) ) {
			return;
		}
		add_filter( 'content_pagination', array( self::class, 'pages' ), 22, 2 );
		if ( 'siteorigin-unwind' === $name ) {
			add_filter( 'siteorigin_widgets_instance_sow-video', array( self::class, 'lead' ), PHP_INT_MAX );
		} elseif ( 'vantage' === $name ) {
			add_filter( 'the_content', array( self::class, 'vantage' ), PHP_INT_MIN );
		}
	}

	/** Vantage passes null when there is no standalone embed. Only recover
	 * that main-loop article. An intentionally empty string stays empty. */
	public static function vantage( $body ) {
		$post = $GLOBALS['post'] ?? null;
		if ( null !== $body || ! self::applies( $post ) || 'vantage' !== get_template() ||
			! is_singular( 'post' ) || ! is_main_query() || ! in_the_loop() || get_queried_object_id() !== $post->ID ||
			! DocumentAccess::visible( $post ) || ! IndexPatterns::hasLayout( $post->post_content ) ) {
			return $body;
		}
		return get_the_content();
	}

	private static function applies( $post ): bool {
		return $post instanceof \WP_Post && 'post' === $post->post_type && ! is_admin() && ! is_feed() &&
			! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! doing_filter( 'get_the_excerpt' ) &&
			Unwind::theme() && 'video' === get_post_format( $post );
	}

	/**
	 * The theme inspects the unrendered page and removes every occurrence of
	 * a selected URL. Protect the JSON and readable copy independently. Leave
	 * native markup, including a matching address, for the theme to process.
	 */
	public static function pages( $pages, $post ) {
		if ( ! is_array( $pages ) || ! $post instanceof \WP_Post || false === stripos( $post->post_content, 'http' ) || ! self::applies( $post ) ) {
			return $pages;
		}
		$single = count( $pages ) === 1 && reset( $pages ) === $post->post_content;
		if ( $single && Portable::recognizes( $post->post_content ) && Sources::classic( $post->ID ) ) {
			$pages[ key( $pages ) ] = DocumentAccess::visible( $post ) ? self::addresses( $post->post_content ) : '';
			return $pages;
		}
		if ( ! Sources::hasLayout( $post ) ) {
			return $pages;
		}
		if ( ! DocumentAccess::visible( $post ) ) {
			return array_fill_keys( array_keys( $pages ), '' );
		}
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( Editor::BLOCK );
		if ( ! $type || array( Blocks::single(), 'render_layout_block' ) !== $type->render_callback || false === has_filter( 'the_content', 'do_blocks' ) ) {
			return $pages;
		}
		foreach ( $pages as $index => $body ) {
			if ( is_string( $body ) && false !== stripos( $body, 'http' ) && Sources::hasLayout( $body ) ) {
				$pages[ $index ] = self::protect( $body );
			}
		}
		return $pages;
	}

	public static function addresses( string $copy ): string {
		return preg_replace( '~(https?):/(?=/)~i', '$1:&#x2F;', $copy );
	}

	private static function protect( string $body ): string {
		return self::settings( BlockSpans::previewCopies( $body, 'http', array( self::class, 'addresses' ) ) );
	}

	/** Skip unchanged historical comments when editing another section.
	 * Explicit refreshes supply no previous body and update all Layouts. */
	public static function settings( string $body, string $before = '' ): string {
		if ( $body === $before || false === stripos( $body, 'http' ) ) {
			return $body;
		}
		$preserved = array();
		if ( false !== stripos( $before, 'http' ) ) {
			foreach ( BlockSpans::attributes( $before ) as $span ) {
				$preserved[ $span[1] ] = ( $preserved[ $span[1] ] ?? 0 ) + 1;
			}
		}
		$out    = '';
		$offset = 0;
		foreach ( BlockSpans::attributes( $body ) as $range ) {
			list( $at, $json ) = $range;
			if ( ! empty( $preserved[ $json ] ) ) {
				--$preserved[ $json ];
				continue;
			}
			if ( false === stripos( $json, 'http' ) ) {
				continue;
			}
			$masked = preg_replace( '~(https?):(?=//)~i', '$1\u003a', $json );
			if ( $masked !== $json && is_object( json_decode( $json ) ) ) {
				$out   .= substr( $body, $offset, $at - $offset ) . $masked;
				$offset = $at + strlen( $json );
			}
		}
		return $offset ? $out . substr( $body, $offset ) : $body;
	}

	/** Unwind calls the first row's Video widget directly, outside the renderer. */
	public static function lead( $instance ) {
		$info = is_array( $instance ) ? Layout::info( $instance ) : array();
		$post = $GLOBALS['post'] ?? null;
		if ( 'SiteOrigin_Widget_Video_Widget' !== ( $info['class'] ?? null ) || ! empty( $info['grid'] ) ||
			doing_filter( 'the_content' ) || ! self::applies( $post ) || ! function_exists( 'siteorigin_unwind_panels_get_panels_data' ) ) {
			return $instance;
		}
		$layout = siteorigin_unwind_panels_get_panels_data();
		if ( ! is_array( $layout ) || empty( $layout['widgets'] ) || ! is_array( $layout['widgets'] ) ) {
			return $instance;
		}
		foreach ( $layout['widgets'] as $key => $widget ) {
			if ( ! is_array( $widget ) || Layout::info( $widget ) !== $info ) {
				continue;
			}
			if ( ! DocumentAccess::visible( $post ) || ! self::visible( $layout, $key, $post->ID ) ) {
				return array(
					'host_type' => 'self',
					'video'     => array( 'self_sources' => array() ),
				);
			}
			break;
		}
		return $instance;
	}

	private static function visible( array $layout, $key, int $id ): bool {
		unset( $layout['blocks'] );
		$data = Layout::forDisplay( $layout );
		if ( ! is_array( $data['widgets'][ $key ] ?? null ) ) {
			return false;
		}
		$info   = Layout::info( $data['widgets'][ $key ] );
		$column = $info['cell'] ?? 0;
		if ( ! is_int( $column ) && ! is_string( $column ) ) {
			return false;
		}
		$row  = Layout::tree( $data )[0] ?? null;
		$cell = $row['cells'][ $column ] ?? null;
		if ( ! $cell ) {
			return false;
		}
		$allowed = Audience::provider() && ! Seo::indexing();
		if ( ! $allowed && ( Audience::conditional( $row['style'] ) || Audience::conditional( $info['style'] ?? null ) ) ) {
			return false;
		}
		if ( Audience::conditional( $cell['style'] ) && ( ! $allowed || ! apply_filters( 'siteorigin_premium_block_visible', true, $cell['style'], array() ) ) ) {
			return false;
		}
		foreach ( $cell['widgets'] as $index => $entry ) {
			$source = $entry['panels_info']['widget_index'] ?? null;
			if ( $source === $key ) {
				return apply_filters( 'siteorigin_panels_output_row', true, $row, 0, $data, $id ) &&
					apply_filters( 'siteorigin_panels_output_widget', true, $entry, 0, $column, $index, $data, $id );
			}
		}
		return false;
	}
}
