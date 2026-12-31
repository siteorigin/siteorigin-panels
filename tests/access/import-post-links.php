<?php
/** Exercise Select Content links using the WordPress Importer on a disposable site. */
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\LoopQuery;
use SiteOrigin\Widgets\ImportedLinks;
use SiteOrigin\Widgets\ImportedQuery;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || ! current_user_can( 'manage_options' ) ||
	! current_user_can( 'import' ) || ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL ||
	'127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! class_exists( 'WP_Import', false ) ||
	! class_exists( ImportedLinks::class ) || ! class_exists( 'SiteOrigin_Widget_Button_Widget' ) ) {
	throw new RuntimeException( 'Use an offline loopback site with Page Builder, Widgets Bundle, Button and WordPress Importer.' );
}

$checks  = 0;
$expect  = static function ( $condition, $message ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$buttons = static function ( $target ) {
	return array(
		'text'        => 'Guide to post: ' . $target,
		'url'         => 'post: ' . $target,
		'panels_info' => array(
			'class' => 'SiteOrigin_Widget_Button_Widget',
			'grid'  => 0,
			'cell'  => 0,
		),
	);
};
$layout  = static function ( array $widgets ) {
	return array(
		'grids'      => array( array( 'cells' => 1 ) ),
		'grid_cells' => array(
			array(
				'grid'   => 0,
				'weight' => 1,
			),
		),
		'widgets'    => $widgets,
	);
};
$hrefs   = static function ( $html ) {
	$tags = new WP_HTML_Tag_Processor( $html );
	$urls = array();
	while ( $tags->next_tag( 'a' ) ) {
		$urls[] = $tags->get_attribute( 'href' );
	}
	return $urls;
};

foreach ( array( false, true ) as $later ) {
	$slug = 'so-coast-' . wp_generate_uuid4();
	$file = wp_tempnam( $slug . '.xml' );
	$expect( $file, 'Reserve the XML file.' );
	$import    = new WP_Import();
	$local     = array();
	$remember  = static function ( $id, $post, $update ) use ( &$local, $slug ) {
		if ( ! $update && 0 === strpos( $post->post_title, $slug ) && 'revision' !== $post->post_type ) {
			$local[ $post->post_title ] = $id;
		}
	};
	$attempted = array();
	$intervene = static function ( $content ) use ( &$attempted, $slug ) {
		if ( doing_action( 'import_end' ) ) {
			foreach ( array(
				'sibling' => 'Note post: ',
				'field'   => 'Walk ',
			) as $case => $search ) {
				if ( false !== strpos( $content, $slug . '-' . $case ) ) {
					$attempted[ $case ] = true;
					return str_replace( $search, 'Other text ', $content );
				}
			}
		}
		return $content;
	};
	add_action( 'wp_insert_post', $remember, 5, 3 );
	add_filter( 'content_save_pre', $intervene, 99 );
	try {
		$old = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_title'  => $slug . '-neighbor',
				'post_status' => 'publish',
			)
		);
		$expect( $old && get_permalink( $old ), 'Reserve the page number with a real destination.' );
		$same      = $old + 100;
		$nested    = array(
			'builder_id'  => $slug,
			'panels_data' => $layout( array( $buttons( $same ) ) ),
			'panels_info' => array(
				'class' => 'SiteOrigin_Panels_Widgets_Layout',
				'grid'  => 0,
				'cell'  => 0,
			),
		);
		$data      = $layout( array( $buttons( $old ), $nested ) );
		$paragraph = '<!-- wp:paragraph --><p>Note post: ' . $old . '</p><!-- /wp:paragraph -->';
		$block     = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $data ), '' );
		// An independent Layout must refresh even when none of its IDs change.
		$unchanged = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $layout( array( $buttons( $same ) ) ) ), '' );
		// Standalone copies run through a separate save filter on the same post.
		$standalone = get_comment_delimited_block_content(
			'sowb/widget-block',
			array(
				'widgetClass' => 'SiteOrigin_Widget_Button_Widget',
				'widgetData'  => array(
					'text'       => 'From the coast',
					'url'        => 'post: ' . $old,
					'new_window' => true,
				),
			),
			''
		);
		$classic    = '<wp:postmeta><wp:meta_key>panels_data</wp:meta_key><wp:meta_value><![CDATA[' .
			serialize( $data ) . ']]></wp:meta_value></wp:postmeta>';
		$documents  = array(
			'block'   => array( $same + 10, 'page', 'draft', $paragraph . $block . $unchanged . $standalone, '' ),
			'classic' => array( $same + 20, 'page', 'draft', $paragraph, $classic ),
		);
		if ( is_callable( array( ImportedQuery::class, 'rewrite' ) ) ) {
			$loop                     = array(
				'panels_info' => array(
					'class' => 'SiteOrigin_Panels_Widgets_PostLoop',
					'grid'  => 0,
					'cell'  => 0,
				),
				'title'       => 'Walk ' . $old,
			);
			$manual                   = array(
				'post_type' => array( 'post', 'page' ),
				'orderby'   => 'post__in',
				'post__in'  => array( (string) $same, $old ),
			);
			$partial                  = 'post__in=' . $old . '%2C' . ( $same + 5000 );
			$prefix                   = 'post_type=post%2Cpage&orderby=post__in&post__in=';
			$selections               = $layout(
				array(
					$loop + array( 'posts' => $manual ),
					$loop + array( 'posts' => $prefix . $old . '%2C' . $same ),
					$loop + array(
						'posts'      => $manual,
						'additional' => 'post__not_in=' . $old,
					),
					$loop + array( 'posts' => $partial ),
					$loop + array(
						'posts'      => $manual,
						'additional' => 'post__not_in=' . ( $same + 5000 ),
					),
				)
			);
			$documents['loops']       = array(
				$same + 30,
				'page',
				'draft',
				$paragraph,
				'<wp:postmeta><wp:meta_key>panels_data</wp:meta_key><wp:meta_value><![CDATA[' .
				serialize( $selections ) . ']]></wp:meta_value></wp:postmeta>',
			);
			$documents['loops-block'] = array(
				$same + 40,
				'page',
				'draft',
				$paragraph . get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $selections ), '' ),
				'',
			);
			foreach ( array( 'sibling', 'field' ) as $index => $case ) {
				$control            = str_replace( 'Note post: ', $slug . '-' . $case . ' Note post: ', $documents['loops-block'][3] );
				$documents[ $case ] = array( $same + 50 + $index, 'page', 'draft', $control, '' );
			}
		}
		$destinations = array(
			'coast' => array( $old, 'page', 'publish', 'New page', '' ),
			'walk'  => array( $same, 'post', 'publish', 'New article', '' ),
		);
		$items        = $later ? $documents + $destinations : $destinations + $documents;
		$xml          = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" ' .
			'xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:content="http://purl.org/rss/1.0/modules/content/" ' .
			'xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/"><channel><title>Coast</title><link>https://coast.invalid</link>' .
			'<wp:wxr_version>1.2</wp:wxr_version><wp:base_blog_url>https://coast.invalid</wp:base_blog_url>' .
			'<wp:base_site_url>https://coast.invalid</wp:base_site_url>';
		foreach ( $items as $key => $record ) {
			list( $number, $type, $status, $text, $meta ) = $record;
			$title                                        = $slug . '-' . $key;
			$xml .= '<item><title>' . $title . '</title><dc:creator>editor</dc:creator><guid>https://coast.invalid/' . $title . '</guid>' .
				'<wp:post_id>' . $number . '</wp:post_id><wp:post_name>' . $title . '</wp:post_name>' .
				'<wp:post_date>2023-03-02 15:00:00</wp:post_date><wp:post_date_gmt>2023-03-02 15:00:00</wp:post_date_gmt>' .
				'<wp:status>' . $status . '</wp:status><wp:post_type>' . $type . '</wp:post_type><wp:menu_order>0</wp:menu_order>' .
				'<wp:post_parent>0</wp:post_parent><wp:comment_status>closed</wp:comment_status><wp:ping_status>closed</wp:ping_status>' .
				'<content:encoded><![CDATA[' . $text . ']]></content:encoded><excerpt:encoded></excerpt:encoded>' . $meta . '</item>';
		}
		$xml .= '</channel></rss>';
		$expect( file_put_contents( $file, $xml ) === strlen( $xml ), 'Write the complete XML file.' );
		$attachment = wp_insert_attachment( array( 'post_title' => $slug . '-file' ), false, 0, true );
		$expect( ! is_wp_error( $attachment ) && $attachment, 'Create the temporary import record.' );
		$import->id = $attachment;
		ob_start();
		try {
			$import->import( $file, array( 'rewrite_urls' => $later ) );
		} finally {
			ob_end_clean();
		}
		$map = $import->processed_posts;
		$expect( isset( $map[ $old ], $map[ $same ] ) && $old !== $map[ $old ] && $same === (int) $map[ $same ], 'Move one link and retain the other ID.' );
		$expect( $map[ $old ] === $local[ $slug . '-coast' ] && $same === $local[ $slug . '-walk' ], 'Use only the actual new destinations.' );
		$expected = array( get_permalink( $map[ $old ] ), get_permalink( $same ) );
		$expect( get_permalink( $old ) !== $expected[0], 'The previous occupant must have a different permalink.' );
		$original = $local[ $slug . '-classic' ];
		$body     = get_post_field( 'post_content', $local[ $slug . '-block' ], 'raw' );
		$expect( 0 === strpos( $body, $paragraph ) && $paragraph === get_post_field( 'post_content', $original, 'raw' ), 'Keep the independent prose unchanged.' );
		$nodes   = parse_blocks( $body );
		$node    = $nodes[1];
		$classic = get_post_meta( $original, 'panels_data', true );
		foreach ( array( $classic, $node['attrs']['panelsData'] ) as $layoutData ) {
			$expect( 'post: ' . $map[ $old ] === $layoutData['widgets'][0]['url'], 'Move the selected destination in both editors.' );
			$expect( 'Guide to post: ' . $old === $layoutData['widgets'][0]['text'], 'Never change a matching number in a label.' );
			$expect( 'post: ' . $same === $layoutData['widgets'][1]['panels_data']['widgets'][0]['url'], 'Keep the original ID inside the nested layout.' );
		}
		$expect( $expected === $hrefs( $node['innerHTML'] ), 'Keep both permalinks in the saved public copy.' );
		$expect( array( $expected[1] ) === $hrefs( $nodes[2]['innerHTML'] ), 'Refresh the separate Layout for an article that kept its ID.' );
		$expect( 'post: ' . $map[ $old ] === $nodes[3]['attrs']['widgetData']['url'], 'Resolve an adjacent standalone Button in the same save.' );
		$expect( array( $expected[0] ) === $hrefs( $nodes[3]['innerHTML'] ), 'The standalone copy must point to the same destination.' );
		$expect( $expected === $hrefs( siteorigin_panels_render( $original, false, $classic ) ), 'Resolve both permalinks in Classic.' );
		$expected[] = $expected[1];
		$expected[] = $expected[0];
		$expect( $expected === $hrefs( do_blocks( $body ) ), 'Resolve the links in both live Layouts and the Button.' );
		if ( isset( $documents['loops'] ) ) {
			$raw = get_post_field( 'post_content', $local[ $slug . '-loops-block' ], 'raw' );
			$expect( 0 === strpos( $raw, $paragraph ), 'Keep prose before the imported Post Loop.' );
			$loops = parse_blocks( $raw )[1]['attrs']['panelsData'];
			$moved = (int) $map[ $old ];
			foreach ( array( 'sibling', 'field' ) as $case ) {
				$control = get_post_field( 'post_content', $local[ $slug . '-' . $case ], 'raw' );
				$first   = parse_blocks( $control )[1]['attrs']['panelsData']['widgets'][0];
				$expect( ! empty( $attempted[ $case ] ), 'Exercise the intervening ' . $case . ' change.' );
				$expect( false !== strpos( $control, 'Note post: ' . $old ) && 'Walk ' . $old === $first['title'], 'Decline a save that changes the ' . $case . '.' );
				$expect( $manual === $first['posts'], 'Leave an interrupted import on its original selection.' );
			}
			foreach ( array( get_post_meta( $local[ $slug . '-loops' ], 'panels_data', true ), $loops ) as $stored ) {
				$list = $stored['widgets'];
				$expect( array( (string) $same, $moved ) === $list[0]['posts']['post__in'], 'Retain list order and scalar types when one post moves.' );
				$expect( 'Walk ' . $old === $list[0]['title'], 'Keep numbers in Post Loop titles.' );
				$expect( $moved . ',' . $same === LoopQuery::selector( $list[1] )['post__in'], 'Update a URL-encoded selection.' );
				$expect( 'post__not_in=' . $moved === $list[2]['additional'], 'Update exclusions alongside the selection.' );
				$expect( $partial === $list[3]['posts'], 'Keep an incompletely mapped list together.' );
				$expect( $manual === $list[4]['posts'], 'An unresolved exclusion also prevents rewriting the inclusion list.' );
				foreach ( array( array( $same, $moved ), array( $moved, $same ), array( $same ) ) as $index => $ids ) {
					$pagination = false;
					$query      = LoopQuery::run( LoopQuery::args( $list[ $index ], $pagination, false ) );
					$expect( $ids === wp_list_pluck( $query->posts, 'ID' ), 'Query only the selected imported articles in order.' );
				}
			}
		}
	} finally {
		remove_filter( 'content_save_pre', $intervene, 99 );
		remove_action( 'wp_insert_post', $remember, 5 );
		remove_filter( 'import_post_meta_key', array( $import, 'is_valid_meta_key' ) );
		remove_filter( 'http_request_timeout', array( $import, 'bump_request_timeout' ) );
		foreach ( $local as $id ) {
			wp_delete_post( $id, true );
		}
		if ( $import->id && $slug . '-file' === get_post_field( 'post_title', $import->id, 'raw' ) ) {
			wp_delete_attachment( $import->id, true );
		}
		if ( file_exists( $file ) ) {
			unlink( $file );
		}
	}
}

WP_CLI::success( "$checks imported post link checks passed." );
