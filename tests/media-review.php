<?php
/** Previously public media can change status after the last layout save. */
use SiteOrigin\Panels\AioseoImages;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\CopyReview;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\ImageSitemaps;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\MediaReview;
use SiteOrigin\Panels\Seo;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Local administrator required.' );
}

$count  = 0;
$expect = static function ( $ok, $label ) use ( &$count ) {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	++$count;
};
$posts  = array();
$create = static function ( string $content, $layout = null ) use ( &$posts ) {
	$post = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'draft',
			'post_title'  => 'Visit near the harbour',
		),
		true
	);
	if ( is_wp_error( $post ) || ! $post ) {
		throw new RuntimeException( 'Cannot create the local review page.' );
	}
	$posts[] = $post;
	if ( $content !== '' && Blocks::storePrepared( $post, $content ) !== $post ) {
		throw new RuntimeException( 'Cannot store the original HTML.' );
	}
	if ( $layout !== null ) {
		update_post_meta( $post, 'panels_data', wp_slash( $layout ) );
	}
	return $post;
};
$image  = 0;
try {
	$parent = $create( '' );
	wp_update_post(
		array(
			'ID'          => $parent,
			'post_status' => 'publish',
		)
	);
	$folder = 'so-review-' . wp_generate_uuid4();
	$image  = wp_insert_attachment(
		array(
			'post_title'     => 'Dunes',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image/png',
		),
		$folder . '/dunes.png',
		$parent
	);
	$expect( $image && ! is_wp_error( $image ), 'The review needs an image.' );
	wp_update_attachment_metadata(
		$image,
		array(
			'width'  => 450,
			'height' => 450,
			'file'   => $folder . '/dunes.png',
			'sizes'  => array(
				'thumbnail' => array(
					'file'      => 'dunes-small.png',
					'width'     => 150,
					'height'    => 150,
					'mime-type' => 'image/png',
				),
			),
		)
	);
	$layout = array(
		'grids'      => array( array( 'cells' => 1 ) ),
		'grid_cells' => array(
			array(
				'grid'   => 0,
				'weight' => 1,
			),
		),
		'widgets'    => array(
			array(
				'panels_info'   => array(
					'class' => 'WP_Widget_Media_Image',
					'grid'  => 0,
					'cell'  => 0,
				),
				'attachment_id' => $image,
				'alt'           => 'Before the dunes',
				'size'          => 'thumbnail',
			),
			array(
				'panels_info' => array(
					'class' => 'WP_Widget_Text',
					'grid'  => 0,
					'cell'  => 0,
				),
				'text'        => 'A sheltered path.',
			),
		),
	);
	$html   = Portable::layout( $layout );
	$expect( strpos( $html, 'Before the dunes' ) !== false && strpos( $html, 'A sheltered path.' ) !== false, 'Create a public image and a text neighbor.' );
	$neutral = '<!-- wp:paragraph --><p>Keep outside.</p><!-- /wp:paragraph -->';
	$body    = serialize_block( Blocks::block( $layout ) );
	$classic = $create( $html, $layout );
	$single  = $create( $body );
	$mixed   = $create( $neutral . $body . $neutral );
	$ids     = array( $classic, $single, $mixed );
	$before  = array_map( array( Documents::class, 'read' ), $ids );
	$report  = static function () use ( $classic ) {
		$batch = CopyReview::batch( $classic - 1, 20 );
		return array_column( $batch['items'], null, 'id' );
	};
	$public  = $report();
	foreach ( $ids as $id ) {
		$expect( $public[ $id ]['status'] === 'present', 'A public image triggered a status warning.' );
	}
	$oldPlan = Conversion::describe( $classic );
	wp_update_post(
		array(
			'ID'            => $parent,
			'post_password' => 'private-test',
		)
	);
	$restricted  = $report();
	$reviewToken = Conversion::describe( $classic )['token'];
	foreach ( $ids as $index => $id ) {
		$item = $restricted[ $id ];
		$expect( $item['status'] === 'media' && $item['restricted_media'] === 1 && $item['layouts'] === 1, 'A previous copy still contains an attachment with a restricted parent.' );
		$expect( strpos( wp_json_encode( $item ), 'dunes' ) === false, 'Do not expose URLs or filenames in the report.' );
		$plan = Conversion::describe( $id );
		$expect( isset( $plan['warnings']['media'], $plan['choices']['media'] ) && ! isset( $plan['choices']['refresh'] ), 'A shrinking copy requires a review draft.' );
		$expect( is_wp_error( Conversion::run( $id, 'media', true ) ) && is_wp_error( Conversion::run( $id, 'refresh', true ) ), 'A review must not overwrite the source.' );
		$draft = Conversion::run( $id, 'media', false, $plan['token'] );
		$expect( $draft && ! is_wp_error( $draft ) && $draft !== $id && get_post_status( $draft ) === 'draft', 'Expected a separate draft.' );
		$posts[] = $draft;
		$saved   = Documents::read( $draft );
		$expect( strpos( $saved['content'], 'dunes-small.png' ) === false && strpos( $saved['content'], 'A sheltered path.' ) !== false, 'The readable copy lost a neighbor or retained the restricted file.' );
		if ( $index === 0 ) {
			$doc = $saved['layout'];
		} else {
			$parsed = parse_blocks( $saved['content'] );
			$doc    = $parsed[ $index - 1 ]['attrs']['panelsData'];
			if ( $index === 2 ) {
				$expect( substr_count( $saved['content'], $neutral ) === 2, 'The review rewrote a neighboring native paragraph.' );
			}
		}
		$expect( (int) $doc['widgets'][0]['attachment_id'] === $image, 'The draft dropped the editable attachment.' );
		$expect( $before[ $index ] === Documents::read( $id ), 'Review changed its source.' );
		$expect( $report()[ $draft ]['status'] !== 'media', 'The new copy still reports stale public media.' );
	}
	$expect( $oldPlan['token'] !== Conversion::describe( $classic )['token'], 'A changed attachment decision did not invalidate the old review.' );
	$file  = wp_get_attachment_url( $image );
	$small = dirname( $file ) . '/dunes-small.png';
	$expect( MediaReview::stale( $layout, '<img src="' . esc_url( $small ) . '">' ), 'A registered size without a class was missed.' );
	$expect( ! MediaReview::stale( $layout, '<img src="https://example.org/dunes-small.png">' ), 'Another host used the same filename.' );
	$expect( ! MediaReview::stale( $layout, '<p>wp-image-' . $image . ' ' . esc_html( $small ) . '</p>' ), 'A text example was treated as a live image.' );
	$expect( ! MediaReview::stale( array(), '<img class="wp-image-' . $classic . '" src="/outside.png">' ), 'An unrelated post ID became a media match.' );
	$expect( MediaReview::stale( $layout, '<img srcset="' . esc_url( $small ) . ' 150w, /other.png 480w">' ), 'A registered image appeared only in the responsive sources.' );
	$expect( MediaReview::stale( $layout, '<video poster="' . esc_url( $small ) . '"></video>' ), 'A video poster is part of the saved copy.' );
	$embedded               = $layout;
	$embedded['widgets'][0] = array(
		'panels_info' => array(
			'class' => 'WP_Widget_Block',
			'grid'  => 0,
			'cell'  => 0,
		),
		'content'     => '<!-- wp:group --><div><!-- wp:image {"id":' . $image . '} --><img src="' . esc_url( $small ) . '"><!-- /wp:image --></div><!-- /wp:group -->',
	);
	$expect( MediaReview::stale( $embedded, '<img src="' . esc_url( $small ) . '">' ), 'A core image within a nested group was missed.' );
	$picture       = '<img src="' . esc_url( $small ) . '" class="wp-image-' . $image . '" alt="Cliff edge">';
	$wrapped       = get_comment_delimited_block_content( 'core/image', array( 'id' => $image ), '<figure>' . $picture . '</figure>' );
	$neighbor      = '<!-- wp:image --><figure><img src="/external.png" alt="Another view"></figure><!-- /wp:image -->';
	$nestedGallery = get_comment_delimited_block_content( 'core/gallery', array(), '<figure>' . $wrapped . $neighbor . '</figure>' );
	$publicCopy    = static function ( $source ) {
		return Portable::widget( 'WP_Widget_Block', array( 'content' => $source ) );
	};
	$galleryHtml   = $publicCopy( $nestedGallery );
	$expect( strpos( $galleryHtml, 'dunes-small.png' ) === false && strpos( $galleryHtml, '/external.png' ) !== false, 'A restricted gallery image remained, or its public neighbor was lost.' );
	$embedded['widgets'][0]['content'] = $nestedGallery;
	// A provider may already have found the old file in post_content by the
	// time it asks Page Builder to supplement or reconcile the image list.
	$indexDoc              = $layout;
	$indexDoc['widgets'][] = $embedded['widgets'][0];
	$indexDoc['widgets'][] = array(
		'panels_info' => array(
			'class' => 'SiteOrigin_Widget_Image_Widget',
			'grid'  => 0,
			'cell'  => 0,
		),
		'image'       => $image,
		'size'        => 'full',
		'alt'         => 'Summit',
	);
	$other                 = home_url( '/independent.jpg' );
	$stale                 = '<div class="so-content">' . $picture . '<img src="' . esc_url( $file ) . '"></div>';
	$indexPost             = $create( $stale, $indexDoc );
	wp_update_post(
		array(
			'ID'          => $indexPost,
			'post_status' => 'publish',
		)
	);
	$indexBefore = Documents::read( $indexPost );
	$expect( strpos( $indexBefore['content'], 'dunes' ) !== false, 'The test must start with an earlier image in saved HTML.' );
	$indexView = Seo::media( '', $indexPost );
	$expect( strpos( $indexView, 'dunes' ) === false && strpos( $indexView, 'A sheltered path.' ) !== false && strpos( $indexView, '/external.png' ) !== false, 'The media index kept a restricted photo or lost neighboring content.' );
	$kept  = array(
		'src'   => $other,
		'title' => 'Independently supplied',
	);
	$prior = array( array( 'src' => $small ), $kept, array( 'src' => $file . '?v=2' ) );
	$links = Seo::images( $prior, $indexPost );
	$expect( in_array( $kept, $links, true ) && count( $links ) === 2 && strpos( wp_json_encode( $links ), 'dunes' ) === false, 'A Yoast image list retained an old restricted file.' );
	$listed = ImageSitemaps::classicImages( array( $other, $small, $file ), (object) array( 'ID' => $indexPost ) );
	$expect( count( $listed ) === 2 && in_array( $other, $listed, true ) && strpos( wp_json_encode( $listed ), 'dunes' ) === false, 'An AIOSEO scan retained an earlier restricted image.' );
	$rank = ImageSitemaps::rankContent( $stale, $indexPost );
	$expect( strpos( $rank, 'dunes' ) === false && array_values( ImageSitemaps::rankImages( $prior, $indexPost ) ) === array( $kept ), 'Rank Math kept the old image or lost its own entry.' );
	$expect( ImageSitemaps::rankImages( $prior, $indexPost ) === $prior, 'The next Rank Math pass inherited a previous decision.' );
	$entry   = static function ( string $src ) {
		return '<image:image><image:loc><![CDATA[' . $src . ']]></image:loc><image:caption>View</image:caption></image:image>';
	};
	$initial = '<url>' . $entry( $file ) . '</url><url>' . $entry( $other );
	$xml     = ImageSitemaps::xmlImages( $initial . $entry( $small ) . $entry( $file ), $indexPost );
	$expect( strpos( $xml, $initial ) === 0 && substr_count( $xml, 'dunes' ) === 1 && strpos( $xml, 'external.png' ) !== false, 'SEOPress changed a previous page or included old image metadata.' );
	$publicUrl = array(
		'src'   => $small,
		'title' => 'Referenced elsewhere',
	);
	$separate  = get_comment_delimited_block_content( 'core/image', array(), '<figure><img src="' . esc_url( $small ) . '"></figure>' );
	$shared    = $create( '' );
	wp_update_post(
		array(
			'ID'          => $shared,
			'post_status' => 'publish',
		)
	);
	$expect( Blocks::storePrepared( $shared, $body . $separate ) === $shared, 'A mixed post is needed to check image ownership.' );
	$sharedLinks = array( $publicUrl, array( 'src' => $file ) );
	$expect( array_values( Seo::images( $sharedLinks, $shared ) ) === array( $publicUrl ), 'A legitimate independent image with the same URL lost its metadata.' );
	ImageSitemaps::rankContent( '', $shared );
	$expect( array_values( ImageSitemaps::rankImages( $sharedLinks, $shared ) ) === array( $publicUrl ), 'Rank Math dropped an image also visible outside Page Builder.' );
	$expect( ImageSitemaps::xmlImages( $initial . $entry( $small ) . $entry( $file ), $shared ) === $initial . $entry( $small ), 'SEOPress lost the native image or its caption.' );
	$expect( array_values( ImageSitemaps::classicImages( array( $small, $file ), get_post( $shared ) ) ) === array( $small ), 'AIOSEO kept a restricted full image or lost its native sibling.' );
	$published   = static function ( $id, $rows ) {
		$type  = get_post_type( $id );
		$entry = array(
			'loc'    => get_permalink( $id ),
			'images' => $rows,
		);
		AioseoImages::observe( $entry, $id, $type );
		AioseoImages::confirm( $entry, $id, $type );
		return AioseoImages::complete( array( $entry ), $type )[0]['images'];
	};
	$smallRow    = (object) array(
		'image:loc'     => wp_parse_url( $small, PHP_URL_PATH ),
		'image:caption' => 'Native thumbnail',
	);
	$originalRow = (object) array( 'image:loc' => $file . '?cache=1' );
	$independent = array(
		'image:loc' => $other,
		'credit'    => 'Local photographer',
	);
	$earlier     = array( $smallRow, $originalRow );
	$expect( $published( $shared, $earlier ) === array( $smallRow ), 'The public image list changed independent metadata or retained the stale full-size file.' );
	$expect( $published( $shared, array() ) === array( array( 'image:loc' => $small ) ), 'A missing photo index exposed a different file from the one explicitly used.' );
	$publicList = array_values( $published( $indexPost, array_merge( $earlier, array( $independent ) ) ) );
	$expect( count( $publicList ) === 2 && $publicList[0] === $independent && strpos( $publicList[1]['image:loc'], '/external.png' ) !== false, 'The final provider response lost a public image or kept a restricted one.' );
	$port = wp_parse_url( $file, PHP_URL_PORT );
	if ( $port ) {
		$missingPort = str_replace( ':' . $port . '/', '/', $file );
		$expect( ImageSitemaps::xmlImages( $initial . $entry( $missingPort ), $indexPost ) === $xml, 'SEOPress kept a restricted local file after dropping the site port.' );
	}
	if ( class_exists( 'WPSEO_Sitemap_Image_Parser' ) ) {
		$urls = ( new WPSEO_Sitemap_Image_Parser() )->get_images( get_post( $indexPost ) );
		$expect( strpos( wp_json_encode( $urls ), 'dunes' ) === false && strpos( wp_json_encode( $urls ), 'external.png' ) !== false, 'Yoast parsed a restricted image from an old classic mirror.' );
	}
	if ( class_exists( 'RankMath\Sitemap\Image_Parser' ) ) {
		$urls = ( new RankMath\Sitemap\Image_Parser() )->get_images( get_post( $indexPost ) );
		$expect( strpos( wp_json_encode( $urls ), 'dunes' ) === false && strpos( wp_json_encode( $urls ), 'external.png' ) !== false, 'Rank Math retained a previously visible photo.' );
	}
	if ( function_exists( 'aioseo' ) ) {
		$indexed = array();
		$read    = static function ( $list ) use ( &$indexed ) {
			$indexed = $list;
			return $list;
		};
		add_filter( 'aioseo_sitemap_images', $read, 999 );
		try {
			$fields = array( 'ID', 'post_type', 'post_content', 'post_excerpt', 'post_modified_gmt' );
			aioseo()->sitemap->image->scanPost( (object) array_intersect_key( get_post( $indexPost )->to_array(), array_flip( $fields ) ) );
			$expect( strpos( wp_json_encode( $indexed ), 'dunes' ) === false && strpos( wp_json_encode( $indexed ), 'external.png' ) !== false, 'AIOSEO retained a previously visible photo.' );
		} finally {
			remove_filter( 'aioseo_sitemap_images', $read, 999 );
		}
	}
	$expect( Documents::read( $indexPost ) === $indexBefore, 'An indexing request changed the editable page or its readable copy.' );
	$oldHtml    = '<div class="so-content"><section>' . $picture . '<img src="/external.png"></section><section>A sheltered path.</section></div>';
	$oldGallery = $create( $oldHtml, $embedded );
	$original   = Documents::read( $oldGallery );
	$plan       = Conversion::describe( $oldGallery );
	$expect( isset( $plan['choices']['media'] ) && ! isset( $plan['choices']['refresh'] ), 'A gallery with a newly restricted photo needs a draft.' );
	$draft = Conversion::run( $oldGallery, 'media', false, $plan['token'] );
	$expect( $draft && ! is_wp_error( $draft ) && $draft !== $oldGallery && get_post_status( $draft ) === 'draft', 'A partial gallery could not be rebuilt in a separate draft.' );
	$posts[] = $draft;
	$saved   = Documents::read( $draft );
	$expect( strpos( $saved['content'], 'dunes-small.png' ) === false && strpos( $saved['content'], '/external.png' ) !== false && strpos( $saved['content'], 'A sheltered path.' ) !== false, 'A gallery draft lost its neighbors or retained an unavailable image.' );
	$expect( $saved['layout']['widgets'][0]['content'] === $nestedGallery && $original === Documents::read( $oldGallery ), 'The original gallery or its editable data changed.' );
	// The earlier Gallery block stored list items, links and captions as one HTML fragment.
	$legacyItem      = static function ( $body, $caption ) {
		return '<li class="blocks-gallery-item"><figure>' . $body . '<figcaption class="blocks-gallery-item__caption">' . $caption . '</figcaption></figure></li>';
	};
	$first           = $legacyItem( '<img src="https://other.example/dunes-small.png">', 'First view' );
	$last            = $legacyItem( '<img data-id="' . $classic . '" src="/other.png">', 'Final view' );
	$oldItems        = $first .
		$legacyItem( '<a href="/detail/">' . $picture . '</a>', 'Restricted close-up' ) .
		$legacyItem( '<img src="/cdn/image.jpg" data-id="' . $image . '">', 'Restricted CDN' ) .
		$legacyItem( '<img src="' . esc_url( $small ) . '?size=small">', 'Restricted size' ) .
		$last;
	$legacyBody      = '<figure class="wp-block-gallery"><ul class="blocks-gallery-grid">' . $oldItems . '</ul><figcaption class="blocks-gallery-caption">Around the coast</figcaption></figure>';
	$legacyGallery   = get_comment_delimited_block_content( 'core/gallery', array( 'ids' => array( $image, $classic ) ), $legacyBody );
	$expectedGallery = str_replace( $oldItems, $first . $last, $legacyBody );
	$expect( $publicCopy( $legacyGallery ) === Portable::safe( $expectedGallery ), 'The old Gallery lost public items, captions or order, or left a restricted selection.' );
	$embedded['widgets'][0]['content'] = $legacyGallery;
	$expect( MediaReview::stale( $embedded, $legacyBody ) && ! MediaReview::stale( $embedded, $expectedGallery ), 'The old Gallery and its reviewed copy must be distinguishable.' );
	$cdnOnly = '<img src="/cdn/image.jpg" data-id="' . $image . '">';
	$expect( MediaReview::stale( $embedded, '<ul>' . $legacyItem( $cdnOnly, 'Coast' ) . '</ul>' ), 'An old Gallery data-id was missed after the URL changed.' );
	$expect( ! MediaReview::stale( $embedded, '<ul>' . $first . '</ul>' . $cdnOnly ), 'An unrelated data-id outside a Gallery item was treated as a media selection.' );
	$unclosed = '<ul>' . $first . '<li class="blocks-gallery-item">' . $picture . '</ul>';
	$expect( $publicCopy( get_comment_delimited_block_content( 'core/gallery', array(), $unclosed ) ) === Portable::safe( $unclosed ), 'A broken list was partially rewritten.' );
	$expect( $publicCopy( get_comment_delimited_block_content( 'core/html', array(), $legacyBody ) ) === Portable::safe( $legacyBody ), 'A handwritten list must not be rewritten as a Gallery.' );
	$restrictedSources = array(
		'core/image'      => $picture,
		'core/video'      => '<video src="' . esc_url( $file ) . '"></video>',
		'core/audio'      => '<audio src="' . esc_url( $file ) . '"></audio>',
		'core/file'       => '<a href="' . esc_url( $file ) . '">Download</a>',
		'core/cover'      => '<div class="wp-block-cover">' . $picture . $neutral . '</div>',
		'core/media-text' => '<div class="wp-block-media-text">' . $picture . $neutral . '</div>',
	);
	foreach ( $restrictedSources as $name => $bodyHtml ) {
		$source                            = get_comment_delimited_block_content( $name, array( ( $name === 'core/media-text' ? 'mediaId' : 'id' ) => (string) $image ), $bodyHtml );
		$embedded['widgets'][0]['content'] = $source;
		$expect( MediaReview::stale( $embedded, $bodyHtml ), 'Missed a previous attachment in ' . $name );
		$readable = $publicCopy( $source . $neighbor );
		$expect( strpos( $readable, 'dunes' ) === false && strpos( $readable, 'Cliff edge' ) === false && strpos( $readable, '/external.png' ) !== false, 'A restricted file or its label survived in ' . $name );
		$expect( substr_count( $readable, 'Keep outside.' ) === substr_count( $bodyHtml, 'Keep outside.' ), 'Unwrapping a restricted ' . $name . ' changed the independent text.' );
	}
	$expect( strpos( $publicCopy( get_comment_delimited_block_content( 'core/image', array( 'id' => $classic ), '<img src="/copied.png">' ) ), '/copied.png' ) !== false, 'An imported ID belonging to a different kind of post hid an external image.' );
	$embedded['widgets'][0]['content'] = '<!-- wp:sowb/siteorigin-widget-image-widget {"widgetData":{"image":' . $image . '}} /-->';
	$expect( MediaReview::stale( $embedded, '<img src="' . esc_url( $small ) . '">' ), 'A widget block within a core Block widget was missed.' );
	$expect( ! MediaReview::stale( $layout, '<img src="' . esc_url( dirname( $file ) . '/dunes-480x480.png' ) . '">' ), 'An unregistered size was inferred from the name.' );
	$rich                                       = $layout;
	$rich['widgets'][0]['panels_info']['class'] = 'WP_Widget_Custom_HTML';
	unset( $rich['widgets'][0]['attachment_id'] );
	$rich['widgets'][0]['content'] = '<p>Manually linked.</p><img class="illustration wp-image-' . $image . '" src="' . esc_url( $small ) . '">';
	$inner                         = Portable::layout( $rich );
	$block                         = serialize_block( Blocks::block( $rich ) );
	foreach ( array( $create( $inner, $rich ), $create( $block ), $create( $neutral . $block ) ) as $post ) {
		$original = Documents::read( $post );
		$plan     = Conversion::describe( $post );
		$expect( ( $plan['warnings']['invalid_copy'] ?? '' ) === MediaReview::manual(), 'Handwritten image markup needs a manual edit.' );
		$expect( ! array_intersect( array_keys( $plan['choices'] ), array( 'media', 'refresh', 'portable' ) ), 'It would be unsafe to automatically replace the saved HTML.' );
		$expect( is_wp_error( Conversion::run( $post, 'media', false ) ) && Documents::read( $post ) === $original, 'A manual edit was silently applied.' );
	}
	wp_update_post(
		array(
			'ID'            => $parent,
			'post_password' => '',
		)
	);
	$again = $report();
	$expect( strpos( Seo::media( '', $indexPost ), 'dunes' ) !== false && Documents::read( $indexPost ) === $indexBefore, 'A public photo did not return to the media index after the parent was unlocked.' );
	$expect( strpos( wp_json_encode( $published( $indexPost, array() ) ), 'dunes' ) !== false && Documents::read( $indexPost ) === $indexBefore, 'An unlocked image required an unnecessary layout save before it could be listed.' );
	$galleryHtml = $publicCopy( $nestedGallery );
	$expect( substr_count( $galleryHtml, '<img' ) === 2 && strpos( $galleryHtml, 'Cliff edge' ) !== false, 'A public photo did not return with its custom description.' );
	$expect( $publicCopy( $legacyGallery ) === Portable::safe( $legacyBody ), 'A restored old gallery changed its original image links or captions.' );
	$expect( $again[ $classic ]['status'] === 'present' && ! isset( Conversion::describe( $classic )['choices']['media'] ), 'A public attachment still reports restricted.' );
	$expired = Conversion::run( $classic, 'media', false, $reviewToken );
	$expect( is_wp_error( $expired ) && $expired->get_error_code() === 'so_conversion_stale', 'A previous decision applied after the parent became public.' );
} finally {
	if ( $image && ! is_wp_error( $image ) ) {
		wp_delete_attachment( $image, true );
	}
	foreach ( array_reverse( $posts ) as $post ) {
		wp_delete_post( $post, true );
	}
}
WP_CLI::success( "$count saved media review checks passed." );
