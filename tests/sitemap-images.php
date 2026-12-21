<?php
/** Use saved, disposable pages so real provider callbacks can load the same post by ID. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Compatibility;
use SiteOrigin\Panels\ImageSitemaps;
use SiteOrigin\Panels\Seo;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local WordPress site as an administrator.' );
}
$checks = 0;
$expect = static function ( $ok, $why ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $why );
	}
	++$checks;
};
$ids    = array();
$seed   = static function ( $body, $fields = array() ) use ( &$ids ) {
	$id = wp_insert_post(
		$fields + array(
			'post_type'   => 'page',
			'post_title'  => 'Coastal map',
			'post_status' => 'publish',
		),
		true
	);
	if ( ! $id || is_wp_error( $id ) ) {
		throw new RuntimeException( 'Failed to create a sitemap fixture.' );
	}
	$ids[] = $id;
	if ( Blocks::storePrepared( $id, $body ) !== $id ) {
		throw new RuntimeException( 'Failed to prepare a sitemap fixture.' );
	}
	return $id;
};
$image  = includes_url( 'images/media/default.png' );
$other  = includes_url( 'images/media/audio.png' );
$old    = home_url( '/archive/previous.jpg' );
$make   = static function ( $content ) {
	return array(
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
				),
				'content'     => $content,
			),
		),
	);
};
$photo  = '<img src="' . esc_url( $image ) . '" alt="Cliff">';
$doc    = $make( $photo );
$native = '<!-- wp:image {"custom":{}} --><figure><img src="' . esc_url( $other ) . '" alt="Trail"></figure><!-- /wp:image -->';
$entry  = static function ( $url ) {
	return '<image:image><image:loc><![CDATA[' . $url . ']]></image:loc><image:title>Existing caption</image:title></image:image>';
};
$prefix = '<url><loc>' . esc_xml( home_url( '/walk/' ) ) . '</loc>';
try {
	$plain      = $seed( $native );
	$classic    = $seed( 'No image in this old mirror.' );
	$locked     = $seed( 'Password', array( 'post_password' => 'coast' ) );
	$restricted = $seed( 'Members' );
	foreach ( array( $classic, $locked, $restricted ) as $id ) {
		update_post_meta( $id, 'panels_data', wp_slash( $doc ) );
	}
	update_post_meta(
		$restricted,
		'siteorigin_premium_meta',
		array(
			'toggle_visibility' => array(
				'target' => 'content',
				'action' => 'disable_logged_out',
			),
		)
	);
	$mirror                            = Blocks::block( $doc );
	$copy                              = '<div class="so-content"><img src="' . esc_url( $old ) . '" alt=""></div>';
	$mirror['attrs']['contentPreview'] = $copy;
	$mirror['innerHTML']               = $copy;
	$mirror['innerContent']            = array( $copy );
	$block                             = serialize_block( $mirror );
	$body                              = $native . "\n" . $block;
	$changed                           = $seed( $body );
	$twice                             = $seed( $block . $block );
	$early                             = ImageSitemaps::withoutMirrors( $body );
	$expect( strpos( $early, $native . "\n" ) === 0 && strpos( $early, '<img src="' . esc_url( $old ) ) === false, 'A saved snapshot supplied a stale URL or changed a native sibling.' );
	$edited = str_replace( $copy, '<p>Manual replacement</p>' . $copy, $body );
	$expect( ImageSitemaps::withoutMirrors( $edited ) === $edited && ImageSitemaps::withoutMirrors( $native ) === $native, 'Unrecognized content changed in the raw HTML pass.' );
	$expect( Seo::images( array(), $twice ) === array( array( 'src' => $image ) ), 'Repeated Layout media was counted twice.' );
	$expect( get_post_field( 'post_content', $changed, 'raw' ) === $body, 'A sitemap request changed stored content.' );

	$one   = array(
		'src'   => $image,
		'title' => 'View',
	);
	$two   = array(
		'src'   => $image,
		'title' => 'On the path',
	);
	$items = array( $one, $one, $two );
	ImageSitemaps::rankContent( '', $twice );
	$expect( array_values( ImageSitemaps::rankImages( $items, $twice ) ) === array( $one, $two ), 'Only identical provider entries should be removed.' );
	$expect( ImageSitemaps::rankImages( $items, $twice ) === $items, 'A later scan inherited a previous post.' );
	ImageSitemaps::rankContent( '', $plain );
	$expect( ImageSitemaps::rankImages( $items, $plain ) === $items, 'A provider list changed without a Layout.' );

	$prior           = array( $other );
	$row             = (object) array( 'ID' => $classic );
	$beforePost      = $GLOBALS['post'] ?? null;
	$beforeQuery     = $_GET;
	$GLOBALS['post'] = get_post( $classic );
	$_GET['post']    = (string) $classic;
	set_error_handler(
		static function ( $severity, $message ) {
			throw new RuntimeException( $message );
		},
		E_WARNING
	);
	try {
		foreach ( array( $classic . '.0', $classic . 'e0', '000', '+' . $classic, ' ' . $classic, true, (string) PHP_INT_MAX . '2', array( $classic ) ) as $invalid ) {
			$expect( Seo::media( 'Original', $invalid ) === 'Original' && Seo::analysis( 'Original', $invalid ) === 'Original', 'A broken post reference selected a different document.' );
			$expect( Seo::images( array(), $invalid ) === array() && ImageSitemaps::rankContent( 'Original', $invalid ) === 'Original', 'A non-ID selected an image from the loop.' );
			$expect( ImageSitemaps::classicImages( $prior, (object) array( 'ID' => $invalid ) ) === $prior && ImageSitemaps::xmlImages( $prefix, $invalid ) === $prefix, 'A scheduled scan indexed an invalid reference.' );
			ImageSitemaps::rankContent( '', $classic );
			$expect( ImageSitemaps::rankImages( $items, $invalid ) === $items, 'An invalid list context reused an earlier image decision.' );
		}
		$expect( strpos( Seo::analysis( 'Original' ), 'Cliff' ) !== false, 'An older SEOPress callback lost the selected post.' );
		$_GET['post'] = (string) PHP_INT_MAX . '9';
		$expect( Seo::analysis( 'Original' ) === 'Original', 'An overflowing editor parameter should leave content unchanged.' );
		foreach ( array( get_post( $classic ), '00' . $classic, $row ) as $reference ) {
			$expect( strpos( Seo::media( '', $reference ), $image ) !== false && strpos( Seo::analysis( '', $reference ), 'Cliff' ) !== false, 'A supported provider reference was dropped.' );
		}
	} finally {
		restore_error_handler();
		$GLOBALS['post'] = $beforePost;
		$_GET            = $beforeQuery;
	}
	$expect( ImageSitemaps::classicImages( $prior, $row ) === array( $other, $image ), 'A partial scheduled scan missed an old classic image.' );
	$expect( ImageSitemaps::classicImages( array( $image ), $row ) === array( $image ), 'A mirrored classic image was repeated.' );
	$expect( ImageSitemaps::classicImages( $prior, get_post( $changed ) ) === $prior, 'A rendered block was processed twice.' );
	foreach ( array( $locked, $restricted, $plain ) as $id ) {
		$expect( ImageSitemaps::classicImages( $prior, (object) array( 'ID' => $id ) ) === $prior && ImageSitemaps::xmlImages( $prefix, $id ) === $prefix, 'A restricted or unrelated page supplied images.' );
	}
	$visible = $seed( '' );
	$extra   = '<img hidden src="/hidden.jpg"><img style="display: none;" src="/empty.jpg"><img style="visibility:hidden" src="/secret.jpg"><img src="placeholder.png">';
	$root    = wp_parse_url( home_url() );
	$origin  = $root['scheme'] . '://' . $root['host'] . ( isset( $root['port'] ) ? ':' . $root['port'] : '' );
	update_post_meta( $visible, 'panels_data', wp_slash( $make( $extra . '<img src="/root.jpg">' ) ) );
	$expect( array_column( Seo::images( array(), $visible ), 'src' ) === array( $origin . '/root.jpg' ), 'Hidden images, bare file names or root-relative URLs were misread.' );

	$first    = $prefix . $entry( $image ) . '</url>';
	$xml      = $first . $prefix . $entry( $other );
	$combined = ImageSitemaps::xmlImages( $xml, $classic );
	$expect( strpos( $combined, $xml ) === 0 && substr_count( $combined, $image ) === 2, 'An earlier URL in this sitemap swallowed the next page’s image.' );
	$expect( ImageSitemaps::xmlImages( $combined, $classic ) === $combined, 'A repeated XML filter duplicated an image.' );
	$expect( ImageSitemaps::xmlImages( $prefix . $entry( $image ), $classic ) === $prefix . $entry( $image ), 'Core image metadata was rewritten.' );
	if ( isset( $root['port'] ) ) {
		$without  = str_replace( ':' . $root['port'] . '/', '/', $image );
		$repaired = ImageSitemaps::xmlImages( $prefix . $entry( $without ), $classic );
		$expect( substr_count( $repaired, '<image:loc>' ) === 1 && strpos( $repaired, $image ) !== false && strpos( $repaired, 'Existing caption' ) !== false, 'Image port or caption was lost.' );
	}
	$rewrite = static function ( $url ) use ( $other, $image ) {
		return $url === $image ? $other . '?size=small' : '';
	};
	add_filter( 'seopress_sitemaps_single_img_url', $rewrite );
	try {
		$clean = ImageSitemaps::xmlImages( $prefix, $changed );
		$expect( $clean === $prefix . '<image:image><image:loc>' . esc_xml( $other ) . '</image:loc></image:image>', 'A removed or rewritten SEOPress entry was restored.' );
	} finally {
		remove_filter( 'seopress_sitemaps_single_img_url', $rewrite );
	}
	update_post_meta( $classic, '_seopress_robots_imageindex', 'yes' );
	$expect( ImageSitemaps::xmlImages( $prefix, $classic ) === $prefix, 'The per-page image exclusion was ignored.' );
	delete_post_meta( $classic, '_seopress_robots_imageindex' );

	$providers = Compatibility::seo();
	if ( $providers['yoast'] ) {
		$parser = new WPSEO_Sitemap_Image_Parser();
		$urls   = array_column( $parser->get_images( get_post( $changed ) ), 'src' );
		$expect( count( $urls ) === 2 && in_array( $image, $urls, true ) && in_array( $other, $urls, true ), 'Yoast retained the pre-migration media path.' );
	}
	if ( $providers['rankMath'] ) {
		$parser = new RankMath\Sitemap\Image_Parser();
		$expect( array_column( $parser->get_images( get_post( $twice ) ), 'src' ) === array( $image ), 'Rank Math duplicated a repeated photo.' );
	}
	if ( $providers['seopress'] ) {
		$result = apply_filters( 'seopress_sitemaps_single_img', $prefix, get_post( $twice ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$expect( substr_count( $result, $image ) === 1 && strpos( $result, $old ) === false, 'SEOPress did not use the current media.' );
	}
	if ( $providers['aioseo'] ) {
		$scan    = array();
		$capture = static function ( $values ) use ( &$scan ) {
			$scan = $values;
			return $values;
		};
		add_filter( 'aioseo_sitemap_images', $capture, 999 );
		try {
			$fields = array( 'ID', 'post_type', 'post_content', 'post_excerpt', 'post_modified_gmt' );
			aioseo()->sitemap->image->scanPost( (object) array_intersect_key( get_post( $classic )->to_array(), array_flip( $fields ) ) );
			$expect( $scan === array( $image ), 'The AIOSEO scanner ignored an old page without an image mirror.' );
		} finally {
			remove_filter( 'aioseo_sitemap_images', $capture, 999 );
		}
	}
} finally {
	foreach ( array_reverse( $ids ) as $id ) {
		wp_delete_post( $id, true );
	}
}
WP_CLI::success( $checks . ' provider image checks.' );
