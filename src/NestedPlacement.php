<?php
namespace SiteOrigin\Panels;

/**
 * Page Builder 2 understood 'info' at the root. Inside a Layout Builder
 * widget, the child renderer set 'panels_info' before reading the old field.
 * Those children occupied a slot but never displayed their saved contents.
 */
final class NestedPlacement {
	public static function hidden( array $widget ): bool {
		return ! isset( $widget['panels_info'] ) &&
			isset( $widget['info']['class'], $widget['info']['grid'], $widget['info']['cell'] );
	}

	/** Called only at a Layout Builder widget boundary, never on a page root. */
	public static function display( array $layout, bool $copy = false ): array {
		if ( ! is_array( $layout['widgets'] ?? null ) ) {
			return $layout;
		}
		foreach ( $layout['widgets'] as $key => $widget ) {
			if ( ! is_array( $widget ) ) {
				continue;
			}
			if ( ! self::hidden( $widget ) ) {
				// Older widgets use this flag to keep their CSS independent
				// of the page hosting the Layout Builder. It is never saved.
				if ( ! $copy && is_array( $widget['panels_info'] ?? null ) ) {
					$meta            = $widget['panels_info'];
					$meta['builder'] = true;
					if ( is_string( $meta['class'] ?? null ) ) {
						$meta['class'] = Layout::widgetClass( $meta['class'] );
					}
					$layout['widgets'][ $key ]['panels_info'] = $meta;
				}
				continue;
			}
			if ( $copy ) {
				unset( $layout['widgets'][ $key ] );
			} else {
				// Keep sibling selectors and the empty wrapper, without passing
				// the hidden instance to the widget factory, theme or add-ons.
				$layout['widgets'][ $key ] = array(
					'panels_info' => array(
						'class' => self::class,
						'grid'  => $widget['info']['grid'],
						'cell'  => $widget['info']['cell'],
					),
				);
			}
		}
		return $layout;
	}

	/** Examine only actual Layout Builder instances. Bundles may also own fields called info. */
	public static function available( array $layout, int $depth = 0 ): bool {
		if ( $depth > Layout::MAX_DEPTH ) {
			return false;
		}
		foreach ( $layout['widgets'] as $widget ) {
			if ( $depth && self::hidden( $widget ) ) {
				return true;
			}
			if ( Layout::widgetClass( Layout::info( $widget )['class'] ?? '' ) === 'SiteOrigin_Panels_Widgets_Layout' ) {
				$child = Layout::validate( Layout::decode( $widget['panels_data'] ?? null ), true );
				if ( $child && self::available( $child, $depth + 1 ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Move only validated placement metadata, and only in an explicitly requested draft. */
	public static function recover( array $layout, int $depth = 0 ): array {
		$layout = Layout::validate( $layout, true );
		if ( $depth > Layout::MAX_DEPTH || ! $layout ) {
			throw new \InvalidArgumentException( __( 'This nested layout is incomplete. Check the source before restoring its widgets.', 'siteorigin-panels' ) );
		}
		foreach ( $layout['widgets'] as $key => $widget ) {
			if ( $depth && self::hidden( $widget ) ) {
				$widget['panels_info'] = $widget['info'];
				unset( $widget['info'] );
			}
			if ( Layout::widgetClass( Layout::info( $widget )['class'] ) === 'SiteOrigin_Panels_Widgets_Layout' ) {
				$child = Layout::nested( $widget['panels_data'] ?? null );
				if ( $child === null ) {
					throw new \InvalidArgumentException( __( 'This nested layout is unreadable. No recovery draft was created.', 'siteorigin-panels' ) );
				}
				$next = self::recover( $child, $depth + 1 );
				if ( $child !== $next ) {
					$widget['panels_data'] = $next;
				}
			}
			$layout['widgets'][ $key ] = $widget;
		}
		return $layout;
	}
}
