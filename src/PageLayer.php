<?php
namespace SiteOrigin\Panels;

/** PageLayer runs its own template content filter before the main loop. */
final class PageLayer {
	public $panelsDisabled = false;

	public static function single(): self {
		static $manager;
		if ( ! $manager ) {
			$manager = new self();
		}
		return $manager;
	}

	public function __construct() {
		foreach ( array( 'get_header', 'get_footer' ) as $action ) {
			add_action( $action, array( $this, 'template_detection' ), 1 );
		}
		add_action( 'loop_start', array( $this, 'enable_panels_in_content' ) );
		add_filter( 'siteorigin_panels_filter_content_enabled', array( $this, 'allowed' ) );
	}

	public function allowed( $enabled ) {
		return $this->panelsDisabled ? false : $enabled;
	}

	public function template_detection() {
		$name = current_filter() === 'get_header' ? 'template_header' : 'template_footer';
		if ( ! empty( $GLOBALS['pagelayer']->$name ) ) {
			$this->panelsDisabled = true;
		}
	}

	public function enable_panels_in_content( $query ) {
		if ( $this->panelsDisabled && is_object( $query ) && $query->is_main_query() ) {
			$this->panelsDisabled = false;
		}
	}
}
