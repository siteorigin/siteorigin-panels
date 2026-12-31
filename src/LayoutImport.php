<?php
namespace SiteOrigin\Panels;

/**
 * A complete WordPress export can have historical keys and no existing post.
 * Only the importer can create this per-insert context. It supplies ordering,
 * never trusted widget settings. Ordinary edits still need a saved source.
 */
final class LayoutImport {
	const BACKUP = '_so_panels_import_source';
	const FIELD  = '_so_panels_wxr';
	const ACTION = 'so_panels_import_download';

	private $source;
	private $post;
	private $site;
	private $issues = array();

	public static function register() {
		add_action( 'import_start', array( ImportedMedia::class, 'register' ) );
		add_filter( 'wp_import_post_data_processed', array( self::class, 'start' ), 99 );
		add_action( 'wp_import_insert_post', array( self::class, 'finish' ), 10, 3 );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'download' ) );
	}

	private function __construct( int $post, string $source ) {
		$this->source = $source;
		$this->post   = $post;
		$this->site   = get_current_blog_id();
	}

	public static function start( $fields ) {
		$source = $fields['post_content'] ?? null;
		$id     = (int) ( $fields['import_id'] ?? 0 );
		if ( $id > 0 && empty( $fields['ID'] ) && is_string( $source ) && Sources::hasLayout( $source ) ) {
			$fields[ self::FIELD ] = new self( $id, $source );
		}
		return $fields;
	}

	public static function context( $fields, string $body ) {
		$entry = $fields[ self::FIELD ] ?? null;
		if ( $entry instanceof self && $entry->source === $body && empty( $fields['ID'] ) &&
			(int) ( $fields['import_id'] ?? 0 ) === $entry->post && $entry->site === get_current_blog_id() ) {
			return $entry;
		}
		return null;
	}

	/** A damaged node must neither execute nor erase the rest of the page. */
	public function retain( string $reason ): array {
		$this->issues[] = $reason;
		return Blocks::block( Layout::emptyLayout(), array(), true );
	}

	public function needsReview(): bool {
		return ! empty( $this->issues );
	}

	public static function finish( $post, $old, $fields ) {
		$entry = $fields[ self::FIELD ] ?? null;
		if ( ! $entry instanceof self || (int) $old !== $entry->post || $entry->site !== get_current_blog_id() ||
			is_wp_error( $post ) || ! $post || ! $entry->needsReview() ) {
			return;
		}
		$record  = array(
			'content' => $entry->source,
			'issues'  => $entry->issues,
		);
		$saved   = add_post_meta( $post, self::BACKUP, wp_slash( $record ), true );
		$message = $saved
			? __( 'The imported layout needs repair. The original content is available from the draft editor.', 'siteorigin-panels' )
			: __( 'The imported layout needs repair. Keep the original WordPress export. The backup could not be saved.', 'siteorigin-panels' );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::warning( '#' . (int) $post . ' ' . $message );
		} else {
			Admin::notice( $message );
		}
	}

	private static function record( int $id ) {
		if ( $id <= 0 || ! current_user_can( 'import' ) || ! current_user_can( 'edit_post', $id ) ) {
			return null;
		}
		$data = get_post_meta( $id, self::BACKUP, true );
		return is_array( $data ) && is_string( $data['content'] ?? null ) && ! empty( $data['issues'] ) ? $data : null;
	}

	public static function notice() {
		global $pagenow;
		if ( $pagenow !== 'post.php' ) {
			return;
		}
		$id = (int) get_the_ID();
		if ( ! self::record( $id ) ) {
			return;
		}
		$url     = add_query_arg(
			array(
				'action'   => self::ACTION,
				'post'     => $id,
				'_wpnonce' => wp_create_nonce( self::ACTION . $id ),
			),
			admin_url( 'admin-post.php' )
		);
		$message = __( 'WordPress imported this document with incomplete SiteOrigin layouts. Review the empty Layout blocks before publishing.', 'siteorigin-panels' );
		$label   = __( 'Download the original block content', 'siteorigin-panels' );
		if ( Editor::isBlock() ) {
			// The block editor hides the normal admin notice area.
			$notice = wp_json_encode(
				array(
					'warning',
					$message,
					array(
						'id'      => 'siteorigin-import-review',
						'actions' => array(
							array(
								'label' => $label,
								'url'   => $url,
							),
						),
					),
				),
				JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
			);
			if ( $notice && wp_add_inline_script( 'wp-edit-post', 'wp.domReady(function(){wp.data.dispatch("core/notices").createNotice(...' . $notice . ');});' ) ) {
				return;
			}
		}
		echo '<div class="notice notice-warning"><p>';
		echo esc_html( $message ), ' <a href="', esc_url( $url ), '">', esc_html( $label );
		echo '</a></p></div>';
	}

	public static function download() {
		$id = absint( $_GET['post'] ?? 0 );
		check_admin_referer( self::ACTION . $id );
		$record = self::record( $id );
		if ( ! $record ) {
			wp_die( esc_html__( 'The original document is unavailable.', 'siteorigin-panels' ), '', array( 'response' => 403 ) );
		}
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: text/plain; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="siteorigin-import-' . (int) $id . '.txt"' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Original bytes of a plain text download.
		echo $record['content'];
		exit;
	}
}
