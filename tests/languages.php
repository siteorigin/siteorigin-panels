<?php
/** WPML public filters and the normal WordPress widget registration process. */
use SiteOrigin\Panels\Sidebars;
use SiteOrigin\Panels\Translations;
use SiteOrigin\Panels\PreviewLanguage;
use SiteOrigin\Panels\CssMode;
use SiteOrigin\Panels\Routes;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run with an administrator on a local site.' );
}
$checks     = 0;
$expect     = static function ( $condition, $details ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $details );
	}
	++$checks;
};
$code       = 'de';
$prefixes   = array( 'de' => 'de-de' );
$language   = static function () use ( &$code ) {
	return $code;
};
$lookups    = 0;
$prefix     = static function ( $codes ) use ( &$prefixes, &$lookups ) {
	++$lookups;
	return $prefixes ?? $codes;
};
$uri        = $_SERVER['REQUEST_URI'] ?? null;
$query      = $GLOBALS['wp_query'];
$simulation = Sidebars::single();
$wpml       = simplexml_load_file( dirname( SITEORIGIN_PANELS_BASE_FILE ) . '/wpml-config.xml', 'SimpleXMLElement', LIBXML_NONET );
$expect( $wpml && $wpml->getName() === 'wpml-config', 'Missing or invalid XML.' );
$widgets = $wpml->xpath( '/wpml-config/siteorigin-widgets/widget' );
$expect( count( $widgets ) >= 26, 'Historical widget fields are missing.' );
$expect( count( $wpml->xpath( '//custom-field[@action="ignore" and text()="panels_data"]' ) ) === 1, 'WPML could overwrite translated content with raw metadata.' );
$expect( count( $wpml->xpath( '//custom-field[@action="ignore" and text()="_so_panels_maps"]' ) ) === 1, 'WPML could replace the type hints of an independent translation.' );
$expect( count( $wpml->xpath( '//gutenberg-block[@type="siteorigin-panels/layout-block"]/key[@name="panelsData"]/key[@name="widgets"]/key[@name="*"]/key[@name="caption"]' ) ) === 1, 'Layout Block caption path is missing.' );
$expect( count( $wpml->xpath( '//key[@name="panels_data"]/key[@name="widgets"]/key[@name="*"]/key[@name="text"]' ) ) > 0, 'Nested layout text was left out.' );
$expect( ! $wpml->xpath( '//key[@name="recipient" or @name="style" or @name="password" or @name="builder_id"]' ), 'Private settings or structural fields are translatable.' );
$slug   = 'panel-language-' . wp_generate_uuid4();
$make   = static function ( $name, $status = 'publish' ) {
	return wp_insert_post(
		array(
			'post_title'  => $name,
			'post_name'   => $name,
			'post_type'   => 'page',
			'post_status' => $status,
		)
	);
};
$id     = $make( $slug );
$other  = $make( $slug . '-other' );
$draft  = $make( $slug . '-private', 'draft' );
$map    = static function ( $candidate ) use ( $id, $other ) {
	return (int) $candidate === $id ? $other : $candidate;
};
$option = get_option( 'widget_text' );
add_filter( 'wpml_current_language', $language );
add_filter( 'wpml_language_codes_map', $prefix );
try {
	if ( ! function_exists( 'pll_get_post_language' ) ) {
		$postLocale = 'ar';
		$details    = static function ( $value, $postId ) use ( $id, &$postLocale ) {
			return $postId === $id ? array(
				'language_code' => 'generic',
				'locale'        => $postLocale,
			) : $value;
		};
		add_filter( 'wpml_post_language_details', $details, 500, 2 );
		$localeObject  = $GLOBALS['wp_locale'];
		$siteLocale    = get_locale();
		$siteDirection = is_rtl();
		$layout        = array(
			'grids'      => array( array( 'cells' => 2 ) ),
			'grid_cells' => array(
				array(
					'grid'   => 0,
					'weight' => 0.5,
				),
				array(
					'grid'   => 0,
					'weight' => 0.5,
				),
			),
			'widgets'    => array(),
		);
		try {
			foreach ( array(
				'ar'      => 'rtl',
				'fr_FR'   => 'ltr',
				'fa_IR'   => 'rtl',
				'en_US'   => 'ltr',
				'pa_Arab' => 'rtl',
				'az_Latn' => 'ltr',
			) as $postLocale => $expected ) {
				$response = Routes::preview(
					array(
						'postId'          => $id,
						'panelsData'      => $layout,
						'previewLanguage' => 'unregistered',
					)
				);
				$expect( $response['previewLang'] === str_replace( '_', '-', $postLocale ) && $response['previewDir'] === $expected, 'Wrong translated preview attributes.' );
				if ( siteorigin_panels_setting( 'responsive' ) && siteorigin_panels_setting( 'legacy-layout' ) !== 'always' ) {
					$reverse = siteorigin_panels_css_mode() === 'legacy' ? '/flex-direction:\s*column-reverse\b/' : '/[;{]\s*order\s*:\s*2\b/';
					$expect( (bool) preg_match( $reverse, $response['css'] ) === ( $expected === 'rtl' ), 'The CSS used the editor direction instead of the post.' );
				}
				$expect( get_locale() === $siteLocale && is_rtl() === $siteDirection && $GLOBALS['wp_locale'] === $localeObject, 'A translated preview changed the editor locale.' );
			}
			$postLocale  = $siteDirection ? 'en_US' : 'ar';
			$byDirection = static function () {
				return is_rtl() ? 'modern' : 'legacy';
			};
			add_filter( 'siteorigin_css_mode', $byDirection, 200 );
			try {
				$states   = CssMode::forLayout(
					'translated-parent',
					static function () use ( $id ) {
						$outer  = siteorigin_panels_css_mode();
						$nested = PreviewLanguage::render(
							$id,
							null,
							static function () {
								return array( 'cssMode' => siteorigin_panels_css_mode() );
							}
						);
						return array( $outer, $nested['cssMode'], siteorigin_panels_css_mode() );
					}
				);
				$expected = $siteDirection ? array( 'modern', 'legacy', 'modern' ) : array( 'legacy', 'modern', 'legacy' );
				$expect( $states === $expected, 'A translated preview reused the parent style preference or leaked its own.' );
			} finally {
				remove_filter( 'siteorigin_css_mode', $byDirection, 200 );
			}
			$postLocale = 'he_IL';
			try {
				PreviewLanguage::render(
					$id,
					null,
					static function () {
						throw new RuntimeException( 'Widget stopped' );
					}
				);
			} catch ( RuntimeException $exception ) {
				$expect( $exception->getMessage() === 'Widget stopped' && get_locale() === $siteLocale && $GLOBALS['wp_locale'] === $localeObject && is_rtl() === $siteDirection, 'A failed preview leaked its language.' );
			}
		} finally {
			remove_filter( 'wpml_post_language_details', $details, 500 );
		}
	}
	$expect( Translations::path( '/de-de/product/' ) === '/product/', 'Mapped prefix survived.' );
	$expect( Translations::path( '/de-de/de-de/' ) === '/de-de/', 'A second path component was also removed.' );
	$expect( Translations::path( '/de-de/' ) === '/', 'Translated front-page path did not resolve.' );
	$prefixes = array( 'de' => 'en.us' );
	$expect( Translations::path( '/en.us/path/' ) === '/path/' && Translations::path( '/enXus/path/' ) === '/enXus/path/', 'A literal prefix was treated as a pattern.' );
	$prefixes = array( 'de' => '0' );
	$expect( Translations::path( '/0/path/' ) === '/path/', 'A zero prefix is a valid directory.' );
	foreach ( array( null, array(), array( 'de' => '' ), array( 'de' => array() ), array( 'it' => 'it-it' ), false, 'de-at', array( 'de' => 7 ) ) as $prefixes ) {
		$expect( Translations::path( '/de/story/' ) === '/story/', 'Legacy WPML language fallback did not match.' );
	}
	$prefixes = array( 'de' => 'de+at' );
	$expect( Translations::path( '/de%2Bat/story/' ) === '/story/' && Translations::path( '/de+at/story/' ) === '/story/', 'Match a literal language segment before looking up the post.' );
	$expect( Translations::path( '/de+at-history/story/' ) === '/de+at-history/story/', 'A prefix can only consume an entire directory.' );
	$beforeMaps = $lookups;
	foreach ( array( null, false, '', array( 'de' ) ) as $code ) {
		$expect( Translations::path( '/de/story/' ) === '/de/story/' && $lookups === $beforeMaps, 'A site without an active language must skip the mapping filter.' );
	}
	$code     = 'de';
	$prefixes = array( 'de' => 'de-de' );
	$expect( (int) $simulation->lookup( '/de-de/' . $slug . '/' )->ID === $id, 'Translated path failed the real WordPress page lookup.' );
	add_filter( 'wpml_object_id', $map );
	$expect( (int) $simulation->lookup( '/de-de/' . $slug . '/' )->ID === $other, 'WPML’s translated object ID was ignored.' );
	remove_filter( 'wpml_object_id', $map );
	// A language can be part of home_url() before we resolve the page path.
	// Give it the same segment as a real page to expose a second removal.
	$prefixes   = array( 'de' => $slug );
	$base       = 'https://example.test/coast';
	$home       = static function () use ( &$base ) {
		return $base;
	};
	$translated = static function () use ( $slug ) {
		return 'https://example.test/coast/' . $slug . '/';
	};
	add_filter( 'pre_option_home', $home, 999 );
	add_filter( 'home_url', $translated, 999 );
	try {
		$path = '/coast/' . $slug . '/';
		$expect( ( $simulation->lookup( $path . $slug . '/' )->ID ?? 0 ) === $id, 'The localized home URL consumed the page slug too.' );
		$expect( ( $simulation->lookup( $path . $slug . '-other/' )->ID ?? 0 ) === $other, 'A translated subdirectory missed its normal page.' );
		$base .= '/' . $slug;
		$expect( ( $simulation->lookup( $path . $slug . '/' . $slug . '-other/' )->ID ?? 0 ) === $other, 'The actual site directory may share a name with the language.' );
	} finally {
		remove_filter( 'home_url', $translated, 999 );
		remove_filter( 'pre_option_home', $home, 999 );
		$prefixes = array( 'de' => 'de-de' );
	}
	$text             = array(
		'panels_info' => array(
			'class' => 'WP_Widget_Text',
			'grid'  => 0,
			'cell'  => 0,
		),
		'text'        => 'Wo die Wellen brechen',
	);
	$source           = array(
		'grids'      => array( array( 'cells' => 1 ) ),
		'grid_cells' => array(
			array(
				'grid'   => 0,
				'weight' => 1,
			),
		),
		'widgets'    => array( $text ),
	);
	$all              = $source;
	$all['widgets'][] = array(
		'panels_info' => array(
			'class' => 'SiteOrigin_Panels_Widgets_Layout',
			'grid'  => 0,
			'cell'  => 0,
		),
		'panels_data' => $source,
	);
	$all['widgets']   = $simulation->generate_sidebar_widget_ids( $all['widgets'], $id );
	$ref              = $all['widgets'][0]['so_sidebar_emulator_id'];
	$index            = substr( $ref, strlen( 'text-' ) );
	$nested           = $all['widgets'][1]['panels_data']['widgets'][0]['so_sidebar_emulator_id'];
	$expect( $ref === 'text-' . $id . '10000' && $nested === 'text-' . $id . '20000', 'Stored widget IDs changed or collided.' );
	update_post_meta( $id, 'panels_data', $all );
	update_post_meta( $draft, 'panels_data', $all );
	$_SERVER['REQUEST_URI'] = '/de-de/' . $slug . '/?category=beach';
	$simulation->early();
	$group    = 'sidebar-siteorigin_panels-post-' . $id;
	$sidebars = wp_get_sidebars_widgets();
	$expect( isset( $sidebars[ $group ] ) && in_array( $nested, $sidebars[ $group ], true ), 'Nested sidebar was not projected before the query.' );
	$expect( get_option( 'widget_text' )[ $index ]['text'] === $text['text'], 'Forgot the widget option during registration.' );
	$expect( $simulation->filter_option_widget_text( array( $index => 'Existing' ) )[ $index ] === 'Existing', 'A real sidebar option was overwritten.' );
	$GLOBALS['wp_query'] = new WP_Query();
	$simulation->register_widgets();
	$expect( ! isset( wp_get_sidebars_widgets()[ $group ] ) && $option === get_option( 'widget_text' ), 'Archive query retained an early registration.' );
	$_SERVER['REQUEST_URI'] = '/' . $slug . '-private/';
	$simulation->early();
	$expect( ! isset( get_option( 'widget_text' )[ $index ] ), 'Unpublished page registered a public widget.' );
	$GLOBALS['wp_query']->is_singular       = true;
	$GLOBALS['wp_query']->queried_object    = get_post( $id );
	$GLOBALS['wp_query']->queried_object_id = $id;
	$simulation->register_widgets();
	$simulation->register_widgets();
	$expect( count( wp_get_sidebars_widgets()[ $group ] ) === 3, 'Repeated lookups duplicated the same widget.' );
	$simulation->reset();
	$expect( $option === get_option( 'widget_text' ), 'The page permanently changed the sidebar settings.' );
	WP_CLI::success( "$checks language and sidebar checks passed." );
} finally {
	remove_filter( 'wpml_current_language', $language );
	remove_filter( 'wpml_language_codes_map', $prefix );
	remove_filter( 'wpml_object_id', $map );
	$simulation->reset();
	$GLOBALS['wp_query']    = $query;
	$_SERVER['REQUEST_URI'] = $uri;
	foreach ( array( $id, $other, $draft ) as $page ) {
		wp_delete_post( $page, true );
	}
}
