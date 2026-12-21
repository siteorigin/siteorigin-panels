<?php
use SiteOrigin\Panels\Backgrounds;

defined( 'ABSPATH' ) || exit;

function siteorigin_apply_lazy_load_attributes( $attributes, $style ) {
	return Backgrounds::attributes( $attributes, $style );
}

function siteorigin_prevent_background_css( $css, $style ) {
	return Backgrounds::defer( $css, $style );
}
