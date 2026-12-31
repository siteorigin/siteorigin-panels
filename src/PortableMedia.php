<?php
namespace SiteOrigin\Panels;

/** Save the authored media without executing shortcodes, embeds or player scripts. */
final class PortableMedia {
	public static function render( string $class, array $data ): string {
		$values = array_filter( $data, 'is_scalar' );
		if ( $class === 'WP_Widget_Media_Gallery' ) {
			return self::gallery( $data['ids'] ?? array(), $values );
		}
		$id         = self::number( $values['attachment_id'] ?? 0 );
		$attachment = $id ? get_post( $id ) : null;
		if ( $attachment && ! self::visible( $attachment ) ) {
			return '';
		}
		if ( $class === 'WP_Widget_Media_Image' ) {
			return self::image( $attachment, $values );
		}
		return self::player( $class === 'WP_Widget_Media_Audio' ? 'audio' : 'video', $attachment, $values );
	}

	private static function number( $value ): int {
		return Layout::positiveInt( $value, true );
	}

	/** An orphaned ID may have an authored external fallback. A known
	 * restricted attachment must be omitted together with its cached URL. */
	public static function restricted( $id ): bool {
		$id   = MediaCache::id( $id );
		$file = $id ? get_post( $id ) : null;
		return $file && ! self::visible( $file );
	}

	/** A URL cached by the widget must not bypass the attachment's current visibility. */
	private static function visible( \WP_Post $media ): bool {
		if ( $media->post_type !== 'attachment' || ! in_array( $media->post_status, array( 'inherit', 'publish' ), true ) ||
			$media->post_password !== '' || Audience::document( $media->ID ) ) {
			return false;
		}
		$parent = $media->post_parent ? get_post( $media->post_parent ) : null;
		return ! $parent || ( is_post_publicly_viewable( $parent ) && $parent->post_password === '' && ! Audience::document( $parent->ID ) );
	}

	/**
	 * A Text widget can contain the classic editor's gallery on its own line.
	 * Build a static selection without calling a shortcode handler, resolving
	 * a query against the current post, or interpreting examples inside code.
	 */
	public static function textGalleries( string $html ): string {
		global $shortcode_tags, $wp_filter;
		$handler = $shortcode_tags['gallery'] ?? '';
		if ( false === strpos( $html, '[gallery' ) || ! in_array( $handler, array( 'gallery_shortcode', 'em_event_gallery_override' ), true ) ) {
			return $html;
		}
		if ( has_filter( 'post_gallery' ) ) {
			// Vantage delegates ordinary galleries to core. An extension may
			// instead own the selection or require a separate visibility check.
			$handlers = $wp_filter['post_gallery']->callbacks ?? array();
			if ( 'vantage' !== get_template() || array( 10 ) !== array_keys( $handlers ) || array( 'vantage_gallery' ) !== array_keys( $handlers[10] ) ) {
				return $html;
			}
		}
		$tokens    = wp_html_split( $html );
		$literal   = 0;
		$paragraph = false;
		foreach ( $tokens as $key => $piece ) {
			if ( preg_match( '~^<(/?)(?:a|code|pre|kbd|samp|script|style|textarea|template|button|label|select|span|h[1-6])(?:\s|>)~i', $piece, $tag ) ) {
				$literal = max( 0, $literal + ( $tag[1] ? -1 : 1 ) );
				continue;
			}
			if ( $literal ) {
				continue;
			}
			if ( preg_match( '~^<(/?)p(?:\s|>)~i', $piece, $tag ) ) {
				$paragraph = ! $tag[1];
				continue;
			}
			if ( ! preg_match( '~^\s*\[gallery\s+([^\[\]]+?)\s*/?\]\s*$~D', $piece, $tag ) ) {
				continue;
			}
			// Replace the simple paragraph produced by wpautop. Keep styled or
			// mixed paragraphs intact instead of nesting a gallery in a paragraph.
			if ( $paragraph && ( '<p>' !== ( $tokens[ $key - 1 ] ?? '' ) || '</p>' !== ( $tokens[ $key + 1 ] ?? '' ) ) ) {
				continue;
			}
			$args = shortcode_parse_atts( $tag[1] );
			// Events Manager delegates explicit IDs to WordPress. A gallery
			// without IDs may instead refer to a recurring event's parent.
			if ( 'em_event_gallery_override' === $handler && empty( $args['ids'] ) ) {
				continue;
			}
			$ids = $args['ids'] ?? $args['include'] ?? '';
			if ( ! is_array( $args ) || isset( $args['type'] ) || ! is_string( $ids ) || ! preg_match( '/^\s*\d+(?:[\s,]+\d+)*\s*\z/', $ids ) ) {
				continue;
			}
			$args['link_type'] = in_array( $args['link'] ?? '', array( 'none', 'file' ), true ) ? $args['link'] : 'post';
			$tokens[ $key ]    = self::gallery( $ids, $args );
			if ( $paragraph ) {
				$tokens[ $key - 1 ] = '';
				$tokens[ $key + 1 ] = '';
			}
		}
		return implode( '', $tokens );
	}

