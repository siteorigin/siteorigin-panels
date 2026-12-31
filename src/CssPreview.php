<?php
namespace SiteOrigin\Panels;

/** A signed link affects exactly one page view, on the current site and account. */
final class CssPreview {
	const KEY   = 'so_styles_preview';
	const NONCE = '_so_style_nonce';

	private static $site;
	private static $preview = '';

	public static function mode(): string {
		return self::$preview !== '' && self::$site === get_current_blog_id() ? self::$preview : '';
	}

	private static function action( string $mode ): string {
		return 'so_styles_' . get_current_blog_id() . '_' . $mode;
	}

	public static function start() {
		if ( is_admin() || wp_doing_ajax() ) {
			return;
		}
		add_action( 'admin_bar_menu', array( self::class, 'toolbar' ), 102 );
		$mode  = $_GET[ self::KEY ] ?? '';
		$token = $_GET[ self::NONCE ] ?? '';
		if ( ! in_array( $mode, array( 'legacy', 'modern' ), true ) || ! is_string( $token ) ||
			! current_user_can( 'manage_options' ) || ! wp_verify_nonce( $token, self::action( $mode ) ) ) {
			return;
		}
		self::$site    = get_current_blog_id();
		self::$preview = $mode;
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		add_filter( 'wp_headers', array( self::class, 'headers' ), 999 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'wp_footer', array( self::class, 'bar' ), 90 );
	}

	public static function headers( $headers ) {
		if ( self::mode() ) {
			$headers['Cache-Control']   = 'no-store, private, max-age=0';
			$headers['Referrer-Policy'] = 'no-referrer';
			$headers['X-Robots-Tag']    = 'noindex, nofollow';
		}
		return $headers;
	}

	public static function assets() {
		if ( self::mode() ) {
			wp_enqueue_style( 'siteorigin-css-preview', siteorigin_panels_url( 'assets/css-preview.css' ), array(), Editor::version( 'css-preview.css' ) );
		}
	}

	private static function page(): string {
		if ( is_singular() ) {
			$url = get_permalink( get_queried_object_id() );
			if ( is_string( $url ) && $url ) {
				return $url;
			}
		}
		if ( is_front_page() ) {
			return home_url( '/' );
		}
		if ( is_post_type_archive( 'product' ) && Shop::catalogPageId() ) {
			// WooCommerce redirects a plain shop page permalink to the product
			// archive and drops the signed parameters along the way.
			$archive = get_post_type_archive_link( 'product' );
			return is_string( $archive ) ? $archive : '';
		}
		return '';
	}

	public static function url( string $mode, string $url ): string {
		if ( ! current_user_can( 'manage_options' ) || ! in_array( $mode, array( 'legacy', 'modern' ), true ) ) {
			return '';
		}
		$home = wp_parse_url( home_url() );
		$page = wp_parse_url( $url );
		if ( ! isset( $page['scheme'], $page['host'] ) || isset( $page['user'] ) ||
			$page['scheme'] !== $home['scheme'] || $page['host'] !== $home['host'] ||
			( $page['port'] ?? null ) !== ( $home['port'] ?? null ) ) {
			return '';
		}
		return add_query_arg(
			array(
				self::KEY   => $mode,
				self::NONCE => wp_create_nonce( self::action( $mode ) ),
			),
			$url
		);
	}

	public static function links() {
		echo '<p class="description">';
		foreach ( array( 'legacy', 'modern' ) as $mode ) {
			echo '<a target="_blank" rel="noopener noreferrer" href="', esc_url( self::url( $mode, home_url( '/' ) ) ), '">';
			echo $mode === 'legacy' ? esc_html__( 'Preview Classic', 'siteorigin-panels' ) : esc_html__( 'Preview Modern', 'siteorigin-panels' );
			echo '</a> &nbsp; ';
		}
		esc_html_e( 'Preview the home page here, or use the toolbar on any page. Only you see the preview.', 'siteorigin-panels' );
		echo '</p>';
	}

	public static function toolbar( $bar ) {
		if ( is_admin() || self::mode() || ! current_user_can( 'manage_options' ) || is_preview() ) {
			return;
		}
		$page = self::page();
		if ( $page === '' ) {
			return;
		}
		$next = CssMode::current() === 'legacy' ? 'modern' : 'legacy';
		$link = self::url( $next, $page );
		if ( $link ) {
			$bar->add_node(
				array(
					'parent' => 'site-name',
					'id'     => 'so-css-preview',
					'title'  => $next === 'modern' ? __( 'Preview Modern styles', 'siteorigin-panels' ) : __( 'Preview Classic styles', 'siteorigin-panels' ),
					'href'   => $link,
				)
			);
		}
	}

	public static function bar() {
		$mode = self::mode();
		if ( ! $mode || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$page  = self::page() ?: home_url( '/' );
		$other = $mode === 'modern' ? 'legacy' : 'modern';
		echo '<nav id="so-css-preview" aria-label="', esc_attr__( 'SiteOrigin style preview', 'siteorigin-panels' ), '">';
		/* translators: %s is the name of the style being previewed. */
		echo '<strong>', esc_html( sprintf( __( 'Private preview of %s styles', 'siteorigin-panels' ), CssMode::label( $mode ) ) ), '</strong>';
		echo '<a href="', esc_url( self::url( $other, $page ) ), '">';
		echo $other === 'legacy' ? esc_html__( 'Compare Classic', 'siteorigin-panels' ) : esc_html__( 'Compare Modern', 'siteorigin-panels' );
		echo '</a><a href="', esc_url( admin_url( 'options-general.php?page=siteorigin_panels#so-layout' ) ), '">';
		esc_html_e( 'Style settings', 'siteorigin-panels' );
		echo '</a><a href="', esc_url( $page ), '">', esc_html__( 'Exit preview', 'siteorigin-panels' ), '</a></nav>';
	}
}
