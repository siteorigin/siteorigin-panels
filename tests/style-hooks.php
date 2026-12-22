<?php
/** Check the public styling API, including themes with no saved design fields. */
use SiteOrigin\Panels\Css;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\StyleFields;
use SiteOrigin\Panels\Styles;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable administrator fixture.' );
}
$checks   = 0;
$expect   = static function ( $result, $why ) use ( &$checks ) {
	if ( ! $result ) {
		throw new RuntimeException( $why );
	}
	++$checks;
};
$config   = array(
	'inline-styles' => false,
	'responsive'    => true,
	'tablet-layout' => true,
	'tablet-width'  => 991,
	'mobile-width'  => 671,
);
$settings = static function ( $values ) use ( &$config ) {
	return $config + $values;
};
$doc      = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(
		array(
			'text'        => 'Empty style example',
			'panels_info' => array(
				'class' => 'WP_Widget_Text',
				'grid'  => 0,
				'cell'  => 0,
			),
		),
	),
);
$owner    = Styles::single();
$types    = array( 'row', 'cell', 'widget' );
$renderer = Plugin::renderer();
add_filter( 'siteorigin_panels_settings', $settings, 100 );
Settings::single()->clear_cache();
try {
	foreach ( $types as $type ) {
		$base = 'siteorigin_panels_' . $type . '_style_';
		$expect( has_filter( $base . 'fields', array( $owner, $type . '_style_fields' ) ) === 10, 'Field callback is removable for ' . $type );
		foreach ( array( 'attributes', 'css', 'tablet_css', 'mobile_css' ) as $stage ) {
			$expect( has_filter( $base . $stage, array( $owner, 'general_style_' . $stage ) ) === 10, "Original $type $stage callback" );
		}
		$common = SiteOrigin_Panels_Styles::get_general_style_fields( $type, 'Section' );
		$expect( $common['id']['name'] === 'Section ID' && $common['class']['name'] === 'Section Class' && $common[ $type . '_css' ]['type'] === 'code', "Theme-defined $type labels" );
		$expect( isset( $common['tablet_padding'] ) && isset( $common['mobile_margin'], $common['tablet_margin'] ) === ( $type === 'widget' ), 'Widget margins and tablet padding' );
		$expect( isset( $common['full_height'] ) === ( $type === 'row' ) && ! isset( $common['heading_color'] ), 'Only shared fields plus the row height.' );
		foreach ( array( 'css', 'tablet_css', 'mobile_css' ) as $stage ) {
			$hook      = $base . $stage;
			$property  = '--so-test-' . $type;
			$extension = static function ( $rules, $style ) use ( $property ) {
				if ( empty( $style['class'] ) ) {
					$rules[ $property ] = '3px';
				}
				return $rules;
			};
			add_filter( $hook, $extension, 12, 2 );
			try {
				$page = $renderer->render( 860, false, $doc );
				$css  = $renderer->generate_css( 860, $doc );
				$expect( substr_count( $page, 'panel-' . $type . '-style-for-860-' ) === 1, "No HTML target for $type $stage" );
				$expect( substr_count( $css, $property . ':3px' ) === 1 && strpos( $css, '.panel-' . $type . '-style' ) !== false, "One compiled rule for $type $stage" );
			} finally {
				remove_filter( $hook, $extension, 12 );
			}
		}
	}
	$generic = static function ( $css ) {
		$css['color'] = '#123987';
		return $css;
	};
	add_filter( 'siteorigin_panels_general_style_mobile_css', $generic );
	try {
		$html = $renderer->render( 861, false, $doc );
		$expect( substr_count( $html, '-style-for-861-' ) === 3, 'A general filter alone requires all three style containers.' );
	} finally {
		remove_filter( 'siteorigin_panels_general_style_mobile_css', $generic );
	}

	// Compare the ordinary path with a listener that observes every rule.
	// An enabled field still matters when all its neighbours contain defaults.
	$neutral     = array(
		'background_image_size' => 'medium',
		'background_display'    => 'tile',
		'border_thickness'      => '9px',
		'box_shadow'            => false,
		'box_shadow_opacity'    => 8,
	);
	$stylesToTry = array(
		array(),
		$neutral,
		array( 'border_color' => '#738159' ) + $neutral,
		array(
			'box_shadow'       => true,
			'box_shadow_color' => '#829274',
		) + $neutral,
		array( 'background_image_attachment_fallback' => 'https://example.org/test.jpg' ) + $neutral,
		array( 'mobile_padding' => '3px' ) + $neutral,
		array( 'tablet_padding' => '17px' ),
	);
	$compile     = static function ( $scope, $values ) {
		$sheet = new Css( true );
		Styles::add( $sheet, '#base', $scope, $values );
		return array( $sheet->get_css(), Styles::wrapper( $scope, $values, 'base' ) );
	};
	$seen        = array();
	$observe     = static function ( $name ) use ( &$seen ) {
		if ( is_string( $name ) && preg_match( '/^siteorigin_panels_(row|cell|widget|general)_style_(mobile_|tablet_)?css$/', $name ) ) {
			$seen[ $name ] = true;
		}
	};
	foreach ( $types as $scope ) {
		foreach ( $stylesToTry as $i => $trial ) {
			$plain = $compile( $scope, $trial );
			$seen  = array();
			add_action( 'all', $observe );
			try {
				$expect( $compile( $scope, $trial ) === $plain, "An observer changed the $scope output for sample $i." );
				$expect( count( $seen ) === 6, "An observer missed a $scope declaration filter for sample $i." );
			} finally {
				remove_action( 'all', $observe );
			}
		}
	}
	$sheet = new class( true ) extends Css {
		public $requests = 0;
		public function add_css( $selector, $attributes, $resolution = 1920 ) {
			++$this->requests;
			parent::add_css( $selector, $attributes, $resolution );
		}
	};
	Styles::add( $sheet, '#custom', 'row', array() );
	$expect( $sheet->requests === 3, 'A custom CSS collector must still see empty declarations for every width.' );

	// Replace rather than append a callback. The original priority, arity
	// and number of registered listeners remain the same.
	$phone       = 'siteorigin_panels_row_style_mobile_css';
	$prior       = array( $owner, 'general_style_mobile_css' );
	$replacement = static function ( $css, $style ) {
		if ( isset( $style['border_thickness'] ) ) {
			$css['--theme-width'] = $style['border_thickness'];
		}
		return $css;
	};
	remove_filter( $phone, $prior, 10 );
	add_filter( $phone, $replacement, 10, 2 );
	try {
		$rule = $compile( 'row', $neutral );
		$expect( strpos( $rule[0], '--theme-width:9px' ) !== false && $rule[1] !== '', 'A replacement callback needs a rule and a matching HTML element.' );
	} finally {
		remove_filter( $phone, $replacement, 10 );
		add_filter( $phone, $prior, 10, 2 );
	}
	$expect( strpos( $compile( 'row', $neutral )[0], '--theme-width' ) === false, 'A removed rule appeared on a later element.' );

	// Two identical empty widgets may acquire different CSS through a theme
	// hook. Only the responsive widths are common to both.
	$original        = $config;
	$mode            = 'modern';
	$choose          = static function () use ( &$mode ) {
		return $mode;
	};
	$invocations     = 0;
	$mobileRule      = static function ( $rules ) use ( &$invocations ) {
		$rules['--step'] = (string) ++$invocations;
		return $rules;
	};
	$sheetForWidgets = static function () {
		$sheet = new Css( true );
		Styles::add( $sheet, '#first', 'widget', array() );
		Styles::add( $sheet, '#second', 'widget', array() );
		Styles::add( $sheet, '#third', 'widget', array( 'tablet_padding' => '5px' ) );
		return $sheet->css;
	};
	add_filter( 'siteorigin_css_mode', $choose, 200 );
	add_filter( 'siteorigin_panels_widget_style_mobile_css', $mobileRule, 8 );
	try {
		$sheet = $sheetForWidgets();
		$expect( isset( $sheet[671]['--step:1'], $sheet[671]['--step:2'], $sheet['991:672'] ) && $invocations === 3, 'Empty widgets keep the distinct declarations supplied before the built-in callback.' );
		$mode  = 'legacy';
		$sheet = $sheetForWidgets();
		$expect( isset( $sheet['991:671'], $sheet[671]['--step:4'] ) && ! isset( $sheet['991:672'] ), 'Classic and Modern use different tablet boundaries.' );
		$config['mobile-width'] = 730;
		$config['tablet-width'] = 1120;
		Settings::single()->clear_cache();
		$sheet = $sheetForWidgets();
		$expect( isset( $sheet['1120:730'], $sheet[730] ) && ! isset( $sheet[671] ), 'New breakpoint settings must apply to the next stylesheet.' );
		$config['tablet-layout'] = false;
		$config['responsive']    = false;
		Settings::single()->clear_cache();
		$expect( array_keys( $sheetForWidgets() ) === array( 730 ), 'Classic preserves mobile padding when column stacking is disabled.' );
		$mode = 'modern';
		$expect( $sheetForWidgets() === array(), 'A Modern page with responsive styling off should have no small-screen rules.' );
		$config['responsive']   = true;
		$config['mobile-width'] = 1920;
		Settings::single()->clear_cache();
		$expect( array_keys( $sheetForWidgets() ) === array( '1920:0' ), 'A mobile width of 1920 is separate from desktop declarations.' );
	} finally {
		$config = $original;
		Settings::single()->clear_cache();
		remove_filter( 'siteorigin_css_mode', $choose, 200 );
		remove_filter( 'siteorigin_panels_widget_style_mobile_css', $mobileRule, 8 );
	}
	$callback                    = array( $owner, 'filter_css_object' );
	$styled                      = $doc;
	$styled['grids'][0]['style'] = array( 'background' => '#a49758' );
	$expect( has_filter( 'siteorigin_panels_css_object', $callback ) === 10, 'Main stylesheet callback.' );
	remove_filter( 'siteorigin_panels_css_object', $callback );
	try {
		$expect( strpos( $renderer->generate_css( 862, $styled ), '#a49758' ) === false, 'An extension can remove the default design rules.' );
	} finally {
		add_filter( 'siteorigin_panels_css_object', $callback, 10, 4 );
	}
	$expect( strpos( $renderer->generate_css( 862, $styled ), '#a49758' ) !== false, 'Default rules can be restored.' );
	// Old themes target the immediate children of a grid, column or widget.
	$classic = static function () {
		return 'legacy';
	};
	add_filter( 'siteorigin_css_mode', $classic );
	try {
		$defaults                           = array(
			'background_image_size' => 'full',
			'background_display'    => 'tile',
			'border_thickness'      => '2px',
			'box_shadow'            => false,
			'box_shadow_opacity'    => 15,
			'inactive_addon'        => array( 'custom' => 7 ),
		);
		$links                              = array(
			'link_color'       => '#116648',
			'link_color_hover' => '#414262',
		);
		$original                           = $doc;
		$original['grids'][0]['style']      = $defaults;
		$original['grid_cells'][0]['style'] = $defaults + $links;
		$original['widgets'][0]['panels_info']['style'] = $defaults + $links;
		$html = $renderer->render( 'bay', false, $original );
		$expect( strpos( $html, '-style-for-bay-' ) === false && strpos( $html, 'panel-no-style' ) !== false, 'Dormant design options and link colors changed the element hierarchy.' );
		$rules = $renderer->generate_css( 'bay', $original );
		foreach ( array( '#pgc-bay-0-0', '#panel-bay-0-0-0' ) as $target ) {
			$expect( strpos( $rules, $target . ' a' ) !== false && strpos( $rules, $target . ' a:hover' ) !== false, 'Link colors need their historical selector specificity.' );
		}
		$expect( strpos( $rules, 'color:#116648' ) !== false && strpos( $rules, 'color:#414262' ) !== false, 'Keep both link states without a style container.' );
		$expect( strpos( Styles::wrapper( 'row', array( 'row_stretch' => 'theme-wide' ), 'wide' ), 'data-stretch-type="theme-wide"' ) !== false, 'A custom stretch mode supplied by a theme must reach its script.' );
		$outline    = 'outline-color:#235678;';
		$allowed    = safecss_filter_attr( $outline );
		$custom     = array(
			'row_css'    => $outline . "\ncolor:#147859;",
			'cell_css'   => 'color:#336800;',
			'mobile_css' => 'color:#728105;',
			'font_color' => '#001122',
		);
		$priorities = Styles::general_style_css( array(), $custom );
		$expect( $priorities['outline-color'] === '#235678' && $priorities['color'] === '#147859', 'Shared CSS fields must use the first populated historical key.' );
		$expect( safecss_filter_attr( $outline ) === $allowed, 'A custom outline must not change the site-wide CSS list.' );
		$reject = static function ( $fields ) {
			return array_diff( $fields, array( 'outline-color' ) );
		};
		add_filter( 'safe_style_css', $reject );
		try {
			$expect( ! isset( Styles::general_style_css( array(), $custom )['outline-color'] ), 'A site filter can still remove individual declarations.' );
		} finally {
			remove_filter( 'safe_style_css', $reject );
		}
		$expect( Styles::general_style_mobile_css( array(), $custom )['color'] === '#728105', 'Mobile rules use their own declaration field.' );
		$height = Styles::general_style_css( array(), array( 'full_height' => true ) );
		$expect( $height['min-height'] === '100vh', 'External Classic stylesheets need the full-height rule even without the frontend file.' );
		$shadow = Styles::general_style_css( array(), array( 'box_shadow_hover' => true ) );
		$expect( $shadow['transition'] === '300ms ease-in-out box-shadow' && ! isset( $shadow['box-shadow'] ), 'Keep the hover transition without a resting shadow.' );
		$values  = array();
		$inspect = static function ( $classes, $attrs ) use ( &$values ) {
			$values = $attrs;
			return $classes;
		};
		add_filter( 'siteorigin_panels_cell_style_classes', $inspect, 10, 2 );
		try {
			Styles::wrapper( 'cell', array( 'class' => 'sky sand sky' ), 'classes' );
			$expect( ! isset( $values['style'] ) && array_slice( $values['class'], 0, 2 ) === array( 'sky', 'sand' ) && count( $values['class'] ) === 4, 'The class filter expects unique individual classes and no empty style.' );
		} finally {
			remove_filter( 'siteorigin_panels_cell_style_classes', $inspect );
		}
		foreach ( $types as $type ) {
			$expect( Styles::wrapper( $type, $defaults, 'idle' ) === '', 'A saved preference is not a visual rule for ' . $type );
			$expect( Styles::wrapper( $type, array( 'padding' => '0' ), 'zero' ) === '', 'Unitless zero padding was historically empty.' );
			$expect( Styles::wrapper( $type, array( 'padding' => '0px' ), 'unit' ) !== '', 'An explicit CSS length can reset theme padding.' );
			$expect( Styles::wrapper( $type, array( 'box_shadow' => true ), 'empty' ) === '', 'An unfinished shadow must stay inactive.' );
			$expect( Styles::wrapper( $type, array( 'tablet_padding' => '8px' ), 'tablet' ) !== '', 'Tablet padding alone still needs a container.' );
			$expect( Styles::wrapper( $type, array( 'mobile_css' => 'color:#ab1234;' ), 'phone' ) !== '', 'Mobile custom CSS alone still needs a container.' );
		}
	} finally {
		remove_filter( 'siteorigin_css_mode', $classic );
	}
	$config['tablet-layout'] = false;
	$config['inline-styles'] = true;
	Settings::single()->clear_cache();
	add_filter( 'siteorigin_css_mode', $classic );
	try {
		foreach ( $types as $type ) {
			$expect( Styles::wrapper( $type, array( 'tablet_padding' => '7px' ), 'off' ) === '', 'A disabled tablet rule must not add a container.' );
			$expect(
				Styles::wrapper(
					$type,
					array(
						'margin'  => '0',
						'padding' => 0,
					),
					'empty'
				) === '',
				'An empty inline style should not add a wrapper.'
			);
		}
	} finally {
		remove_filter( 'siteorigin_css_mode', $classic );
	}
	$common = Styles::get_general_style_fields( 'widget', 'Widget' );
	$expect( ! isset( $common['tablet_margin'] ) && ! isset( $common['tablet_padding'] ) && isset( $common['mobile_margin'] ), 'Tablet controls respect the setting.' );
	$style = array(
		'border_color'     => '#112233',
		'border_thickness' => '1px 2px 0 4px',
		'margin'           => '6px',
		'padding'          => '3px',
	);
	$box   = Styles::wrapper( 'cell', $style, 'test' );
	$expect( strpos( $box, 'border-width:1px 2px 0 4px' ) !== false && strpos( $box, 'border-color:#112233' ) !== false && strpos( $box, 'border-style:solid' ) !== false, 'Use a single four-sided inline border.' );
	$expect( strpos( $box, 'margin:6px' ) !== false && strpos( $box, 'padding:3px' ) !== false, 'Inline column spacing.' );
	$expect( strpos( Styles::wrapper( 'widget', $style, 'test' ), 'margin:6px' ) === false, 'Widget margin belongs on the outer element only.' );
	$expect( ! isset( Styles::general_style_css( array(), $style )['border-color'] ), 'Avoid duplicate border output.' );
} finally {
	remove_filter( 'siteorigin_panels_settings', $settings, 100 );
	Settings::single()->clear_cache();
}
WP_CLI::success( "$checks public style API checks passed." );
