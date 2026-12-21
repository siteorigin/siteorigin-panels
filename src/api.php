<?php
/**
 * Public, unnamespaced extension API. Keep logic in the new services so editing
 * and programmatic clients see the same data and rendering behavior.
 */
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\Renderer;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Widgets;

defined( 'ABSPATH' ) || exit;

// Some themes already ship these optional helpers.
if ( ! class_exists( 'SiteOrigin_Color', false ) ) {
	class_alias( SiteOrigin\Panels\Color::class, 'SiteOrigin_Color' );
}
if ( ! class_exists( 'SiteOrigin_Color_Object', false ) ) {
	class_alias( SiteOrigin\Panels\ColorValue::class, 'SiteOrigin_Color_Object' );
}

foreach ( array(
	'SiteOrigin_Panels'                              => 'Plugin',
	'SiteOrigin_Panels_Live_Editor'                  => 'LiveEditor',
	'SiteOrigin_Panels_Settings'                     => 'Settings',
	'SiteOrigin_Panels_Home'                         => 'Home',
	'SiteOrigin_Panels_Widget_Shortcode'             => 'WidgetShortcode',
	'SiteOrigin_Panels_Post_Content_Filters'         => 'PostContentFilters',
	'SiteOrigin_Panels_Revisions'                    => 'Revisions',
	'SiteOrigin_Panels_Renderer'                     => 'Renderer',
	'SiteOrigin_Panels_Renderer_Legacy'              => 'LegacyRenderer',
	'SiteOrigin_Panels_Css_Builder'                  => 'Css',
	'SiteOrigin_Panels_Styles'                       => 'Styles',
	'SiteOrigin_Panels_Styles_Admin'                 => 'StyleFields',
	'SiteOrigin_Panels_Admin'                        => 'Admin',
	'SiteOrigin_Panels_Admin_Layouts'                => 'Library',
	'SiteOrigin_Panels_Admin_Widget_Dialog'          => 'WidgetDialog',
	'SiteOrigin_Panels_Admin_Dashboard'              => 'Dashboard',
	'SiteOrigin_Panels_Admin_Widgets_Bundle'         => 'BundleInstaller',
	'SiteOrigin_Panels_Markup_Removal'               => 'Markup',
	'SiteOrigin_Panels_Compat_Layout_Block'          => 'Blocks',
	'SiteOrigin_Panels_Compat_WooCommerce'           => 'Shop',
	'SiteOrigin_Panels_Compatibility'                => 'Compatibility',
	'SiteOrigin_Panels_Compat_Polylang'              => 'Translations',
	'SiteOrigin_Panels_Compat_Events_Manager'        => 'Events',
	'SiteOrigin_Panels_Compat_ACF_Widgets'           => 'AdvancedFields',
	'SiteOrigin_Panels_Compat_Admin_Asset_Conflicts' => 'AdminAssets',
	'SiteOrigin_Panels_Compat_Ditty'                 => 'Ditty',
	'SiteOrigin_Panels_Compat_Pagelayer'             => 'PageLayer',
	'SiteOrigin_Panels_Abilities'                    => 'Abilities',
	'SiteOrigin_Panels_AI_Exposure'                  => 'Layouts',
	'SiteOrigin_Panels_Layout_Update_Pre_Write'      => 'BeforeWrite',
	'SiteOrigin_Panels_Layout_Update_Unchanged'      => 'WidgetSnapshots',
	'SiteOrigin_Panels_Layout_Update_Aborted'        => 'WriteAborted',
	'SiteOrigin_Panels_Sidebars_Emulator'            => 'Sidebars',
) as $alias => $name ) {
	class_alias( 'SiteOrigin\\Panels\\' . $name, $alias );
}

function siteorigin_panels_url( $path = '' ) {
	return plugins_url( ltrim( (string) $path, '/' ), SITEORIGIN_PANELS_BASE_FILE );
}

function siteorigin_panels_setting( $key = '' ) {
	return Settings::single()->get( $key );
}

/** Effective style generation for this site, including an administrator's preview. */
function siteorigin_panels_css_mode(): string {
	return SiteOrigin\Panels\CssMode::current();
}

function siteorigin_panels_is_css_preview(): bool {
	return SiteOrigin\Panels\CssPreview::mode() !== '';
}

function siteorigin_panels_is_home() {
	return Plugin::is_home();
}

function siteorigin_panels_is_panel( $can_edit = false ) {
	return Plugin::is_panel( $can_edit );
}

function siteorigin_panels_get_home_page_data() {
	return Plugin::single()->get_home_page_data();
}

function siteorigin_panels_render( $post_id = false, $enqueue_css = true, $panels_data = false ) {
	return Plugin::renderer()->render( $post_id, $enqueue_css, $panels_data );
}

function siteorigin_panels_generate_css( $post_id, $panels_data = false ) {
	return Plugin::renderer()->generate_css( $post_id, $panels_data );
}

function siteorigin_panels_process_raw_widgets( $widgets, $old_widgets = false, $escape_classes = false ) {
	return SiteOrigin_Panels_Admin::single()->process_raw_widgets( $widgets, $old_widgets, $escape_classes );
}

function siteorigin_panels_the_widget( $widget_info, $instance, $grid, $cell, $panel, $is_first, $is_last, $post_id = false, $style_wrapper = '' ) {
	Plugin::renderer()->the_widget( $widget_info, $instance, $grid, $cell, $panel, $is_first, $is_last, $post_id, $style_wrapper );
}

function siteorigin_panels_activate() {
	Plugin::activate();
}

function siteorigin_panels_plugin_activation_install_url( $plugin, $plugin_name, $source = false ) {
	return SiteOrigin\Panels\BundleInstaller::install_url( $plugin, $plugin_name, $source );
}
