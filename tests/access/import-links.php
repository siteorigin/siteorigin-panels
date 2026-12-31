<?php
/**
 * Run the WordPress Importer with its URL rewrite checkbox both on and off.
 * Use a disposable, offline WordPress installation. No remote files are fetched.
 */
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\ImportLinks;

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
	$intervene                 = static function ( $id, $original, $fields ) use ( &$pages, $slug ) {
		if ( is_wp_error( $id ) || 0 !== strpos( $fields['post_title'], $slug ) ) {
			return;
		}
		$pages[] = $id;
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
		$layout      = array(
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
		$native      = get_comment_delimited_block_content( 'core/image', array(), '<figure class="wp-block-image"><img src="' . $url . '" alt="Quay"/></figure>' );
		$layoutBlock = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $layout ), '' );
		$xml         = '<?xml version="1.0"?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/"><channel>' .
			'<title>Harbour</title><link>' . $base . '</link><wp:wxr_version>1.2</wp:wxr_version><wp:base_site_url>' . $base . '</wp:base_site_url><wp:base_blog_url>' . $base . '</wp:base_blog_url>';
		foreach ( array( 'first', 'second', 'photo' ) as $index => $suffix ) {
			$photo = 'photo' === $suffix;
			$title = $slug . '-' . $suffix;
			$guid  = $photo ? $url : $base . '/' . $title;
			$xml  .= '<item><title>' . $title . '</title><link>' . $guid . '</link><guid>' . $guid . '</guid><dc:creator>author</dc:creator>' .
				'<wp:post_id>' . ( $photo ? $old : $old + 1 + $index ) . '</wp:post_id><wp:post_name>' . $title . '</wp:post_name>' .
				'<wp:post_date>2024-10-14 09:39:00</wp:post_date><wp:post_date_gmt>2024-10-14 09:39:00</wp:post_date_gmt>' .
				'<wp:post_type>' . ( $photo ? 'attachment' : 'page' ) . '</wp:post_type><wp:status>' . ( $photo ? 'inherit' : 'draft' ) . '</wp:status>' .
				'<wp:post_parent>0</wp:post_parent><wp:menu_order>0</wp:menu_order><wp:ping_status>closed</wp:ping_status><wp:comment_status>closed</wp:comment_status>' .
				'<content:encoded><![CDATA[' . ( $photo ? '' : $native . $layoutBlock ) . ']]></content:encoded><excerpt:encoded></excerpt:encoded>' .
				( $photo ? '<wp:attachment_url>' . $url . '</wp:attachment_url>' : '' ) . '</item>';
		}
		$xml .= '</channel></rss>';
		$expect( strlen( $xml ) === file_put_contents( $file, $xml ), 'Write a valid import file.' );
		ob_start();
		try {
			$reader->import( $file, array( 'rewrite_urls' => $rewrite ) );
		} finally {
			ob_end_clean();
		}
		$expect( $reader->options['rewrite_urls'] === $rewrite && 1 === $requests && 2 === count( $pages ), 'The importer did not run both pages and the photo.' );
		$new = $reader->processed_posts[ $old ] ?? 0;
		$expect( $new && $new !== $old && in_array( $new, $added, true ), 'WordPress did not reassign the attachment.' );
		$dest = wp_get_attachment_url( $new );
		$expect( $dest && isset( $reader->url_remap[ $rewrite ? str_replace( $base, get_site_url(), $url ) : $url ] ), 'The two phases of the import did not run as expected.' );
		foreach ( $pages as $position => $id ) {
			$body = get_post_field( 'post_content', $id, 'raw' );
			$expect( false !== strpos( $body, 'src="' . $dest . '" alt="Quay"' ), 'Keep the native image at its imported location.' );
			$expect( ( 1 === $position ) === ( 0 === strpos( $body, '<p>Newer edit</p>' ) ), 'Keep independent edits.' );
			$blocks   = parse_blocks( $body );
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
