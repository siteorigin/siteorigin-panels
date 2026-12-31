<?php
/** Exercise the public renderer API and the historic browser thresholds, independently of the theme. */
use SiteOrigin\Panels\LegacyRenderer;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Renderer;
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\StyleFields;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator test account.' );
}
$checks = 0;
$expect = static function ( $ok, $note ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $note );
	}
	++$checks;
};
$before = $_SERVER['HTTP_USER_AGENT'] ?? null;
$mode   = 'auto';
$config = static function ( $settings ) use ( &$mode ) {
	$settings['legacy-layout'] = $mode;
	return $settings;
};
add_filter( 'siteorigin_panels_settings', $config, 100 );
Settings::single()->clear_cache();
$render             = Renderer::single();
$css                = $render->inline_css;
$render->inline_css = array();
$appearance         = 'modern';
$pick               = static function () use ( &$appearance ) {
	return $appearance;
};
add_filter( 'siteorigin_css_mode', $pick );
try {
	$automatic = array(
		'Mozilla/5.0 Trident/7.0 rv:11.0'      => true,
		'Mozilla/5.0 Trident/8.0'              => false,
		'chrome/25.1 Safari/537.1'             => true,
		'Chrome/26 Safari/537'                 => false,
		'Firefox/21.0'                         => true,
		'Firefox/22.1'                         => false,
		'Version/6.2 (Macintosh) Safari/999.2' => true,
		'Version/7.0 Safari/535'               => false,
		'Version/5.1'                          => false,
		'Chrome/121.0.0.0 Safari/537.36'       => false,
		''                                     => false,
	);
	foreach ( $automatic as $ua => $legacy ) {
		$_SERVER['HTTP_USER_AGENT'] = $ua;
		$expect( SiteOrigin_Panels::is_legacy_browser() === $legacy, 'Engine threshold ' . $ua );
		$expect( ( SiteOrigin_Panels::renderer() instanceof SiteOrigin_Panels_Renderer_Legacy ) === $legacy, 'Automatic choice ' . $ua );
	}
	$_SERVER['HTTP_USER_AGENT'] = 'Firefox/3.0';
	$mode                       = 'never';
	Settings::single()->clear_cache();
	$expect( Plugin::renderer() === $render, 'Explicit grid mode.' );
	$expect( isset( StyleFields::definitions( 'row' )['cell_alignment'] ), 'Expose alignment in grid mode.' );
	$render->add_inline_css( 'north', '.north{color:green}' );
	$mode                       = 'always';
	$_SERVER['HTTP_USER_AGENT'] = 'Firefox/210.1';
	Settings::single()->clear_cache();
	$floats = Plugin::renderer();
	$expect( $floats instanceof LegacyRenderer && $floats === SiteOrigin_Panels_Renderer_Legacy::single(), 'Explicit float mode.' );
	$expect( ! isset( StyleFields::definitions( 'row' )['cell_alignment'] ) && ! isset( StyleFields::definitions( 'cell' )['vertical_alignment'] ), 'Do not offer unsupported alignments.' );
	$floats->add_inline_css( 'south', '.south{color:blue}' );
	$expect( $floats->pending_css() === $render->pending_css(), 'One stylesheet per request.' );
	$delivery = $render->print_inline_css( true );
	$expect( substr_count( $delivery, '.north{' ) === 1 && substr_count( $delivery, '.south{' ) === 1 && $floats->pending_css() === '', 'Each layout reaches the page once.' );
	$doc  = array(
		'grids'      => array(
			array(
				'cells' => 2,
				'style' => array(
					'gutter'         => '1.5em',
					'collapse_order' => 'right-top',
				),
			),
		),
		'grid_cells' => array(
			array(
				'grid'   => 0,
				'weight' => .4,
			),
			array(
				'grid'   => 0,
				'weight' => .6,
			),
		),
		'widgets'    => array(),
	);
	$html = $floats->render( 'historic', false, $doc );
	$expect( strpos( $html, 'pgc-historic-0-1' ) < strpos( $html, 'pgc-historic-0-0' ), 'Reverse the source order, retaining cell IDs.' );
	$rules = siteorigin_panels_generate_css( 'historic', $doc );
	$expect( strpos( $rules, 'padding-left:0.75em' ) !== false && strpos( $rules, 'width:60%' ) !== false && strpos( $rules, '--so-tracks' ) === false, 'Floats use explicit dimensions.' );
	$expect( strpos( $render->generate_css( 'modern', $doc ), '--so-tracks' ) !== false, 'Directly requesting a grid is independent of the selected renderer.' );
	$appearance = 'legacy';
	$expect( strpos( $render->render( 'flex', false, $doc ), 'data-so-layout="classic"' ) !== false, 'Classic opts into flex rows.' );
	$flex = $render->generate_css( 'flex', $doc );
	$expect( strpos( $flex, 'width:60%' ) !== false && strpos( $flex, 'column-reverse' ) !== false && strpos( $flex, '--so-tracks' ) === false, 'Classic uses flex widths and reversed stacking.' );
	$old = $floats->generate_css( 'historic', $doc );
	$expect( Plugin::renderer() === $floats && strpos( $old, 'float:right' ) !== false && strpos( $old, 'width:60%' ) !== false && strpos( $old, 'padding-left:0.75em' ) !== false, 'Both preferences retain explicit floats and the saved proportions.' );
	$expect( strpos( $old, '--so-tracks' ) === false && strpos( $old, 'column-reverse' ) === false && strpos( $old, '#pl-historic .so-panel:last-child' ) !== false, 'Classic float layouts retain their own widget spacing.' );

	// An existing site's custom CSS can target either a literal layout ID
	// or the token assigned to it by the earlier renderer. These examples
	// were measured by calling the public method on Page Builder 2.39.
	$layoutIDs = array(
		'gb_cape'              => 'gb_cape',
		'gb label'             => 'gb_c6eb844eabec5345264a2',
		'gb/label'             => 'gb_cff62d60476bd454ccfb7',
		'海辺'                   => 'gb_c74e34441bd0e5916f18a',
		'harbour.27'           => 'gb_c1afe80d311d994dd106c',
		str_repeat( 'a', 200 ) => str_repeat( 'a', 200 ),
		str_repeat( 'a', 201 ) => 'gb_cc8df67ab4d3edc875424',
	);
	foreach ( array(
		array( 'one' => 1 ),
		(object) array( 'station' => 'lighthouse' ),
		true,
		1.5,
	) as $odd ) {
		$token = $render->canonicalize_layout_id( $odd );
		$expect( preg_match( '/^gb_c[a-f0-9]{20}\z/', $token ) && $token === $floats->canonicalize_layout_id( $odd ), 'Both renderers must agree on a fallback layout ID.' );
	}
	$styled                          = $doc;
	$styled['grids']                 = array( '海岸' => $doc['grids'][0] );
	$styled['grid_cells'][0]['grid'] = '海岸';
	$styled['grid_cells'][1]['grid'] = '海岸';
	$styled['widgets']['map-7']      = array(
		'panels_info' => array(
			'class' => 'WP_Widget_Text',
			'grid'  => '海岸',
			'cell'  => 1,
			'id'    => 'Station / 7',
			'style' => array( 'link_color' => '#014972' ),
		),
		'text'        => 'Forecast for tomorrow',
	);
	// All renderers inherit the nearest heading color from its wrapper.
	// A second, ID-specific color declaration would override widget links.
	$colors = $styled;
	$colors['grids']['海岸']['style']['heading_color']                     = '#a74835';
	$colors['grid_cells'][1]['style']['heading_color']                   = '#1d6b54';
	$colors['widgets']['map-7']['panels_info']['style']['heading_color'] = '#b54229';
	$colors['widgets']['map-7']['text']                                  = '<h3><a href="/forecast">Wind direction</a></h3>';
	try {
		foreach ( array( 'modern', 'legacy' ) as $appearance ) {
			foreach ( array( $render, $floats ) as $engine ) {
				$view  = $engine->render( 'headings', false, $colors );
				$sheet = $engine->generate_css( 'headings', $colors );
				$expect( substr_count( $view, 'so-heading-color' ) === 2 && strpos( $sheet, '#a74835' ) === false, 'Heading color belongs to columns and widgets only.' );
				foreach ( array( '#1d6b54', '#b54229' ) as $color ) {
					$expect( strpos( $sheet, '--so-heading-color:' . $color ) !== false && substr_count( $sheet, $color ) === 1, "A heading color must remain overridable on $appearance " . get_class( $engine ) );
				}
				$expect( strpos( $sheet, 'color:#014972' ) !== false, 'Keep the independent link color.' );
				foreach ( $layoutIDs as $source => $key ) {
					$expect( $engine->canonicalize_layout_id( $source ) === $key && $engine->canonicalize_layout_id( $key ) === $key, 'Preserve deterministic customer selectors.' );
					$output = $engine->render( $source, false, $styled );
					$sheet  = $engine->generate_css( $source, $styled );
					$expect( strpos( $output, 'Forecast for tomorrow' ) !== false, 'The widget on the named row must render.' );
					$expect( substr_count( $output, 'id="pl-' . $key . '"' ) === 1, 'Use the same layout token on the wrapper.' );
					foreach ( array( "pg-$key-海岸", "pgc-$key-海岸-1", "panel-$key-海岸-1-0" ) as $target ) {
						$expect( substr_count( $output, 'id="' . $target . '"' ) === 1 && strpos( $sheet, '#' . $target ) !== false, "HTML and CSS disagree for $appearance / $target." );
					}
					$expect( strpos( $sheet, 'color:#014972' ) !== false && strpos( $sheet, 'Station / 7' ) === false, 'A provider ID must not replace a positional widget selector.' );
				}
			}
		}
	} finally {
		$appearance = 'legacy';
	}

	// Reading a site preference for every row, column and breakpoint grows
	// with the page. Each independently rendered layout needs one choice.
	$reads   = 0;
	$observe = static function ( $current ) use ( &$reads ) {
		++$reads;
		return $current;
	};
	add_filter( 'siteorigin_css_mode', $observe, 99 );
	try {
		$render->render( 'coastline', true, $doc );
		$expect( $reads === 1, 'HTML and its queued CSS should share a single style decision.' );
		$reads = 0;
		$render->generate_css( 'coastline', $doc );
		$expect( $reads === 1, 'Generating a separate stylesheet should resolve its own style once.' );
		$states  = array();
		$reenter = static function ( $html, $layout, $id ) use ( &$states, &$appearance, $render ) {
			if ( $id === 'outer-view' ) {
				$states[]   = siteorigin_panels_css_mode();
				$appearance = 'modern';
				$html      .= $render->render( 'inner-view', true, $layout );
				$states[]   = siteorigin_panels_css_mode();
			} elseif ( $id === 'inner-view' ) {
				$states[] = siteorigin_panels_css_mode();
			}
			return $html;
		};
		add_filter( 'siteorigin_panels_before_content', $reenter, 10, 3 );
		try {
			$reads = 0;
			$body  = $render->render( 'outer-view', true, $doc );
			$expect( $states === array( 'legacy', 'modern', 'legacy' ) && $reads === 2, 'Nested layouts must restore the parent preference.' );
			$expect( substr_count( $body, 'data-so-layout="classic"' ) === 1 && siteorigin_panels_css_mode() === 'modern', 'A finished render cannot override the next call.' );
		} finally {
			remove_filter( 'siteorigin_panels_before_content', $reenter );
		}
		$interrupt = static function () {
			throw new RuntimeException( 'Filter stopped.' );
		};
		add_filter( 'siteorigin_panels_css_object', $interrupt, 99 );
		try {
			$render->generate_css( 'stopped', $doc );
			throw new RuntimeException( 'A stylesheet filter failed to run.' );
		} catch ( RuntimeException $exception ) {
			$appearance = 'legacy';
			$expect( $exception->getMessage() === 'Filter stopped.' && siteorigin_panels_css_mode() === 'legacy', 'A failed stylesheet cannot keep a preference active.' );
		} finally {
			remove_filter( 'siteorigin_panels_css_object', $interrupt, 99 );
		}
	} finally {
		remove_filter( 'siteorigin_css_mode', $observe, 99 );
	}

	// A plugin may override title markup or the permitted headings between widgets.
	$titles = $doc;
	for ( $n = 0; $n < 6; $n++ ) {
		$titles['widgets'][] = array(
			'title'       => 'Tide ' . $n,
			'text'        => 'High water',
			'panels_info' => array(
				'class' => 'WP_Widget_Text',
				'grid'  => 0,
				'cell'  => 0,
			),
		);
	}
	$markup   = Settings::TITLE_HTML;
	$template = static function ( $settings ) use ( &$markup ) {
		$settings['title-html'] = $markup;
		return $settings;
	};
	$replace  = static function ( $value ) {
		return $value === Settings::TITLE_HTML ? '<h4>{{title}}</h4>' : $value;
	};
	$limit    = static function ( $tags, $context ) {
		if ( $context === 'post' ) {
			unset( $tags['h3'] );
		}
		return $tags;
	};
	$seen     = array();
	$capture  = static function ( $args ) use ( &$seen, &$markup, $replace, $limit ) {
		$seen[] = $args['before_title'] . '|' . $args['after_title'];
		switch ( count( $seen ) ) {
			case 2:
				add_filter( 'pre_kses', $replace, 100 );
				break;
			case 3:
				remove_filter( 'pre_kses', $replace, 100 );
				add_filter( 'wp_kses_allowed_html', $limit, 100, 2 );
				break;
			case 4:
				remove_filter( 'wp_kses_allowed_html', $limit, 100 );
				$markup = '<h2><so-heading>{{title}}</so-heading></h2>';
				Settings::single()->clear_cache();
				break;
			case 5:
				$markup = Settings::TITLE_HTML;
				Settings::single()->clear_cache();
				break;
		}
		return $args;
	};
	add_filter( 'siteorigin_panels_settings', $template, 200 );
	add_filter( 'siteorigin_panels_widget_args', $capture, -100 );
	Settings::single()->clear_cache();
	try {
		$render->render( 'title-changes', false, $titles );
		$normal = '<h3 class="widget-title">|</h3>';
		$expect( count( $seen ) === 6 && $seen[0] === $normal && $seen[1] === $normal, 'All widgets should receive the normal theme arguments.' );
		$expect( $seen[2] === '<h4>|</h4>' && $seen[3] === '|', 'New WordPress title filters must take effect immediately.' );
		$expect( $seen[4] === '<h2>|</h2>' && $seen[5] === $normal, 'Respect updated and restored title settings, with only permitted markup.' );
	} finally {
		remove_filter( 'pre_kses', $replace, 100 );
		remove_filter( 'wp_kses_allowed_html', $limit, 100 );
		remove_filter( 'siteorigin_panels_settings', $template, 200 );
		remove_filter( 'siteorigin_panels_widget_args', $capture, -100 );
		Settings::single()->clear_cache();
	}

	// A product template can let its theme own vertical spacing even when
	// the site has a nonzero default. It must not change the next layout.
	$inline  = false;
	$layout  = static function ( $options ) use ( &$inline ) {
		return array(
			'margin-bottom'               => 35,
			'inline-styles'               => $inline,
			'responsive'                  => false,
			'widget-mobile-margin-bottom' => '',
		) + $options;
	};
	$spacing = false;
	$product = static function ( $gap, $row, $cell, $data, $id ) use ( &$spacing ) {
		return $id === 'product' ? $spacing : $gap;
	};
	$initial = $appearance;
	add_filter( 'siteorigin_panels_settings', $layout, 200 );
	add_filter( 'siteorigin_panels_css_cell_margin_bottom', $product, 95, 5 );
	try {
		foreach ( array( 'legacy', 'modern' ) as $appearance ) {
			foreach ( array( $render, $floats ) as $view ) {
				foreach ( array( false, null, '', 'px', '1.25em', '0px' ) as $spacing ) {
					$rules = $view->generate_css( 'product', $titles );
					$off   = in_array( $spacing, array( false, null, '', 'px' ), true );
					$expect( ! preg_match( '/(?:margin-bottom|--so-widget-gap):35px\b/', $rules ), 'An explicit widget gap decision must not reinstate the site default.' );
					if ( $off && $appearance === 'legacy' ) {
						$expect( ! preg_match( '/\.so-panel\{margin-bottom:|#panel-product-0-0-0\{margin-bottom:/', $rules ), 'Classic leaves the space between widgets to the theme.' );
					} else {
						$property = $appearance === 'modern' && $view === $render ? '--so-widget-gap' : 'margin-bottom';
						$expect( false !== strpos( $rules, $property . ':' . ( $off ? '0px' : $spacing ) ), 'Honor lengths, zero and Modern base-gap cancellation.' );
					}
				}
				$expect( false !== strpos( $view->generate_css( 'article', $titles ), ':35px' ), 'The next layout retains its default.' );
			}
		}
		$appearance = 'legacy';
		$inline     = true;
		Settings::single()->clear_cache();
		foreach ( array( false, '', null, '0px', '0', 0, '1.25em' ) as $spacing ) {
			$html = $render->render( 'product', false, $titles );
			$expect( ( '1.25em' === $spacing ) === ( strpos( $html, 'margin-bottom:' ) !== false ), 'Only a nonzero gap becomes an inline Classic widget style.' );
		}
	} finally {
		$appearance = $initial;
		remove_filter( 'siteorigin_panels_settings', $layout, 200 );
		remove_filter( 'siteorigin_panels_css_cell_margin_bottom', $product, 95 );
		Settings::single()->clear_cache();
	}

	// A theme may supply its own rows after running the layout filters.
	$doc['widgets'][] = array(
		'text'        => 'Original text',
		'panels_info' => array(
			'class' => 'WP_Widget_Text',
			'grid'  => 0,
			'cell'  => 0,
		),
	);
	$page             = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'draft',
			'post_title'  => 'Prepared rows',
		)
	);
	$expect( $page && update_post_meta( $page, 'panels_data', wp_slash( $doc ) ), 'Create a stored layout.' );
	$events  = array();
	$read    = static function ( $layout, $id ) use ( &$events, $page ) {
		if ( $id === $page ) {
			$events[]                                  = 'data';
			$layout['grids'][0]['style']['background'] = '#15aa76';
		}
		return $layout;
	};
	$arrange = static function ( $rows, $id ) use ( &$events, $page ) {
		if ( $id === $page ) {
			$events[]                                  = 'rows';
			$rows[0]['cells'][0]['widgets'][0]['text'] = 'Filtered text';
		}
		return $rows;
	};
	add_filter( 'siteorigin_panels_data', $read, 99, 2 );
	add_filter( 'siteorigin_panels_layout_data', $arrange, 99, 2 );
	try {
		foreach ( array( $render, $floats ) as $view ) {
			$events = array();
			$stored = $view->generate_css( $page );
			$expect( $events === array( 'data', 'rows' ) && false !== strpos( $stored, '#15aa76' ), 'Load and transform stored styles once.' );
			$events = array();
			$given  = $view->generate_css( $page, $doc );
			$expect( $events === array( 'rows' ) && false === strpos( $given, '#15aa76' ), 'Do not reapply a post data filter to supplied CSS input.' );
			$events = array();
			$expect( $view->generate_css( $page, $doc, array() ) === $given && $events === array( 'rows' ), 'An empty row array still requires layout preparation.' );
			$events = array();
			$rows   = array();
			$html   = $view->render( $page, false, $doc, $rows );
			$expect( $events === array( 'data', 'rows' ) && false !== strpos( $html, 'Filtered text' ), 'Return the filtered tree to the caller.' );
			$left  = 'pgc-' . $page . '-0-0';
			$right = 'pgc-' . $page . '-0-1';
			$first = $view === $floats ? $right : $left;
			$last  = $view === $floats ? $left : $right;
			$expect( strpos( $html, $first ) !== false && strpos( $html, $first ) < strpos( $html, $last ), 'Follow the chosen column order on first render.' );
			$rows[0]['cells'][0]['widgets'][0]['text'] = 'Prepared by the theme';
			$beforeRows                                = $rows;
			$events                                    = array();
			$html                                      = $view->render( $page, false, $doc, $rows );
			$expect( $events === array( 'data' ) && $rows === $beforeRows && false !== strpos( $html, 'Prepared by the theme' ), 'Keep caller-prepared rows intact during render.' );
			$expect( strpos( $html, $first ) !== false && strpos( $html, $first ) < strpos( $html, $last ), 'Reusing the same tree must not flip float columns a second time.' );
			$events      = array();
			$cssFromRows = $view->generate_css( $page, $doc, $rows );
			$expect( $events === array() && false !== strpos( $cssFromRows, '#15aa76' ), 'Prepared CSS reuses the exact row styles from rendering.' );
		}
	} finally {
		remove_filter( 'siteorigin_panels_data', $read, 99 );
		remove_filter( 'siteorigin_panels_layout_data', $arrange, 99 );
		wp_delete_post( $page, true );
	}
} finally {
	remove_filter( 'siteorigin_css_mode', $pick );
	if ( $before === null ) {
		unset( $_SERVER['HTTP_USER_AGENT'] );
	} else {
		$_SERVER['HTTP_USER_AGENT'] = $before;
	}
	$render->inline_css = $css;
	remove_filter( 'siteorigin_panels_settings', $config, 100 );
	Settings::single()->clear_cache();
}
WP_CLI::success( "$checks renderer selection checks passed." );
