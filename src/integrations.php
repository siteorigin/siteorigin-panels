<?php
/**
 * Retain named filter callbacks so themes can detach or reorder an integration.
 */
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Sources;

defined( 'ABSPATH' ) || exit;

function siteorigin_popup_maker( $content, $popup_id ) {
	if ( ! is_numeric( $popup_id ) || (int) $popup_id < 1 ) {
		return $content;
	}
	$post = get_post( (int) $popup_id );
	if ( ! $post || post_password_required( $post ) || ( $post->post_status !== 'publish' && ! current_user_can( 'read_post', $post->ID ) ) ) {
		return $content;
	}
	$layout = Sources::classic( $post->ID );
	if ( ! $layout ) {
		return $content;
	}
	$before          = $GLOBALS['post'] ?? null;
	$GLOBALS['post'] = $post;
	try {
		$rendered = Plugin::renderer()->render( $post->ID, true, $layout );
		return $rendered === '' ? $content : $rendered;
	} finally {
		$GLOBALS['post'] = $before;
	}
}

function siteorigin_panels_widget_options_compat_filter( $value ) {
	if ( ! is_array( $value ) ) {
		return $value;
	}
	$kept = array();
	foreach ( $value as $key => $item ) {
		// Both unchecked checkboxes and an empty text input mean "unset".
		if ( $item !== '0' && $item !== '' ) {
			$kept[ $key ] = is_array( $item ) ? siteorigin_panels_widget_options_compat_filter( $item ) : $item;
		}
	}
	return $kept;
}

function siteorigin_panels_widget_options_compat_panels_data( $panels_data ) {
	if ( is_array( $panels_data['widgets'] ?? null ) ) {
		foreach ( $panels_data['widgets'] as $key => $widget ) {
			if ( isset( $widget['extended_widget_opts'] ) ) {
				$panels_data['widgets'][ $key ]['extended_widget_opts'] = siteorigin_panels_widget_options_compat_filter( $widget['extended_widget_opts'] );
			}
		}
	}
	return $panels_data;
}

function siteorigin_panels_add_amp_text( $widgets ) {
	if ( ! in_array( 'AMP_Widget_Text', $widgets, true ) ) {
		$widgets[] = 'AMP_Widget_Text';
	}
	return $widgets;
}

function siteorigin_panels_lsow_settings_update( $old_value, $value, $option ) {
	// The new picker uses the current registry. Older extensions still use these keys.
	delete_transient( 'siteorigin_panels_widget_dialog_tabs' );
	delete_transient( 'siteorigin_panels_widgets' );
}

function siteorigin_panels_jetpack_copy_post( $source_post, $target_post_id ) {
	$from = $source_post instanceof WP_Post ? $source_post->ID : (int) $source_post;
	$to   = $target_post_id instanceof WP_Post ? $target_post_id->ID : (int) $target_post_id;
	if ( $from <= 0 || $to <= 0 || $from === $to || ! get_post( $to ) || metadata_exists( 'post', $to, 'panels_data' ) ) {
		return;
	}
	$layout = Sources::classic( $from );
	if ( is_array( $layout ) && $layout ) {
		add_post_meta( $to, 'panels_data', wp_slash( $layout ), true );
	}
}

function siteorigin_panels_photon_exclude_parallax( $skip, $src, $tag ) {
	return is_string( $tag ) && strpos( $tag, 'data-siteorigin-parallax' ) !== false ? true : $skip;
}

function siteorigin_panels_photon_exclude_parallax_srcset( $valid, $url, $parsed_url ) {
	return false;
}

function siteorigin_gravity_forms_override_disable_print_scripts( $instance, $the_widget, $widget_class ) {
	if ( is_array( $instance ) && ( $the_widget->id_base ?? '' ) === 'gform_widget' ) {
		$instance['disable_scripts'] = true;
	}
	return $instance;
}

function siteorigin_panels_vantage_row_style_attributes( $attributes, $style ) {
	if ( ( $style['class'] ?? '' ) === 'wide-grey' && is_string( $attributes['style'] ?? null ) ) {
		$attributes['style'] = preg_replace( '/\bpadding-left:\s*1000px;\s*padding-right:\s*1000px;?/i', '', $attributes['style'] );
	}
	return $attributes;
}

function siteorigin_panels_vantage_full_width_stretch( $data, $post_id ) {
	if ( ! is_array( $data['grids'] ?? null ) ) {
		return $data;
	}
	$modes = array( 'full-stretched-padded', 'full-width-stretch', 'full-stretched' );
	foreach ( $data['grids'] as $key => $row ) {
		$style = $row['style'] ?? null;
		if ( is_array( $style ) && empty( $style['padding'] ) && in_array( $style['row_stretch'] ?? '', $modes, true ) ) {
			$data['grids'][ $key ]['style']['padding'] = '0px 0px 0px 0px';
		}
	}
	return $data;
}
