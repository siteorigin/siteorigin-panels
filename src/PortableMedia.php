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
		return ( is_int( $value ) || is_string( $value ) ) && preg_match( '/^[0-9]+\z/', (string) $value ) ? (int) $value : 0;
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

	private static function gallery( $ids, array $data ): string {
		if ( is_string( $ids ) ) {
			$ids = preg_split( '/[\s,]+/', $ids );
		}
		$ids = array_unique( array_filter( array_map( array( self::class, 'number' ), (array) $ids ) ) );
		if ( ! $ids ) {
			return '';
		}
		// Fetch only the selected attachments. Never infer a gallery from the current post.
		$images  = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => array( 'inherit', 'publish' ),
				'post_mime_type'         => 'image',
				'include'                => $ids,
				'orderby'                => 'post__in',
				'update_post_term_cache' => false,
			)
		);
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
		if ( $url && esc_url( $url ) ) {
			$blank = ! empty( $data['link_target_blank'] ) && rest_sanitize_boolean( $data['link_target_blank'] );
			$link  = array(
				'href'   => esc_url( $url ),
				'class'  => $data['link_classes'] ?? '',
				'rel'    => array( $data['link_rel'] ?? '', $blank ? 'noopener' : '' ),
				'target' => $blank ? '_blank' : null,
			);
			$image = '<a' . Html::attributes( $link ) . '>' . $image . '</a>';
		}
		$caption = trim( $data['caption'] ?? '' );
		if ( $caption !== '' ) {
			$image .= '<figcaption>' . wp_kses_post( $caption ) . '</figcaption>';
		}
		return $style !== '' || $caption !== '' ? '<figure' . Html::attributes( array( 'style' => $style ?: 'margin:0' ) ) . '>' . $image . '</figure>' : $image;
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
		$tracks  = '';
		if ( $type === 'video' && ! empty( $data['content'] ) ) {
			$tracks = wp_kses( $data['content'], array_intersect_key( wp_kses_allowed_html( 'post' ), array( 'track' => true ) ) );
		}
		return '<' . $type . ' controls' . Html::attributes( $attrs ) . '>' . $tracks . '</' . $type . '>';
	}
}