	private static function gallery( $ids, array $data ): string {
		if ( is_string( $ids ) ) {
			$ids = preg_split( '/[\s,]+/', $ids );
		}
		$ids = array_unique( array_filter( array_map( array( self::class, 'number' ), (array) $ids ) ) );
		if ( ! $ids ) {
			return '';
		}
		// Fetch only the selected attachments. Never infer a gallery from the current post.
		$images = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => array( 'inherit', 'publish' ),
				'post_mime_type'         => 'image',
				'include'                => $ids,
				'orderby'                => 'post__in',
				'update_post_term_cache' => false,
			)
		);
		MediaCache::primeParents( $images );
		$options = array(
			'size'      => $data['size'] ?? 'thumbnail',
			'link_type' => $data['link_type'] ?? 'post',
		);
		$columns = min( 9, self::number( $data['columns'] ?? 3 ) ) ?: 1;
		$style   = 'flex:1 1 ' . floor( 100 / $columns ) . '%;min-width:0;margin:0';
		$body    = '';
		foreach ( $images as $media ) {
			if ( self::visible( $media ) ) {
				$options['caption'] = $media->post_excerpt;
				$body              .= self::image( $media, $options, $style );
			}
		}
		return $body === '' ? '' : '<div class="so-content-gallery" style="display:flex;flex-wrap:wrap">' . $body . '</div>';
	}

	/** The Bundle's title is a tooltip unless its position explicitly
	 * requests a heading. Preserve that choice when the provider is off. */
	public static function bundleImage( array $input ): string {
		$data  = array_filter( $input, 'is_scalar' );
		$file  = $data['image'] ?? $data['attachment_id'] ?? '';
		$id    = MediaCache::id( $file );
		$media = $id ? get_post( $id ) : null;
		if ( $media && ! self::visible( $media ) ) {
			return '';
		}
		$title = trim( $data['title'] ?? '' );
		if ( $title === '' && $media && apply_filters( 'siteorigin_widgets_auto_title', true, 'sow-image' ) ) {
			$title = $media->post_excerpt;
			if ( $title === '' ) {
				$path = get_post_meta( $id, '_wp_attached_file', true );
				if ( is_string( $path ) && sanitize_title( $media->post_title ) !== sanitize_title( pathinfo( $path, PATHINFO_FILENAME ) ) ) {
					$title = $media->post_title;
				}
			}
		}
		$url    = Portable::destination( $data['url'] ?? '' );
		$values = array(
			'image_title'       => wp_strip_all_tags( $title ),
			'alt'               => $data['alt'] ?? '',
			'url'               => ! empty( $data['image_fallback'] ) ? $data['image_fallback'] : ( is_numeric( $file ) ? '' : $file ),
			'size'              => $data['size'] ?? 'large',
			'link_url'          => $url,
			'link_target_blank' => $data['new_window'] ?? false,
			'link_rel'          => $data['rel'] ?? '',
		);
		$image  = self::image( $media, $values );
		if ( $image === '' && $media && $values['url'] !== '' ) {
			$image = self::image( null, $values );
		}
		if ( $image === '' || $title === '' || ! in_array( $data['title_position'] ?? '', array( 'above', 'below' ), true ) ) {
			return $image;
		}
		$title = wp_kses_post( $title );
		if ( rest_sanitize_boolean( $data['link_title'] ?? false ) && ! preg_match( '/<a\b/i', $title ) ) {
			$title = self::link( $url, $title, $values );
		}
		$title = '<h3 class="widget-title">' . $title . '</h3>';
		return $data['title_position'] === 'above' ? $title . $image : $image . $title;
	}

	private static function image( $attachment, array $data, string $style = '' ): string {
		$width  = self::number( $data['width'] ?? 0 );
		$height = self::number( $data['height'] ?? 0 );
		$attrs  = array(
			'class' => trim( 'image ' . ( $data['image_classes'] ?? '' ) ),
		);
		if ( ! empty( $data['image_title'] ) ) {
			$attrs['title'] = $data['image_title'];
		}
		if ( $attachment && wp_attachment_is_image( $attachment ) ) {
			$size = $data['size'] ?? 'medium';
			if ( $size === 'custom' ) {
				$size = $width && $height ? array( $width, $height ) : 'full';
			}
			$attrs['class'] .= ' wp-image-' . $attachment->ID;
			if ( isset( $data['alt'] ) && $data['alt'] !== '' ) {
				$attrs['alt'] = $data['alt'];
			}
			$image = wp_get_attachment_image( $attachment->ID, $size, false, $attrs );
			$file  = wp_get_attachment_url( $attachment->ID );
		} else {
			$file = esc_url( $data['url'] ?? '', array( 'http', 'https' ) );
			if ( ! $file ) {
				return '';
			}
			$attrs['src']    = $file;
			$attrs['width']  = $width ?: null;
			$attrs['height'] = $height ?: null;
			$image           = '<img' . Html::attributes( $attrs ) . ' alt="' . esc_attr( $data['alt'] ?? '' ) . '">';
		}
		if ( ! $image ) {
			return '';
		}
		$kind = $data['link_type'] ?? 'custom';
		$url  = '';
		if ( $kind === 'custom' ) {
			$url = $data['link_url'] ?? '';
		} elseif ( $kind === 'file' ) {
			$url = $file;
		} elseif ( $kind === 'post' && $attachment ) {
			$url = get_attachment_link( $attachment->ID );
		}
		$image   = self::link( $url, $image, $data );
		$caption = trim( $data['caption'] ?? '' );
		if ( $caption !== '' ) {
			$image .= '<figcaption>' . wp_kses_post( $caption ) . '</figcaption>';
		}
		return $style !== '' || $caption !== '' ? '<figure' . Html::attributes( array( 'style' => $style ?: 'margin:0' ) ) . '>' . $image . '</figure>' : $image;
	}

	private static function link( $url, string $body, array $data ): string {
		$url = $url ? esc_url( $url ) : '';
		if ( $url === '' ) {
			return $body;
		}
		$blank = ! empty( $data['link_target_blank'] ) && rest_sanitize_boolean( $data['link_target_blank'] );
		$link  = array(
			'href'   => $url,
			'class'  => $data['link_classes'] ?? '',
			'rel'    => array( $data['link_rel'] ?? '', $blank ? 'noopener' : '' ),
			'target' => $blank ? '_blank' : null,
		);
		return '<a' . Html::attributes( $link ) . '>' . $body . '</a>';
	}

	private static function file( array $fields, string $key, string $type ): string {
		$value = $fields[ $key ] ?? '';
		$id    = MediaCache::id( $value );
		$media = $id ? get_post( $id ) : null;
		if ( $media ) {
			// Imports can have a media URL and MIME type before a local file
			// path exists. Older WordPress versions require a path for wp_attachment_is().
			if ( ! self::visible( $media ) || ( strpos( $media->post_mime_type, $type . '/' ) !== 0 && ! wp_attachment_is( $type, $media ) ) ) {
				return '';
			}
			$file = wp_get_attachment_url( $id );
			if ( $file ) {
				return $file;
			}
		}
		$fallback = $fields[ $key . '_fallback' ] ?? '';
		if ( is_string( $fallback ) && $fallback !== '' ) {
			return $fallback;
		}
		return is_string( $value ) && ! is_numeric( $value ) ? $value : '';
	}

	/** The original picker held one file. The repeater takes precedence once
	 * populated, even if a previous single selection is still stored. */
	public static function bundleVideo( array $data ): string {
		$video = $data['video'] ?? null;
		if ( ! is_array( $video ) ) {
			return '';
		}
		$host = $data['host_type'] ?? '';
		$self = ! empty( $video['self_sources'] ) || ! empty( $video['self_video'] ) || ! empty( $video['self_video_fallback'] );
		if ( $host === 'external' || ( $host === '' && ! $self ) ) {
			foreach ( array( 'external_video', 'video_url', 'oembed' ) as $key ) {
				if ( ! empty( $video[ $key ] ) && is_string( $video[ $key ] ) ) {
					return self::player(
						'video',
						null,
						array(
							'url'    => $video[ $key ],
							'poster' => self::file( $video, 'self_poster', 'image' ),
						)
					);
				}
			}
			return '';
		}
		$sources = ! empty( $video['self_sources'] ) ? (array) $video['self_sources'] : array( $video );
		foreach ( $sources as $source ) {
			$url = is_array( $source ) ? self::file( $source, 'self_video', 'video' ) : '';
			if ( $url !== '' ) {
				$player = self::player(
					'video',
					null,
					array(
						'url'    => $url,
						'poster' => self::file( $video, 'self_poster', 'image' ),
					)
				);
				if ( $player !== '' ) {
					return $player;
				}
			}
		}
		return '';
	}

	private static function player( string $type, $attachment, array $data ): string {
		$local      = $attachment && wp_attachment_is( $type, $attachment );
		$url        = $local ? wp_get_attachment_url( $attachment->ID ) : ( $data['url'] ?? '' );
		$extensions = $type === 'audio' ? wp_get_audio_extensions() : wp_get_video_extensions();
		if ( ! $url ) {
			foreach ( $extensions as $extension ) {
				if ( ! empty( $data[ $extension ] ) ) {
					$url = $data[ $extension ];
					break;
				}
			}
		}
		$url = esc_url( $url, array( 'http', 'https' ) );
		if ( $url === '' ) {
			return '';
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( ! $local && ! in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), $extensions, true ) ) {
			// Keep hosted media reachable without saving a provider iframe.
			$label = $type === 'audio' ? __( 'Listen to audio', 'siteorigin-panels' ) : __( 'Watch video', 'siteorigin-panels' );
			return '<a href="' . $url . '">' . esc_html( $label ) . '</a>';
		}
		$preload = $data['preload'] ?? '';
		$attrs   = array(
			'src'     => $url,
			'preload' => in_array( $preload, array( 'metadata', 'none', 'auto' ), true ) ? $preload : ( $type === 'audio' ? 'none' : 'metadata' ),
			'loop'    => ! empty( $data['loop'] ) && rest_sanitize_boolean( $data['loop'] ) ? 'loop' : null,
		);
		if ( $type === 'video' && ! empty( $data['poster'] ) ) {
			$attrs['poster'] = esc_url( $data['poster'], array( 'http', 'https' ) );
		}
		$tracks = '';
		if ( $type === 'video' && ! empty( $data['content'] ) ) {
			$tracks = wp_kses( $data['content'], array_intersect_key( wp_kses_allowed_html( 'post' ), array( 'track' => true ) ) );
		}
		return '<' . $type . ' controls' . Html::attributes( $attrs ) . '>' . $tracks . '</' . $type . '>';
	}
}
