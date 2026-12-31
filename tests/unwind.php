<?php
/** Image format reads must never alter the saved copy or consume a native image. */
use SiteOrigin\Panels\BlockCopies;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Mirror;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\Unwind;
use SiteOrigin\Panels\UnwindLinks;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable local WordPress installation.' );
}
$checks = 0;
$expect = static function ( $condition, $reason ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $reason );
	}
	++$checks;
};
$id     = wp_insert_post(
	array(
		'post_type'   => 'post',
		'post_status' => 'draft',
		'post_title'  => 'Trail photo ' . wp_generate_uuid4(),
	),
	true
);
$expect( is_int( $id ) && $id > 0, 'Created an Image format post.' );
$earlier         = $GLOBALS['post'] ?? null;
$format          = 'image';
$terms           = static function ( $current, $object, $taxonomy ) use ( $id, &$format ) {
	return $id === $object && 'post_format' === $taxonomy ? array( (object) array( 'slug' => 'post-format-' . $format ) ) : $current;
};
$theme           = static function () {
	return 'siteorigin-unwind';
};
$path            = home_url( '/images/lighthouse.jpg' );
$widget          = '<a href="/coast/"><img src="' . esc_url( $path ) . '" alt="Lighthouse"></a><p>At the headland.</p>';
$data            = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(
		array(
			'panels_info' => array(
				'class' => 'WP_Widget_Custom_HTML',
				'grid'  => 0,
				'cell'  => 0,
				'id'    => 0,
			),
			'content'     => $widget,
		),
	),
);
$classic         = Portable::layout( $data );
$layout          = serialize_block( Blocks::block( $data ) );
$native          = '<!-- wp:image {"caption":{},"id":711} --><figure><img src="/shore.jpg" alt="Shore"></figure><!-- /wp:image -->';
$post            = get_post( $id );
$GLOBALS['post'] = $post;
$pages           = static function ( $source ) use ( $post ) {
	$post->post_content = $source;
	return Unwind::pages( array( $source ), $post )[0];
};
add_filter( 'get_the_terms', $terms, 10, 3 );
add_filter( 'template', $theme );
try {
	$expect( false !== strpos( $classic, $path ), 'The generated copy contains the linked image.' );
	$label = '<span>' . esc_html__( 'Open link', 'siteorigin-panels' ) . '</span>';
	$image = '<img src="/headland.jpg" alt="Coast">';
	$link  = '<a href="/walk/">' . $image . '</a>';
	$plain = '<h3>Along the cliffs</h3>';
	$once  = '<a href="/walk/">' . $image . $label . '</a>';
	$expect( Unwind::label( $link . $plain . $link ) === $once . $plain . $link, 'Only the first picture can lose its visible anchor.' );
	$expect( Unwind::label( $once ) === $once, 'A refreshed link cannot receive a second label.' );
	$spaced = "<a class='next' href=\"/next/\">\n" . $image . " \t</a>";
	$expect( Unwind::label( $spaced ) === str_replace( $image, $image . $label, $spaced ), 'Keep whitespace and attributes intact.' );
	foreach ( array(
		$plain,
		$image . $link,
		'<a name="trail">' . $image . '</a>',
		'<a title="href=test">' . $image . '</a>',
		'<a href="">' . $image . '</a>',
		'<a href="/walk/">' . $image . 'On foot</a>',
		'<a href="/walk/">On foot' . $image . '</a>',
		'<a href="/walk/">' . $image,
		'<!-- ' . $link . ' -->',
		esc_html( $link ),
	) as $original ) {
		$expect( $original === Unwind::label( $original ), 'Only a linked first image without a visible label needs help.' );
	}
	$mirror  = new Mirror( $data );
	$labeled = $mirror->html( $id );
	$expect( substr_count( $labeled, $label ) === 1 && str_replace( $label, '', $labeled ) === $classic, 'Classic adds one short link to the copy alone.' );
	$expect( $mirror->html() === $classic, 'The same mirror can supply a second document.' );
	$expect( Unwind::imagePost( $id ) && ! Unwind::imagePost( $id, 'standard' ) && ! Unwind::imagePost( 0, 'image', 'page' ), 'An explicit request format takes precedence.' );
	$expect( ! Unwind::imagePost( 0 ) && Unwind::imagePost( 0, 'image', 'post' ), 'No implicit use of the current loop.' );
	$blank    = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $data ), '' );
	$group    = '<!-- wp:group -->' . $blank . $native . '<!-- /wp:group -->';
	$save     = static function ( $body, $format, $target ) {
		$prepared = (object) array(
			'ID'           => $target,
			'post_type'    => 'post',
			'post_content' => $body,
		);
		$request  = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$request->set_param( 'content', $body );
		if ( null !== $format ) {
			$request->set_param( 'format', $format );
		}
		return Blocks::check( $prepared, $request );
	};
	$prepared = $save( $group, 'image', 0 );
	$expect( ! is_wp_error( $prepared ) && ( $prepared->_siteorigin_unwind_format ?? '' ) === 'image', 'Preserve the submitted format through the REST preparation step.' );
	$node = parse_blocks( $prepared->post_content )[0]['innerBlocks'][0];
	$expect( false !== strpos( $prepared->post_content, $native ) && $node['innerHTML'] === $labeled && $node['attrs']['contentPreview'] === $labeled, 'A new nested Layout has the same preview and saved text. The native image stays intact.' );
	$explicit = $save( $blank, 'standard', $id );
	$expect( parse_blocks( $explicit->post_content )[0]['innerHTML'] === $classic, 'A simultaneous switch away from Image takes effect on this write.' );
	$existing = $save( $group, null, $id );
	$expect( $existing->post_content === $prepared->post_content, 'Partial saves use the actual format for this document.' );
	$stored = Blocks::post(
		array(
			'post_content' => wp_slash( $blank ),
			'post_type'    => 'post',
		),
		array( 'ID' => $id )
	);
	$expect( parse_blocks( wp_unslash( $stored['post_content'] ) )[0]['innerHTML'] === $labeled, 'A direct WordPress insert uses the same static copy.' );
	$first    = serialize_block( Blocks::block( $data, array(), false, true ) );
	$bundle   = '<!-- wp:sowb/widget-block -->' . $link . '<!-- /wp:sowb/widget-block -->';
	$break    = '<!-- wp:nextpage --><!--nextpage--><!-- /wp:nextpage -->';
	$rechecks = array(
		$layout . $native                    => $first . $native,
		$native . $layout                    => $native . $layout,
		$layout . $layout                    => $first . $layout,
		$bundle . $layout                    => $bundle . $first,
		$layout . $bundle                    => $first . $bundle,
		$native . $layout . $break . $layout => $native . $layout . $break . $first,
		'<!-- wp:group -->' . $native . $bundle . $layout . '<!-- /wp:group -->' => '<!-- wp:group -->' . $native . $bundle . $layout . '<!-- /wp:group -->',
		'<!-- wp:group -->' . $link . $layout . '<!-- /wp:group -->' => '<!-- wp:group -->' . $link . $layout . '<!-- /wp:group -->',
	);
	foreach ( $rechecks as $source => $expected ) {
		$refresh = new BlockCopies( $source, false, false, null, $id );
		$expect( $refresh->html() === $expected, 'Honor the first permanent image on each page without changing siblings.' );
		$repeat = new BlockCopies( $expected, false, false, null, $id );
		$expect( $repeat->html() === $expected, 'A second refresh leaves the same document.' );
	}
	$withNative = $save( '<!-- wp:group -->' . $native . $blank . '<!-- /wp:group -->', null, $id );
	$expect( false === strpos( $withNative->post_content, $label ) && parse_blocks( $withNative->post_content )[0]['innerBlocks'][1]['innerHTML'] === $classic, 'The native picture occupies the first slot on a new save.' );
	$batch  = parse_blocks( '<!-- wp:group -->' . $layout . '<!-- /wp:group -->' . $break . $layout . $layout );
	$edited = ( new UnwindLinks() )->apply( $batch, 2 );
	$expect( $edited[0] === $batch[0] && $edited[2]['innerHTML'] === $labeled && $edited[3] === $batch[3], 'A top-level edit after a Group and page break affects only its own Layout.' );
	$expect( $batch === ( new UnwindLinks() )->apply( $batch, 3 ), 'A preceding image on this page leaves the next link alone.' );
	$hidden = new BlockCopies( $layout, true, false, null, $id );
	$expect( parse_blocks( $hidden->html() )[0]['innerHTML'] === '', 'No part of the link may appear in a hidden copy.' );
	foreach ( array( 'siteorigin-corp', 'siteorigin-north', 'vantage' ) as $parent ) {
		$parentTheme = static function () use ( $parent ) {
			return $parent;
		};
		add_filter( 'template', $parentTheme, 99 );
		try {
			$expect( Unwind::imagePost( $id ) && $mirror->html( $id ) === $labeled, 'Keep a destination in the copy under ' . $parent );
			$expect( false === stripos( $pages( $layout ), '<img' ), 'Leave this picture to its renderer under ' . $parent );
		} finally {
			remove_filter( 'template', $parentTheme, 99 );
		}
	}
	$otherTheme = static function () {
		return 'twentytwentyfive';
	};
	add_filter( 'template', $otherTheme, 99 );
	try {
		$expect( ! Unwind::imagePost( $id ) && $mirror->html( $id ) === $classic, 'Switching themes cannot persist a stale copy preference.' );
	} finally {
		remove_filter( 'template', $otherTheme, 99 );
	}
	foreach ( array( $layout, $native . $layout, $layout . $native, '<!-- wp:group -->' . $layout . $native . $layout . '<!-- /wp:group -->' ) as $source ) {
		$read = $pages( $source );
		$expect( false === stripos( $read, '<img' ) || false !== strpos( $read, $native ), 'Only a native image can lead the post.' );
		$expect( substr_count( $read, '<img' ) === substr_count( $source, $native ), 'The active renderer owns each Layout image.' );
		$expect( $read === $pages( $source ), 'Two raw reads in the same loop agree.' );
		$expect( $source === Unwind::restore( $read ), 'An extension still receives every original byte.' );
		$body = Unwind::restore( str_replace( '<img src="/shore.jpg" alt="Shore">', '', $read ) );
		$expect( $body === str_replace( '<img src="/shore.jpg" alt="Shore">', '', $source ), 'The theme can remove the chosen image without affecting a sibling.' );
		$expect( $post->post_content === $source, 'The post source stays intact.' );
	}
	$changed = str_replace( $classic, str_replace( 'headland', 'harbour', $classic ), $layout );
	$expect( $changed !== $layout && $changed === $pages( $changed ), 'Keep fallback HTML edited by another tool.' );
	$broken = str_replace( '<!-- /wp:' . Editor::BLOCK . ' -->', '', $layout );
	$expect( $broken !== $layout && $broken === $pages( $broken ), 'Keep incomplete markup.' );
	$invalid = get_comment_delimited_block_content(
		Editor::BLOCK,
		array(
			'contentPreview' => $classic,
			'panelsData'     => 'missing',
		),
		$classic
	);
	$expect( $invalid === $pages( $invalid ), 'A damaged layout depends on its copy.' );
	$type     = WP_Block_Type_Registry::get_instance()->get_registered( Editor::BLOCK );
	$callback = $type->render_callback;
	try {
		$type->render_callback = null;
		$expect( $layout === $pages( $layout ), 'A disabled Layout renderer leaves the copy available.' );
	} finally {
		$type->render_callback = $callback;
	}
	$format = 'video';
	$expect( $layout === $pages( $layout ), 'An unrelated post format keeps its original content.' );
	$format = 'image';
	$expect( $classic === $pages( $classic ), 'Matching HTML by itself does not make a Classic page.' );
	update_post_meta( $id, 'panels_data', wp_slash( $data ) );
	$copy = $pages( $classic );
	$expect( false === stripos( $copy, '<img' ) && false !== strpos( $copy, 'At the headland.' ), 'Classic keeps the caption and defers the live picture.' );
	$expect( $classic === Unwind::restore( $copy ), 'A late Classic veto can still display the saved linked picture.' );
	$other           = clone $post;
	$other->ID       = 0;
	$GLOBALS['post'] = $other;
	$expect( $copy === Unwind::restore( $copy ), 'Only the same post can restore a picture.' );
	$GLOBALS['post'] = $post;
	$renderer        = array( Plugin::single(), 'generate_post_content' );
	$priority        = has_filter( 'the_content', $renderer );
	$expect( false !== $priority, 'Classic is active.' );
	remove_filter( 'the_content', $renderer, $priority );
	try {
		$expect( $classic === $pages( $classic ), 'With the Classic renderer switched off the theme owns the image.' );
	} finally {
		add_filter( 'the_content', $renderer, $priority );
	}
} finally {
	remove_filter( 'get_the_terms', $terms );
	remove_filter( 'template', $theme );
	$GLOBALS['post'] = $earlier;
	wp_delete_post( $id, true );
}
WP_CLI::success( $checks . ' Image format and saved copy checks.' );
