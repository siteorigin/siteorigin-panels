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

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Run on a disposable WordPress installation as an administrator.' );
}

$checks    = 0;
$expect    = static function ( $ok, $note ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $note );
	}
	++$checks;
};
$pages     = array();
$create    = static function ( string $content ) use ( &$pages ) {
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
$archive   = 0;
$mode      = 'posts';
$front     = static function () use ( &$mode ) {
	return $mode;
};
$target    = static function () use ( &$archive ) {
	return $archive;
};
$renders   = 0;
$count     = static function ( $result, $block ) use ( &$renders ) {
	if ( $result === null && 'core/latest-posts' === ( $block['blockName'] ?? '' ) ) {
		++$renders;
	}
	return $result;
};
$settings  = static function ( $options ) {
	$options['copy-content'] = true;
	return $options;
};
$html      = static function ( $body ) {
	return Portable::widget( 'WP_Widget_Block', array( 'content' => $body ) );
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
	$home     = esc_url( get_post_type_archive_link( 'post' ) );
	$readable = $html( $body );
	$expect( strpos( $readable, 'href="' . $home . '"' ) !== false && false === strpos( $readable, '<!--' ), 'The static copy must use only an archive link.' );
	$expect( false !== strpos( $readable, 'Sea mist' ) && strpos( $readable, 'Sea mist' ) < strpos( $readable, '<a ' ) && strpos( $readable, '<a ' ) < strpos( $readable, 'Sunset' ), 'The archive link moved outside its original location.' );
	$expect( $html( '<!-- wp:latest-posts {"categories":[{"id":7}]} /-->' ) === '' && $html( '<!-- wp:latest-posts {"selectedAuthor":7} /-->' ) === '', 'Filtered lists must not link to unrelated archives.' );
	$expect( $html( '<!-- wp:group {"siteoriginPremium":{"disable_logged_out":true}} --><div>' . $latest . '</div>' . '<!-- /wp:group -->' ) === '', 'A conditional block should leave no link.' );
	$expect( $html( '[toggle_visibility]' . $latest . '[/toggle_visibility]' ) === '', 'A hidden shortcode should leave no link.' );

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
