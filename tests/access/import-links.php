<?php
/**
 * Run the WordPress Importer with its URL rewrite checkbox both on and off.
 * Use a disposable, offline WordPress installation. No remote files are fetched.
 */
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\ImportLinks;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\LayoutImport;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || ! current_user_can( 'manage_options' ) ||
	! current_user_can( 'import' ) || is_multisite() || ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL ||
	'127.0.0.1' !== wp_parse_url( get_site_url(), PHP_URL_HOST ) || ! class_exists( 'WP_Import', false ) ||
	version_compare( get_bloginfo( 'version' ), '6.7', '<' ) ) {
	throw new RuntimeException( 'Use a local loopback site with WordPress 6.7 or later and WordPress Importer loaded.' );
}

$checks = 0;
$expect = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
if ( defined( 'DISALLOW_UNFILTERED_HTML' ) && DISALLOW_UNFILTERED_HTML ) {
	$expect( ! current_user_can( 'unfiltered_html' ) && false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'Run with the normal WordPress post filters.' );
}

foreach ( array( false, true ) as $rewrite ) {
	$slug = 'panels-xml-' . strtolower( wp_generate_password( 14, false ) );
	$base = 'https://estuary.invalid/old-site';
	$url  = $base . '/photos/' . $slug . '.png';
	$file = wp_tempnam( 'panels-address.xml' );
	$expect( $file, 'Could not allocate a temporary export.' );
	$reader                    = new WP_Import();
	$reader->fetch_attachments = true;
	$added                     = array();
	$pages                     = array();
	$requests                  = 0;
	$picture                   = static function ( $id ) use ( &$added, $slug ) {
		if ( 0 === strpos( get_post_field( 'post_title', $id, 'raw' ), $slug ) ) {
			$added[] = $id;
		}
	};
	$stream                    = static function ( $result, $args, $address ) use ( $url, &$requests ) {
		$target = $args['filename'] ?? '';
		if ( $address !== $url || empty( $args['stream'] ) || ! is_file( $target ) || is_link( $target ) ||
			realpath( dirname( $target ) ) !== realpath( get_temp_dir() ) || 0 !== filesize( $target ) ) {
			return new WP_Error( 'offline' );
		}
		if ( ! copy( ABSPATH . WPINC . '/images/w-logo-blue.png', $target ) ) {
			throw new RuntimeException( 'Unable to supply the fixture photo.' );
		}
		clearstatcache( true, $target );
		++$requests;
		return array(
			'headers'  => array(
				'content-length' => filesize( $target ),
				'content-type'   => 'image/png',
			),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'body'     => '',
			'filename' => $target,
			'cookies'  => array(),
		);
	};
	$insertions                = array();
	$intervene                 = static function ( $id, $original, $fields ) use ( &$pages, &$insertions, $slug ) {
		if ( is_wp_error( $id ) || 0 !== strpos( $fields['post_title'], $slug ) ) {
			return;
		}
		$pages[]           = $id;
		$insertions[ $id ] = get_post_field( 'post_content', $id, 'raw' );
		if ( 2 === count( $pages ) ) {
			$version = get_post_field( 'post_content', $id, 'raw' );
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $id,
						'post_content' => '<p>Newer edit</p>' . $version,
					)
				)
			);
		}
	};
	add_action( 'add_attachment', $picture );
	add_action( 'wp_import_insert_post', $intervene, 100, 3 );
	add_filter( 'pre_http_request', $stream, 1, 3 );
	try {
		$reader->id = wp_insert_attachment( array( 'post_title' => $slug . '-export' ) );
		$old        = wp_insert_attachment( array( 'post_title' => $slug . '-other' ) );
		$expect( $reader->id && $old && $old !== $reader->id, 'Reserve two local file numbers.' );
		$layout                    = array(
			'grids'      => array(
				array(
					'cells' => 1,
					'style' => array( 'background_image_attachment' => $old ),
				),
			),
			'grid_cells' => array(
				array(
					'grid'   => 0,
					'weight' => 1,
				),
			),
			'widgets'    => array(
				array(
					'attachment_id' => $old,
					'panels_info'   => array(
						'class' => 'WP_Widget_Media_Image',
						'grid'  => 0,
						'cell'  => 0,
					),
				),
			),
		);
		$native                    = get_comment_delimited_block_content( 'core/image', array(), '<figure class="wp-block-image"><img src="' . $url . '" alt="Quay"/></figure>' );
		$layoutBlock               = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $layout ), '' );
		$text                      = $layout;
		$text['grids'][0]['style'] = array();
		$text['widgets'][0]        = array(
			'text'        => 'Harbour conditions',
			'panels_info' => array(
				'grid'  => 0,
				'cell'  => 0,
				'class' => 'WP_Widget_Text',
			),
		);
		$textBlock                 = get_comment_delimited_block_content(
			Editor::BLOCK,
			array(
				'panelsData'     => $text,
				'contentPreview' => 'Old copy',
			),
			'<p>Old copy</p>'
		);
		$xml                       = '<?xml version="1.0"?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/"><channel>' .
			'<title>Harbour</title><link>' . $base . '</link><wp:wxr_version>1.2</wp:wxr_version><wp:base_site_url>' . $base . '</wp:base_site_url><wp:base_blog_url>' . $base . '</wp:base_blog_url>';
		$intro                     = '<!-- wp:paragraph --><p>Notes</p><!-- /wp:paragraph -->';
		$copy                      = '<p>North \\ South &amp; 岬</p>';
		$review                    = array(
			'missing'  => $intro . get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => null ), $copy ) . $textBlock,
			'unclosed' => $intro . str_replace( ' /-->', ' -->', $layoutBlock ) . $copy . $textBlock,
			'blank'    => $intro . '<!-- wp:siteorigin-panels/layout-block /-->',
		);
		foreach ( array( 'first', 'second', 'members', 'everyone', 'schedule', 'missing', 'unclosed', 'blank', 'photo' ) as $index => $suffix ) {
			$photo  = 'photo' === $suffix;
			$title  = $slug . '-' . $suffix;
			$guid   = $photo ? $url : $base . '/' . $title;
			$page   = $review[ $suffix ] ?? $native . $layoutBlock;
			$status = $photo ? 'inherit' : ( isset( $review[ $suffix ] ) ? 'publish' : 'draft' );
			$meta   = '';
			if ( in_array( $suffix, array( 'members', 'everyone', 'schedule' ), true ) ) {
				$page = $textBlock;
				$rule = array(
					'target' => 'content',
					'action' => 'members' === $suffix ? 'disable_logged_out' : 'show',
				);
				if ( 'schedule' === $suffix ) {
					$schedule              = $text;
					$schedule['widgets'][] = $layout['widgets'][0];
					$page                  = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $schedule ), '' );
					$rule['advanced']      = array( 'scheduling' => array( 'toggle_date_from' => '2035-05-01' ) );
				}
				$meta = '<wp:postmeta><wp:meta_key>siteorigin_premium_meta</wp:meta_key><wp:meta_value><![CDATA[' .
					serialize( array( 'toggle_visibility' => $rule ) ) . ']]></wp:meta_value></wp:postmeta>';
			}
			$xml .= '<item><title>' . $title . '</title><link>' . $guid . '</link><guid>' . $guid . '</guid><dc:creator>author</dc:creator>' .
				'<wp:post_id>' . ( $photo ? $old : $old + 1 + $index ) . '</wp:post_id><wp:post_name>' . $title . '</wp:post_name>' .
				'<wp:post_date>2024-10-14 09:39:00</wp:post_date><wp:post_date_gmt>2024-10-14 09:39:00</wp:post_date_gmt>' .
				'<wp:post_type>' . ( $photo ? 'attachment' : 'page' ) . '</wp:post_type><wp:status>' . $status . '</wp:status>' .
				'<wp:post_parent>0</wp:post_parent><wp:menu_order>0</wp:menu_order><wp:ping_status>closed</wp:ping_status><wp:comment_status>closed</wp:comment_status>' .
				'<content:encoded><![CDATA[' . ( $photo ? '' : $page ) . ']]></content:encoded><excerpt:encoded></excerpt:encoded>' .
				( $photo ? '<wp:attachment_url>' . $url . '</wp:attachment_url>' : $meta ) . '</item>';
		}
		$xml .= '</channel></rss>';
		$expect( strlen( $xml ) === file_put_contents( $file, $xml ), 'Write a valid import file.' );
		ob_start();
		try {
			$reader->import( $file, array( 'rewrite_urls' => $rewrite ) );
		} finally {
			ob_end_clean();
		}
		$expect( $reader->options['rewrite_urls'] === $rewrite && 1 === $requests && 8 === count( $pages ), 'The importer did not run all pages and the photo.' );
		$new = $reader->processed_posts[ $old ] ?? 0;
		$expect( $new && $new !== $old && in_array( $new, $added, true ), 'WordPress did not reassign the attachment.' );
		$dest = wp_get_attachment_url( $new );
		$expect( $dest && isset( $reader->url_remap[ $rewrite ? str_replace( $base, get_site_url(), $url ) : $url ] ), 'The two phases of the import did not run as expected.' );
		foreach ( $pages as $position => $id ) {
			$body = get_post_field( 'post_content', $id, 'raw' );
			if ( $position >= 5 ) {
				$source = array_keys( $review )[ $position - 5 ];
				if ( 'blank' === $source ) {
					$expect( 'publish' === get_post_status( $id ) && ! metadata_exists( 'post', $id, LayoutImport::BACKUP ), 'An empty Layout needs no repair.' );
					continue;
				}
				$record = get_post_meta( $id, LayoutImport::BACKUP, true );
				$expect( 'draft' === get_post_status( $id ) && $record['content'] === $review[ $source ], 'Preserve the entire source for ' . $source . '.' );
				$expect( $insertions[ $id ] === $body && false === strpos( $body, 'North' ), 'Keep incomplete copies out of the document.' );
				if ( 'unclosed' === $source ) {
					$expect( '' === $body && ! empty( $record['document'] ), 'Offer whole-document recovery for a missing closing comment.' );
				} else {
					$blocks = parse_blocks( $body );
					$expect( 0 === strpos( $body, $intro ) && Layout::emptyLayout() === $blocks[1]['attrs']['panelsData'], 'Retain text and a place to rebuild the Layout.' );
					$expect( 'Harbour conditions' === $blocks[2]['attrs']['panelsData']['widgets'][0]['text'], 'An adjacent Layout should stay editable.' );
				}
				continue;
			}
			if ( $position >= 2 ) {
				$public = 3 === $position;
				foreach ( array( $insertions[ $id ], $body ) as $step => $version ) {
					$node = parse_blocks( $version )[0];
					$expect( 'Harbour conditions' === $node['attrs']['panelsData']['widgets'][0]['text'], 'Keep the editable text.' );
					$expect( $public === ( false !== strpos( $node['innerHTML'], 'Harbour conditions' ) ), 'Use the imported audience on the first saved copy and the final page.' );
					$expect( $public === ( false !== strpos( $node['attrs']['contentPreview'], 'Harbour conditions' ) ), 'Keep the preview consistent with the audience.' );
					$expect( false === strpos( $version, 'Old copy' ), 'Do not retain the prior HTML.' );
					if ( 4 === $position ) {
						$expect( $node['attrs']['panelsData']['widgets'][1]['attachment_id'] === ( $step ? $new : $old ), 'Update the file without publishing a scheduled copy.' );
						$expect( '' === $node['innerHTML'] && '' === $node['attrs']['contentPreview'], 'A restricted image must not receive a public copy.' );
					}
				}
				continue;
			}
			// WordPress can reorder attributes when the importing user has filtered HTML.
			$blocks = parse_blocks( $body );
			$images = wp_list_filter( $blocks, array( 'blockName' => 'core/image' ) );
			$expect( 1 === count( $images ), 'Keep the native image in its own block.' );
			$image = new WP_HTML_Tag_Processor( reset( $images )['innerHTML'] );
			$expect( $image->next_tag( 'IMG' ) && $dest === $image->get_attribute( 'src' ), 'Keep the native image at its imported location.' );
			$expect( 'Quay' === $image->get_attribute( 'alt' ) && ! $image->next_tag( 'IMG' ), 'Keep the native alternative text and a single photo.' );
			$expect( ( 1 === $position ) === ( 0 === strpos( $body, '<p>Newer edit</p>' ) ), 'Keep independent edits.' );
			$record   = end( $blocks )['attrs']['panelsData'];
			$expected = $position ? $old : $new;
			$expect( $expected === $record['grids'][0]['style']['background_image_attachment'], 'Apply the new background only on the untouched draft.' );
			$expect( $expected === $record['widgets'][0]['attachment_id'], 'Apply the new image only on the untouched draft.' );
		}
		if ( $rewrite ) {
			$destination = str_replace( $base, get_site_url(), $native );
			$expect( array() === ImportLinks::rewritten( $native, wp_slash( $destination . $destination ) ), 'An added URL must not be paired with the original list.' );
			$expect( array() === ImportLinks::rewritten( $native, wp_slash( str_replace( $base, 'https://other.invalid', $native ) ) ), 'Ignore an unrelated site.' );
		}
	} finally {
		remove_filter( 'pre_http_request', $stream, 1 );
		remove_action( 'wp_import_insert_post', $intervene, 100 );
		remove_action( 'add_attachment', $picture );
		remove_filter( 'import_post_meta_key', array( $reader, 'is_valid_meta_key' ) );
		remove_filter( 'http_request_timeout', array( $reader, 'bump_request_timeout' ) );
		wp_delete_file( $file );
		foreach ( $pages as $page ) {
			wp_delete_post( $page, true );
		}
		foreach ( $added as $attachment ) {
			wp_delete_attachment( $attachment, true );
		}
	}
}
WP_CLI::success( "$checks WordPress Importer URL checks passed." );
