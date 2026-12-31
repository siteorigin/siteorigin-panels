<?php
namespace SiteOrigin\Panels;

/** SiteOrigin plugins share one explicit choice and one piece of upgrade history per site. */
final class CssMode {
	const OPTION = 'siteorigin_css_mode';
	const MARKER = 'siteorigin_css_legacy';

	private static $layout;

	/** Inspect the version before the upgrade callback records the new one. */
	public static function discover() {
		if ( is_multisite() && 'switch_blog' === current_action() && ! \SiteOrigin\Shared\NetworkSites::ready() ) {
			return;
		}
		if ( get_option( self::MARKER ) ) {
			return;
		}
		$active = get_option( 'siteorigin_panels_active_version' );
		$first  = get_option( 'siteorigin_panels_initial_version' );
		foreach ( array( $first, $active ) as $version ) {
			if ( is_string( $version ) && $version !== '' && version_compare( $version, '3.0', '<' ) ) {
				add_option( self::MARKER, 1 );
				return;
			}
		}
		// Older versions could leave only their options after being deactivated.
		if ( ! $active && ! $first && Settings::stored() !== null ) {
			add_option( self::MARKER, 1 );
		}
	}

	public static function automatic(): string {
		return get_option( self::MARKER ) ? 'legacy' : 'modern';
	}

	private static function valid( $mode ): bool {
		return $mode === 'legacy' || $mode === 'modern';
	}

	private static function setting(): string {
		$value = get_option( self::OPTION );
		return self::valid( $value ) ? $value : 'auto';
	}

	public static function current(): string {
		return self::active() ? self::$layout['mode'] : self::resolve();
	}

	/** A switched site, translated preview or nested layout can make a different choice. */
	private static function active(): bool {
		return self::$layout !== null &&
			self::$layout['blog'] === get_current_blog_id() &&
			self::$layout['locale'] === ( $GLOBALS['wp_locale'] ?? null ) &&
			self::$layout['language'] === did_action( 'wpml_switch_language' );
	}

	/** Reuse the decision only while emitting one layout and its own stylesheet. */
	public static function forLayout( $id, callable $output ) {
		if ( self::active() && self::$layout['id'] === $id ) {
			return $output();
		}
		$parent       = self::$layout;
		self::$layout = array(
			'id'       => $id,
			'blog'     => get_current_blog_id(),
			'locale'   => $GLOBALS['wp_locale'] ?? null,
			'language' => did_action( 'wpml_switch_language' ),
			'mode'     => self::resolve(),
		);
		try {
			return $output();
		} finally {
			self::$layout = $parent;
		}
	}

	private static function resolve(): string {
		$option   = self::setting();
		$mode     = $option === 'auto' ? self::automatic() : $option;
		$filtered = apply_filters( 'siteorigin_css_mode', $mode );
		return CssPreview::mode() ?: ( self::valid( $filtered ) ? $filtered : $mode );
	}

	public static function save( $value ) {
		if ( self::valid( $value ) ) {
			update_option( self::OPTION, $value );
		} elseif ( $value === 'auto' ) {
			delete_option( self::OPTION );
		}
	}

	public static function label( string $mode ): string {
		return $mode === 'legacy' ? __( 'Classic', 'siteorigin-panels' ) : __( 'Modern', 'siteorigin-panels' );
	}

	public static function field() {
		$options = array(
			/* translators: %s is the name of the default style, Classic or Modern. */
			'auto'   => sprintf( __( 'Automatic (%s)', 'siteorigin-panels' ), self::label( self::automatic() ) ),
			'legacy' => self::label( 'legacy' ),
			'modern' => self::label( 'modern' ),
		);
		$current = self::setting();
		echo '<div class="so-pref-row" data-field="siteorigin-css-mode legacy styles">';
		echo '<label for="so-pref-siteorigin-css-mode">', esc_html__( 'SiteOrigin styles', 'siteorigin-panels' ), '</label>';
		echo '<select id="so-pref-siteorigin-css-mode" name="siteorigin_css_mode" aria-describedby="so-css-mode-hint">';
		foreach ( $options as $value => $label ) {
			echo '<option value="', esc_attr( $value ), '"', selected( $current, $value, false ), '>', esc_html( $label ), '</option>';
		}
		echo '</select><p class="description" id="so-css-mode-hint">';
		esc_html_e( 'Classic keeps the layout and widget styles used before the upgrade. Modern uses CSS Grid. You can switch back here at any time without changing your pages.', 'siteorigin-panels' );
		echo '</p>';
		CssPreview::links();
		echo '</div>';
	}
}
