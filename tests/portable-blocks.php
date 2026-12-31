<?php
/** Dynamic blocks may accompany paragraphs in a single Classic Block widget. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Compatibility;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\PortableBlocks;
use SiteOrigin\Panels\Sources;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run on a disposable WordPress installation as an administrator.' );
}

$checks   = 0;
$expect   = static function ( $ok, $note ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $note );
	}
	++$checks;
};
$pages    = array();
$create   = static function ( string $content ) use ( &$pages ) {
	$id = wp_insert_post(
		wp_slash(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Coastal journal',
				'post_content' => $content,
				'post_status'  => 'draft',
			)
		),
		true
	);
	if ( ! $id || is_wp_error( $id ) ) {
		throw new RuntimeException( 'The local test page could not be created.' );
	}
	$pages[] = $id;
	return $id;
};
$archive  = 0;
$mode     = 'posts';
$front    = static function () use ( &$mode ) {
	return $mode;
};
$target   = static function () use ( &$archive ) {
	return $archive;
};
$renders  = 0;
$count    = static function ( $result, $block ) use ( &$renders ) {
	if ( $result === null && 'core/latest-posts' === ( $block['blockName'] ?? '' ) ) {
		++$renders;
	}
	return $result;
};
$settings = static function ( $options ) {
	$options['copy-content'] = true;
	return $options;
};
$html     = static function ( $body ) {
	return Portable::widget( 'WP_Widget_Block', array( 'content' => $body ) );
};
// Gutenberg compares the saved HTML tokens with a browser-parsed fragment.
// Browser-supplied tags count even when the omission is valid in authored HTML.
$omissions = array(
	'<table><tr><td>07:00</td></tr></table>'        => '<table><tbody><tr><td>07:00</td></tr></tbody></table>',
	'<ul><li>First<li>Second</ul>'                  => '<ul><li>First</li><li>Second</li></ul>',
	'<p>Before<div>In the bay</div>'                => '<p>Before</p><div>In the bay</div>',
	'<section><p>First<p>Last</section>'            => '<section><p>First</p><p>Last</p></section>',
	'<ol><li>North<ul><li>Jetty</ul><li>South</ol>' => '<ol><li>North<ul><li>Jetty</li></ul></li><li>South</li></ol>',
	'<dl><dt>Tide<dd>Low<dt>Wind<dd>Calm</dl>'      => '<dl><dt>Tide</dt><dd>Low</dd><dt>Wind</dt><dd>Calm</dd></dl>',
	'<table><caption>Hours</caption><thead><tr><th>Time<tbody><tr><td>Sunrise</table>' => '<table><caption>Hours</caption><thead><tr><th>Time</th></tr></thead><tbody><tr><td>Sunrise</td></tr></tbody></table>',
	'<table><tr><td>A<td>B<tr><td>C<td>D</table>'   => '<table><tbody><tr><td>A</td><td>B</td></tr><tr><td>C</td><td>D</td></tr></tbody></table>',
);
foreach ( $omissions as $input => $canonical ) {
	$copy = Portable::widget( 'WP_Widget_Custom_HTML', array( 'content' => $input ) );
	$expect( $copy === $canonical, 'Complete optional tags in a portable widget. Input was ' . $input );
	$expect( Portable::safe( $copy ) === $copy, 'A second content pass must not rewrite an explicit fragment.' );
}
$explicit = '<div><table><tbody class="days"><tr><td><table><tbody><tr><td>High</td></tr></tbody></table></td></tr></tbody></table></div>';
$expect( $explicit === Portable::safe( $explicit ), 'Keep existing sections, attributes and nested tables intact.' );
$expect( '<p>&lt;li&gt; &#x5B;weather&#x5D;</p>' === Portable::safe( '<p>&lt;li&gt; [weather]' ), 'Optional closures keep examples escaped and shortcodes inert.' );
$display   = static function ( $body ) {
	ob_start();
	try {
		Compatibility::display(
			new WP_Widget_Block(),
			array(
				'before_widget' => '<aside>',
				'after_widget'  => '</aside>',
			),
			array( 'content' => $body )
		);
		return ob_get_contents();
	} finally {
		ob_end_clean();
	}
};
$paragraph = '<!-- wp:paragraph --><p>Sea mist</p><!-- /wp:paragraph -->';
$latest    = '<!-- wp:latest-posts {"postsToShow":2} /-->';
$start     = '<!-- wp:group --><div class="wp-block-group">';
$end       = '</div><!-- /wp:group -->';
$body      = $start . $paragraph . $latest . '<p>Sunset</p>' . $end;
$feed      = '<!-- wp:coast/tides --><section><p>Tide table</p>' . $paragraph . '</section><!-- /wp:coast/tides -->';
$visits    = 0;
$provider  = register_block_type(
	'coast/tides',
	array(
		'render_callback' => static function () use ( &$visits ) {
			++$visits;
			return '<p>Private viewing time</p>';
		},
	)
);
$static    = register_block_type( 'coast/label', array() );
$expect( $provider && $static, 'The test blocks were not registered.' );
add_filter( 'pre_option_show_on_front', $front );
add_filter( 'pre_option_page_for_posts', $target );
add_filter( 'pre_render_block', $count, 1, 2 );
add_filter( 'siteorigin_panels_settings', $settings, 99 );
try {
	// Older WordPress versions pass null into block supports for unreadable JSON.
	$invalid = '<!-- wp:latest-posts {"postsToShow":3,} /-->';
	$field   = array( 'content' => $invalid . $start . $paragraph . $invalid . $end . $latest );
	$filter  = array_keys( $GLOBALS['wp_filter']['pre_render_block']->callbacks );
	$before  = $renders;
	ob_start();
	try {
		Compatibility::display(
			new WP_Widget_Block(),
			array(
				'before_widget' => '<aside>',
				'after_widget'  => '</aside>',
			),
			$field
		);
		$visible = ob_get_contents();
	} finally {
		ob_end_clean();
	}
	$expect( $renders === $before + 1 && strpos( $visible, 'Sea mist' ) !== false, 'Skip broken blocks while still rendering their valid siblings.' );
	$expect( $filter === array_keys( $GLOBALS['wp_filter']['pre_render_block']->callbacks ), 'A widget filter outlived the widget.' );
	$cleared = 0;
	$styles  = static function ( $result, $block ) use ( &$cleared ) {
		if ( 'core/latest-posts' === ( $block['blockName'] ?? '' ) && ! is_array( $block['attrs'] ?? null ) ) {
			++$cleared;
			return null;
		}
		return $result;
	};
	add_filter( 'pre_render_block', $styles, 95, 2 );
	try {
		$callbacks = $GLOBALS['wp_filter']['pre_render_block']->callbacks;
		$before    = $renders;
		$recovered = $display( $field['content'] );
		$expect( 2 === $cleared && $renders === $before + 1, 'Ignore unreadable attributes even when style filters clear an earlier skip.' );
		$expect( 1 === substr_count( $recovered, 'Sea mist' ) && false !== strpos( $recovered, 'wp-block-latest-posts' ), 'Keep the nested paragraph and the one working post list.' );
		$expect( $callbacks === $GLOBALS['wp_filter']['pre_render_block']->callbacks, 'Both temporary filters end with the widget.' );
	} finally {
		remove_filter( 'pre_render_block', $styles, 95 );
	}
	$expect( $html( $invalid ) === '' && strpos( $html( $field['content'] ), 'Sea mist' ) !== false, 'Invalid settings cannot identify a matching archive.' );
	$expect( PortableBlocks::live( '<!-- wp:paragraph {"dropCap":true,} --><p>Sun</p><!-- /wp:paragraph -->' ), 'A broken block must stay editable.' );
	$expect( ! PortableBlocks::live( $paragraph ) && ! PortableBlocks::live( $start . $paragraph . $end ), 'Saved paragraph markup is static.' );
	$expect( PortableBlocks::live( $body ), 'A nested query was hidden by its group.' );
	$expect( PortableBlocks::live( $feed ) && PortableBlocks::live( $start . $feed . $end ), 'Saved child markup concealed a dynamic parent.' );
	$expect( ! PortableBlocks::live( '<!-- wp:coast/label --><p>Plain label</p><!-- /wp:coast/label -->' ), 'A registered, static plugin block lost HTML conversion.' );
	foreach ( array(
		'<!-- wp:heading --><h2>Our harbour</h2><!-- /wp:heading -->',
		'<!-- wp:button --><div><a href="/boat">Boat</a></div><!-- /wp:button -->',
		'<!-- wp:image --><figure><img src="/coast.jpg" alt="Coast" /></figure><!-- /wp:image -->',
		'<!-- wp:cover --><div>' . $paragraph . '</div><!-- /wp:cover -->',
	) as $block ) {
		$expect( ! PortableBlocks::live( $block ), 'A saved core block wrongly requires live output.' );
	}
	foreach ( array(
		'<!-- wp:query --><div>' . $paragraph . '</div><!-- /wp:query -->',
		'<!-- wp:block {"ref":42} /-->',
		'<!-- wp:shortcode -->[news]<!-- /wp:shortcode -->',
		'<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta"}}}} --><p>Bound text</p><!-- /wp:paragraph -->',
		'<!-- wp:coast/unknown-feed /-->',
		'<!-- wp:coast/unknown-feed --><p>Waiting for updates</p><!-- /wp:coast/unknown-feed -->',
		'<!-- wp:sowb/siteorigin-widget-button-widget {"widgetClass":"SiteOrigin_Widget_Button_Widget","widgetData":{"text":"Boat times","url":"/schedule/"}} --><a href="/schedule/">Boat times</a><!-- /wp:sowb/siteorigin-widget-button-widget -->',
		'<!-- wp:navigation {"ref":7} --><nav>Menu</nav><!-- /wp:navigation -->',
		'<!-- wp:cover {"useFeaturedImage":true} --><div>' . $paragraph . '</div><!-- /wp:cover -->',
		'<!-- wp:post-title --><h1>Untitled</h1><!-- /wp:post-title -->',
	) as $block ) {
		$expect( PortableBlocks::live( $paragraph . $block ), 'A live or unavailable block was considered static.' );
	}
	$home = esc_url( get_post_type_archive_link( 'post' ) );
	// A public heading or link cannot stand in for a live article selection
	// if the editor is about to replace the only editable copy.
	$listings = array(
		'SiteOrigin_Widget_Blog_Widget'         => 'posts',
		'SiteOrigin_Widget_Recent_Posts_Widget' => 'recent_query',
		'SiteOrigin_Widget_PostCarousel_Widget' => 'posts',
	);
	$articles = array(
		'grids'      => array( array( 'cells' => 1 ) ),
		'grid_cells' => array(
			array(
				'grid'   => 0,
				'weight' => 1,
			),
		),
		'widgets'    => array(),
	);
	foreach ( $listings as $kind => $key ) {
		$settingsForList       = array(
			'title' => 'Coastal paths',
			$key    => 'post_type=post&posts_per_page=3',
		);
		$articles['widgets'][] = $settingsForList + array(
			'panels_info' => array(
				'class'     => $kind,
				'grid'      => 0,
				'cell'      => 0,
				'widget_id' => wp_generate_uuid4(),
			),
		);
	}
	$journal = $create( '' );
	Admin::single()->save( $journal, $articles );
	$original = Documents::read( $journal );
	$review   = Conversion::describe( $journal );
	$expect( $review['incomplete'] && isset( $review['choices']['refresh'] ), 'A live list must allow a saved-copy refresh while requiring its editable settings.' );
	$expect( is_wp_error( Conversion::run( $journal, 'portable', true ) ) && Documents::read( $journal ) === $original, 'An HTML conversion discarded live article widgets.' );
	try {
		Admin::single()->save( $journal, $original['layout'], 'classic' );
		$expect( false, 'Classic editing discarded a live article collection.' );
	} catch ( InvalidArgumentException $error ) {
		$expect( $error->getMessage() === PortableBlocks::notice() && Documents::read( $journal ) === $original, 'The protected article widgets changed in Classic.' );
	}
	$edition = Conversion::run( $journal, 'block' );
	$expect( ! is_wp_error( $edition ) && $edition && $edition !== $journal, 'An editable Layout block must still be available for live lists.' );
	$pages[] = $edition;
	$next    = Conversion::describe( $edition );
	$expect( count( $next['layout']['widgets'] ) === count( $listings ) && $next['incomplete'] && Documents::read( $journal ) === $original, 'The draft must retain all the article widgets and the HTML-only warning.' );
	foreach ( array( 'WP_Widget_Recent_Posts', 'SiteOrigin_Panels_Widgets_PostLoop' ) as $provider ) {
		$expect( PortableBlocks::liveWidget( $provider, array() ), 'HTML cannot replace a live query from ' . $provider );
	}
	$recent = Widgets::registered( 'SiteOrigin_Widget_Recent_Posts_Widget' );
	if ( $recent && defined( 'SOW_BUNDLE_VERSION' ) ) {
		$minimal  = array( 'title' => 'Island paths' );
		$modern   = version_compare( SOW_BUNDLE_VERSION, '2.0.0-dev', '>=' );
		$expected = $modern ? $minimal : $minimal + array( 'recent_settings' => array() );
		$expect( Compatibility::recentSettings( $recent, $minimal ) === $expected && ! isset( $minimal['recent_settings'] ), 'Only the 1.x provider needs the absent migration section.' );
		$dated = $minimal + array( 'recent_settings' => array( 'date_format' => 'Y-m-d' ) );
		$expect( Compatibility::recentSettings( $recent, $dated ) === $dated, 'The original provider must receive its date settings unchanged.' );
	}
	foreach ( $listings as $kind => $key ) {
		$values = array(
			'title' => 'Coastal paths',
			$key    => 'post_type=post&posts_per_page=3',
		);
		$copy   = Portable::widget( $kind, $values );
		// Bundle 1.x and Premium 1.x install Blog portfolio filters. An
		// extension-controlled collection has no known static destination.
		$filtered = has_filter( 'siteorigin_widgets_posts_selector_query' ) || ( $kind === 'SiteOrigin_Widget_Blog_Widget' && has_filter( 'siteorigin_widgets_blog_query' ) );
		$expect( 1 === substr_count( $copy, 'Coastal paths' ) && ( $filtered ? 0 : 1 ) === substr_count( $copy, 'href="' . $home . '"' ), 'Offer the public index only for an unrestricted ' . $kind );
		$expect( $copy === Portable::widget( $kind, array( $key => 'post_type=post&amp;posts_per_page=3' ) + $values ), 'HTML filtering changed the archive link for ' . $kind );
		$expect( 'Coastal paths' === wp_strip_all_tags( Portable::widget( $kind, array( $key => 'post_type=post&amp;cat=7' ) + $values ) ), 'A filtered category cannot link to the general index.' );
		$values[ $key ] .= '&date_type=specific&date_query={"before":"","after":""}&date_query_relative={"from":{"value":0,"unit":"days"}}';
		$expect( $copy === Portable::widget( $kind, $values ), 'Cleared dates must not change a default listing.' );
		$values[ $key ] = 'post_type=post&cat=7';
		$expect( 'Coastal paths' === wp_strip_all_tags( Portable::widget( $kind, $values ) ), 'A category selection must not point at the general archive.' );
		foreach ( array( 'sowb/widget-block', 'sowb/' . str_replace( '_', '-', strtolower( $kind ) ) ) as $name ) {
			$attrs = array(
				'widgetClass' => $kind,
				'widgetData'  => $values,
			);
			$copy  = $html( get_comment_delimited_block_content( $name, $attrs, '' ) );
			$expect( 'Coastal paths' === wp_strip_all_tags( $copy ), 'Restore the authored heading of a self-closing article list.' );
		}
	}
	$readable = $html( $body );
	$expect( strpos( $readable, 'href="' . $home . '"' ) !== false && false === strpos( $readable, '<!--' ), 'The static copy must use only an archive link.' );
	$expect( false !== strpos( $readable, 'Sea mist' ) && strpos( $readable, 'Sea mist' ) < strpos( $readable, '<a ' ) && strpos( $readable, '<a ' ) < strpos( $readable, 'Sunset' ), 'The archive link moved outside its original location.' );
	$expect( $html( '<!-- wp:latest-posts {"categories":[{"id":7}]} /-->' ) === '' && $html( '<!-- wp:latest-posts {"selectedAuthor":7} /-->' ) === '', 'Filtered lists must not link to unrelated archives.' );
	$expect( $html( '<!-- wp:group {"siteoriginPremium":{"disable_logged_out":true}} --><div>' . $latest . '</div>' . '<!-- /wp:group -->' ) === '', 'A conditional block should leave no link.' );
	$expect( $html( '[toggle_visibility]' . $latest . '[/toggle_visibility]' ) === '', 'A hidden shortcode should leave no link.' );

	$mirror = get_comment_delimited_block_content(
		'siteorigin-premium/mirror',
		array(
			'mirror'   => 'shoreline-walk-test',
			'fallback' => 'A superseded excerpt',
		),
		'<p>Earlier mirror preview</p>'
	);
	$expect( PortableBlocks::live( $mirror ) && $html( $mirror ) === '', 'A saved preview cannot establish that the Mirror is still public.' );
	$requests     = array();
	$mirrorSource = static function ( $result, $attrs, $level ) use ( &$requests ) {
		$requests[] = array( $attrs['mirror'] ?? null, $level, isset( $attrs['fallback'] ) );
		return '<p>Current walk [coast_path]</p>';
	};
	add_filter( 'siteorigin_panels_portable_mirror', $mirrorSource, 100, 3 );
	try {
		$copy = $html( $start . $paragraph . $mirror . '<p>Last ferry</p>' . $end );
		$expect( $requests === array( array( 'shoreline-walk-test', 1, false ) ), 'Consult a public source once and do not pass the old fallback.' );
		$expect( substr_count( $copy, 'Current walk' ) === 1 && strpos( $copy, '[coast_path]' ) === false && strpos( $copy, 'Earlier mirror' ) === false, 'Only a current, inert public copy belongs in a layout.' );
		$expect( strpos( $copy, 'Sea mist' ) < strpos( $copy, 'Current walk' ) && strpos( $copy, 'Current walk' ) < strpos( $copy, 'Last ferry' ), 'Surrounding paragraphs moved.' );
		$expect( PortableBlocks::content( $mirror, Layout::MAX_DEPTH ) === '', 'A Mirror cannot restart the nesting limit.' );
		foreach ( array(
			'<!-- wp:siteorigin-premium/mirror {"mirror":[]} /-->',
			'<!-- wp:siteorigin-premium/mirror {"mirror":"hidden","siteoriginPremium":{"disable_logged_out":true}} /-->',
			'<!-- wp:siteorigin-premium/mirror {"mirror":"bound","metadata":{"bindings":{"mirror":{"source":"core/post-meta"}}}} /-->',
			'<!-- wp:siteorigin-premium/mirror {"fallback":"Old caption"} --><p>Old caption</p><!-- /wp:siteorigin-premium/mirror -->',
		) as $omitted ) {
			$expect( $html( $omitted ) === '' && count( $requests ) === 1, 'A conditional, unbound or missing Mirror acquired public text.' );
		}
	} finally {
		remove_filter( 'siteorigin_panels_portable_mirror', $mirrorSource, 100 );
	}

	$product = get_comment_delimited_block_content(
		'siteorigin-premium/product',
		array(
			'product'  => 987654321,
			'template' => 9,
			'title'    => 'Previous title',
			'url'      => '/old-catalog/',
		),
		'<p>Previous price</p>'
	);
	$expect( PortableBlocks::live( $product ) && $html( $product ) === '', 'A missing product retained a saved offer.' );
	$productCalls   = array();
	$currentProduct = static function ( $result, $attrs, $level ) use ( &$productCalls ) {
		$productCalls[] = array( $attrs, $level );
		return '<p><a href="/current-catalog/">Beach guide</a></p>';
	};
	add_filter( 'siteorigin_panels_portable_product', $currentProduct, 100, 3 );
	try {
		$copy = $html( $paragraph . $product . $paragraph );
		$expect(
			$productCalls === array(
				array(
					array(
						'product'  => 987654321,
						'template' => 9,
					),
					1,
				),
			),
			'The product provider received a stored title or URL.'
		);
		$expect( substr_count( $copy, 'Sea mist' ) === 2 && strpos( $copy, '/current-catalog/' ) !== false && strpos( $copy, 'Previous' ) === false, 'The copy needs its neighbors and a current product link.' );
		set_error_handler(
			static function ( $severity, $message ) {
				throw new RuntimeException( $message );
			},
			E_WARNING
		);
		try {
			foreach ( array( -2, 0, '3.14', '02', '2e3', '+2', '2 ', true, false, array( 'id' => 2 ), '123456789123456789123456' ) as $id ) {
				$invalidProduct = get_comment_delimited_block_content( 'siteorigin-premium/product', array( 'product' => $id ), '<p>Earlier offer</p>' );
				$expect( ! $html( $invalidProduct ) && count( $productCalls ) === 1, 'An invalid product ID selected a different product.' );
			}
		} finally {
			restore_error_handler();
		}
		$expect( PortableBlocks::content( $product, Layout::MAX_DEPTH ) === '' && count( $productCalls ) === 1, 'A nested product bypassed the shared limit.' );
	} finally {
		remove_filter( 'siteorigin_panels_portable_product', $currentProduct, 100 );
	}

	// Old Widgets Bundle blocks can hold the public fields in the comment alone.
	$button   = '{"widgetClass":"SiteOrigin_Widget_Button_Widget","widgetData":{"text":"Harbour trips","url":"https://example.org/ferry/"},"widgetMarkup":"Stale preview"}';
	$generic  = '<!-- wp:sowb/widget-block ' . $button . ' /-->';
	$specific = '<!-- wp:sowb/siteorigin-widget-button-widget ' . $button . ' /-->';
	$withBody = '<!-- wp:sowb/siteorigin-widget-button-widget ' . $button . ' --><a href="/old/">Original link</a><!-- /wp:sowb/siteorigin-widget-button-widget -->';
	$registry = WP_Block_Type_Registry::get_instance();
	foreach ( array( $generic, $specific, str_replace( '"widgetClass":"SiteOrigin_Widget_Button_Widget",', '', $specific ) ) as $savedBlock ) {
		$nested = $start . $paragraph . $savedBlock . '<p>Departures</p>' . $end;
		$text   = $html( $nested );
		$expect( substr_count( $text, 'Harbour trips' ) === 1 && strpos( $text, 'https://example.org/ferry/' ) !== false, 'The earlier block lost its saved button link.' );
		$expect( strpos( $text, 'Sea mist' ) < strpos( $text, 'Harbour trips' ) && strpos( $text, 'Harbour trips' ) < strpos( $text, 'Departures' ) && strpos( $text, 'Stale preview' ) === false, 'The fallback lost its position or trusted a preview.' );
		if ( ! $registry->is_registered( parse_blocks( $savedBlock )[0]['blockName'] ) ) {
			$expect( substr_count( $display( $nested ), 'Harbour trips' ) === 1, 'A missing block provider left a gap in the public page.' );
		}
	}
	$expect( strpos( $html( $withBody ), 'Original link' ) !== false && strpos( $html( $withBody ), 'Harbour trips' ) === false, 'Saved HTML takes precedence over an inferred link.' );
	$lookups = 0;
	add_shortcode(
		'so_ferry_url',
		static function () use ( &$lookups ) {
			++$lookups;
			return '/my-bookings/';
		}
	);
	try {
		foreach ( array( '[so_ferry_url]', '[so_ferry_url route=&quot;bay&quot; /]', '/visit/[so_ferry_url]/', '/tickets/?id=[old_provider]', '[coast-map numéro="7"]' ) as $token ) {
			$expect( Portable::destination( $token ) === '', 'A copy must not guess where a dynamic link goes.' );
			if ( ! function_exists( 'siteorigin_widgets_render_fallback' ) ) {
				$block = str_replace( 'https://example.org/ferry/', substr( wp_json_encode( $token ), 1, -1 ), $specific );
				$copy  = $html( $block );
				$expect( strpos( $copy, 'Harbour trips' ) !== false && strpos( $copy, 'href=' ) === false, 'A dynamic button lost its text or gained an invented link.' );
			}
		}
		$expect( $lookups === 0, 'Preparing saved button content should never resolve a visitor-specific URL.' );
	} finally {
		remove_shortcode( 'so_ferry_url' );
	}
	foreach ( array( 'https://[2001:db8::2]/', '/?filters[location][country]=za&tags[]=walks', '/?day[monday]=no', '/visit/%5Bpier%5D' ) as $direct ) {
		$expect( Portable::destination( $direct ) === $direct, 'An ordinary URL with brackets should remain available.' );
	}
	$hiddenGroup = '<!-- wp:group {"siteoriginPremium":{"disable_logged_out":true}} --><div>' . $specific . '</div><!-- /wp:group -->';
	foreach ( array(
		$hiddenGroup,
		'[toggle_visibility]' . $specific . '[/toggle_visibility]',
		str_replace( '"text":', '"siteoriginPremium":{"disable_logged_in":true},"text":', $specific ),
		str_replace( '"text":', '"style":{"disable_widget":true},"text":', $withBody ),
		str_replace( 'SiteOrigin_Widget_Button_Widget', 'SiteOrigin_Widget_Editor_Widget', $specific ),
		str_replace( 'sowb/widget-block', 'sowb/unrelated', $generic ),
		str_replace( 'SiteOrigin_Widget_Button_Widget', 'Company_Button', $generic ),
	) as $excluded ) {
		$expect( ! trim( wp_strip_all_tags( $html( $excluded ) ) ), 'An unrelated or restricted widget acquired a public copy.' );
	}
	if ( ! $registry->is_registered( 'sowb/siteorigin-widget-button-widget' ) ) {
		$expect( strpos( $display( $hiddenGroup ), 'Harbour trips' ) === false, 'A hidden ancestor must also guard the live page.' );
		$expect( strpos( $display( $withBody ), 'Original link' ) !== false && strpos( $display( $withBody ), 'Harbour trips' ) === false, 'An existing saved link changed without the provider.' );
		register_block_type(
			'coast/embedded',
			array(
				'render_callback' => static function () use ( $display, $specific ) {
					return $display( $specific );
				},
			)
		);
		try {
			$expect( substr_count( $display( '<!-- wp:coast/embedded /-->' . $specific ), 'Harbour trips' ) === 2, 'A nested render detached its parent’s fallback before the next sibling.' );
			$expect( strpos( do_blocks( $specific ), 'Harbour trips' ) === false, 'A Page Builder fallback leaked into an independent post.' );
		} finally {
			unregister_block_type( 'coast/embedded' );
		}
		register_block_type( 'sowb/siteorigin-widget-button-widget', array( 'render_callback' => '__return_empty_string' ) );
		try {
			$expect( strpos( $display( $specific ), 'Harbour trips' ) === false, 'A registered provider can intentionally return empty output.' );
		} finally {
			unregister_block_type( 'sowb/siteorigin-widget-button-widget' );
		}
	}
	$expect( strpos( $html( $specific . $latest ), 'Harbour trips' ) !== false && strpos( $html( $specific . $latest ), $home ) !== false, 'Recover each sibling using its own fallback.' );

	$mode = 'page';
	$expect( $html( $latest ) === '', 'A site without an assigned archive has no matching link.' );
	$archive = $create( '' );
	$expect( $html( $latest ) === '', 'A draft archive must not be linked.' );
	wp_update_post(
		array(
			'ID'          => $archive,
			'post_status' => 'private',
		)
	);
	$expect( $html( $latest ) === '', 'A private archive must not be linked.' );
	wp_update_post(
		array(
			'ID'            => $archive,
			'post_status'   => 'publish',
			'post_password' => 'local-only',
		)
	);
	$expect( $html( $latest ) === '', 'A password-protected archive must not be linked.' );
	wp_update_post(
		array(
			'ID'            => $archive,
			'post_password' => '',
		)
	);
	$href = 'href="' . esc_url( get_permalink( $archive ) ) . '"';
	$expect( strpos( $html( $latest ), $href ) !== false, 'The link missed the assigned public archive.' );
	update_post_meta(
		$archive,
		'siteorigin_premium_meta',
		array(
			'toggle_visibility' => array(
				'target' => 'content',
				'action' => 'disable_logged_out',
			),
		)
	);
	$expect( $html( $latest ) === '', 'A restricted archive was linked.' );
	delete_post_meta( $archive, 'siteorigin_premium_meta' );

	$id       = $create( $body );
	$raw      = get_post_field( 'post_content', $id, 'raw' );
	$baseline = $renders;
	$review   = Conversion::describe( $id );
	$expect( isset( $review['warnings']['live-block'] ) && $review['source'] === 'content', 'The original document needs a live-content warning.' );
	$copy = Conversion::run( $id, 'builder' );
	$expect( ! is_wp_error( $copy ) && $copy && $copy !== $id, 'Conversion to a separate Builder draft failed.' );
	$pages[] = $copy;
	$saved   = Documents::read( $copy );
	$widget  = $saved['layout']['widgets'][0];
	$expect( Layout::info( $widget )['class'] === 'WP_Widget_Block' && $widget['content'] === $raw, 'The live WordPress block document was altered.' );
	$expect( ! Sources::secondary( $copy ) && false !== strpos( $saved['content'], $href ) && false === strpos( $saved['content'], '<!--' ), 'The readable copy is not an independent, inactive fallback.' );
	$review = Conversion::describe( $copy );
	$expect( isset( $review['warnings']['live-block'] ) && $review['incomplete'], 'A paragraph concealed a missing query.' );
	$expect( is_wp_error( Conversion::run( $copy, 'portable', true ) ) && Documents::read( $copy ) === $saved, 'A static conversion discarded the live source.' );
	try {
		Admin::single()->save( $copy, $saved['layout'], 'classic' );
		$expect( false, 'The Classic editor silently discarded a live block.' );
	} catch ( InvalidArgumentException $error ) {
		$expect( $error->getMessage() === PortableBlocks::notice() && Documents::read( $copy ) === $saved, 'The Classic editor changed a protected block.' );
	}
	$nested                                       = $saved['layout'];
	$nested['widgets'][0]['panels_info']['class'] = 'SiteOrigin_Panels_Widgets_Layout';
	$nested['widgets'][0]['panels_data']          = $saved['layout'];
	$expect( PortableBlocks::contains( $nested ), 'A nested layout bypassed the check.' );
	$block = Conversion::run( $copy, 'block' );
	$expect( ! is_wp_error( $block ) && $block && $block !== $copy, 'A live block must still allow a separate, editable Layout draft.' );
	$pages[] = $block;
	$node    = parse_blocks( get_post_field( 'post_content', $block, 'raw' ) )[0];
	$expect( $node['attrs']['panelsData']['widgets'][0]['content'] === $raw && false !== strpos( $node['innerHTML'], $href ), 'The Layout block lost its live source or the fallback link.' );
	$expect( $baseline === $renders && get_post_field( 'post_content', $id, 'raw' ) === $raw, 'Reading or copying a layout executed the query or changed its source.' );
	$source = $create( $feed );
	$before = Documents::read( $source );
	$draft  = Conversion::run( $source, 'builder' );
	$expect( ! is_wp_error( $draft ) && $draft && $draft !== $source, 'The plugin document needs an editable draft.' );
	$pages[] = $draft;
	$stored  = Documents::read( $draft );
	$review  = Conversion::describe( $draft );
	$expect( isset( $review['warnings']['live-block'] ) && is_wp_error( Conversion::run( $draft, 'portable', true ) ), 'A plugin placeholder became the entire document.' );
	$expect( $stored['layout']['widgets'][0]['content'] === $feed && strpos( $stored['content'], 'Tide table' ) !== false, 'The editable source and readable fallback must coexist.' );
	$expect( ! $visits && $stored === Documents::read( $draft ) && $before === Documents::read( $source ), 'The review ran a block provider or changed the page.' );
	unregister_block_type( 'coast/tides' );
	$expect( PortableBlocks::live( $feed ) && is_wp_error( Conversion::run( $draft, 'portable', true ) ), 'A temporarily unavailable plugin lost the protection of its block source.' );
} finally {
	foreach ( array( 'coast/tides', 'coast/label' ) as $name ) {
		if ( WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
			unregister_block_type( $name );
		}
	}
	remove_filter( 'siteorigin_panels_settings', $settings, 99 );
	remove_filter( 'pre_option_show_on_front', $front );
	remove_filter( 'pre_option_page_for_posts', $target );
	remove_filter( 'pre_render_block', $count, 1 );
	foreach ( array_reverse( $pages ) as $id ) {
		wp_delete_post( $id, true );
	}
}
WP_CLI::success( "$checks portable block checks passed." );
