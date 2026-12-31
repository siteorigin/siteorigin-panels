<?php
/** A provider often holds global references while requesting another post. */
use SiteOrigin\Panels\Seo;

return static function ( callable $expect, WP_Post $classic, WP_Post $nested ) {
	$defined = array_key_exists( 'siteorigin_widgets_inline_styles', $GLOBALS );
	global $post, $SITEORIGIN_PANELS_PREVIEW_RENDER, $siteorigin_widgets_inline_styles;
	$parent  = $post;
	$preview = $SITEORIGIN_PANELS_PREVIEW_RENDER;
	$styles  = $siteorigin_widgets_inline_styles;
	try {
		$siteorigin_widgets_inline_styles = null;
		Seo::media( '', $classic );
		$expect( $post === $parent && $SITEORIGIN_PANELS_PREVIEW_RENDER === $preview, 'A provider with a reference kept the indexed post or its preview state.' );
		$failure = new RuntimeException( 'Stop the outer scan.' );
		try {
			Seo::published(
				$classic,
				static function () use ( $expect, $classic, $nested, $failure ) {
					global $post, $siteorigin_widgets_inline_styles;
					$siteorigin_widgets_inline_styles = array( 'outer' );
					Seo::published(
						$nested,
						static function () use ( $expect, $nested ) {
							global $post, $siteorigin_widgets_inline_styles;
							$expect( $post === $nested && $siteorigin_widgets_inline_styles === array( 'outer' ), 'A nested reader lost its parent state.' );
							$siteorigin_widgets_inline_styles[] = 'inner';
						}
					);
					$expect( $post === $classic && $siteorigin_widgets_inline_styles === array( 'outer' ), 'The inner reader replaced its caller’s post or styles.' );
					throw $failure;
				}
			);
		} catch ( RuntimeException $exception ) {
			$expect( $exception === $failure, 'The reader returned a different error.' );
		}
		$expect( ! Seo::indexing() && $post === $parent && $preview === $SITEORIGIN_PANELS_PREVIEW_RENDER, 'A failed scan left the wrong document or preview active.' );
		$expect( array_key_exists( 'siteorigin_widgets_inline_styles', $GLOBALS ) && $siteorigin_widgets_inline_styles === null, 'A defined null value was lost after the scan.' );
	} finally {
		$post                             = $parent;
		$SITEORIGIN_PANELS_PREVIEW_RENDER = $preview;
		$siteorigin_widgets_inline_styles = $styles;
		if ( ! $defined ) {
			unset( $GLOBALS['siteorigin_widgets_inline_styles'] );
		}
	}
};
