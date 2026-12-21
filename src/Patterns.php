<?php
namespace SiteOrigin\Panels;

/** Share the starter layouts with WordPress's block and site editor inserters. */
final class Patterns {
	const GROUP = 'siteorigin-panels';

	private static function library(): array {
		return array(
			'feature'  => array(
				'title'       => __( 'Editorial feature', 'siteorigin-panels' ),
				'description' => __( 'An opening statement, a pull quote and a short reading list.', 'siteorigin-panels' ),
			),
			'services' => array(
				'title'       => __( 'Services', 'siteorigin-panels' ),
				'description' => __( 'Three service cards and a guided first step for new clients.', 'siteorigin-panels' ),
			),
			'event'    => array(
				'title'       => __( 'Event programme', 'siteorigin-panels' ),
				'description' => __( 'A workshop introduction and a schedule with times in a separate column.', 'siteorigin-panels' ),
			),
			'profile'  => array(
				'title'       => __( 'Creative profile', 'siteorigin-panels' ),
				'description' => __( 'A biography, selected projects and a contact section.', 'siteorigin-panels' ),
			),
		);
	}

	public static function register() {
		global $wp_version;
		if ( ! function_exists( 'register_block_pattern' ) ) {
			return;
		}
		if ( ! \WP_Block_Pattern_Categories_Registry::get_instance()->is_registered( self::GROUP ) ) {
			register_block_pattern_category( self::GROUP, array( 'label' => __( 'SiteOrigin', 'siteorigin-panels' ) ) );
		}
		foreach ( self::library() as $key => $item ) {
			$slug = self::GROUP . '/' . $key;
			if ( \WP_Block_Patterns_Registry::get_instance()->is_registered( $slug ) ) {
				continue;
			}
			$item['categories']    = array( self::GROUP );
			$item['blockTypes']    = array( Editor::BLOCK );
			$item['viewportWidth'] = 1000;
			$item['keywords']      = array( 'SiteOrigin', __( 'Page Builder', 'siteorigin-panels' ) );
			// WordPress 6.5+ can defer rendering until the pattern is requested.
			if ( version_compare( $wp_version, '6.5', '>=' ) ) {
				$item['filePath'] = __DIR__ . '/patterns/' . $key . '.php';
			} else {
				$item['content'] = self::content( $key );
			}
			register_block_pattern( $slug, $item );
		}
	}

	public static function content( string $key ): string {
		if ( ! isset( self::library()[ $key ] ) ) {
			return '';
		}
		$file = dirname( __DIR__ ) . '/editor/patterns/' . $key . '.json';
		if ( ! is_readable( $file ) ) {
			return '';
		}
		$source = Layout::decode( file_get_contents( $file ) );
		$layout = Layout::validate( $source['panels_data'] ?? null );
		return $layout ? serialize_block( Blocks::block( $layout ) ) : '';
	}
}
