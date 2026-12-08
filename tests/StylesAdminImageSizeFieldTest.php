<?php

namespace SiteOrigin\Tests;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * The Background Image Size style field (#1391).
 *
 * get_image_sizes() gives "full" and "thumb" translated labels and every other
 * size its dimensions. Each option shows the translated label when there is
 * one, and the size name with its dimensions otherwise. Option values, and so
 * saved styles, are the size names.
 *
 * Each test runs in a SEPARATE PROCESS so the real SiteOrigin_Panels_Styles_Admin
 * loads instead of the stand-in other tests in this suite declare.
 *
 * Build-toolchain note: this file avoids arrow functions and anonymous classes
 * because the i18n .pot extraction's bundled php-parser cannot parse them.
 *
 * @package siteorigin-panels
 */
class StylesAdminImageSizeFieldTest extends SiteOriginTests {
	protected function setUp(): void {
		parent::setUp();

		// Mark translated text, so a label that skips __() shows without the mark.
		Functions\when( '__' )->alias(
			function ( $text ) {
				return '[fr] ' . $text;
			}
		);
		Functions\when( 'esc_html' )->alias( 'htmlspecialchars' );
		Functions\when( 'esc_attr' )->alias( 'htmlspecialchars' );
		Functions\when( 'selected' )->alias(
			function ( $selected, $current ) {
				if ( (string) $selected === (string) $current ) {
					echo " selected='selected'";
				}
			}
		);
		Functions\when( 'get_intermediate_image_sizes' )->justReturn(
			array( 'thumbnail', 'medium', 'hero_banner' )
		);
		Functions\when( 'get_option' )->alias(
			function ( $name ) {
				$options = array(
					'thumbnail_size_w' => 150,
					'thumbnail_size_h' => 150,
					'thumbnail_crop'   => 1,
					'medium_size_w'    => 300,
					'medium_size_h'    => 300,
					'medium_crop'      => 0,
				);

				return isset( $options[ $name ] ) ? $options[ $name ] : false;
			}
		);

		$GLOBALS['_wp_additional_image_sizes'] = array(
			'hero_banner' => array(
				'width'  => 1600,
				'height' => 600,
				'crop'   => true,
			),
		);

		// inc/styles-admin.php calls SiteOrigin_Panels_Styles::single() at file scope.
		if ( ! class_exists( 'SiteOrigin_Panels_Styles', false ) ) {
			eval(
				'class SiteOrigin_Panels_Styles {'
				. ' public static function single() {'
				. '  static $single;'
				. '  if ( $single === null ) { $single = new self(); }'
				. '  return $single;'
				. ' }'
				. '}'
			);
		}

		if ( ! class_exists( 'SiteOrigin_Panels_Styles_Admin', false ) ) {
			require dirname( __DIR__ ) . '/inc/styles-admin.php';
		}

		// Canary: the real class, not a stand-in, renders the field.
		$this->assertTrue(
			method_exists( 'SiteOrigin_Panels_Styles_Admin', 'render_style_field' ),
			'Expected the REAL SiteOrigin_Panels_Styles_Admin; a test stub claimed the class name first.'
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_wp_additional_image_sizes'] );
		parent::tearDown();
	}

	/**
	 * Render the field and return its options as value => array( label, selected ).
	 *
	 * @param string $current The stored size.
	 *
	 * @return array
	 */
	private function render_options( $current ) {
		ob_start();
		\SiteOrigin_Panels_Styles_Admin::single()->render_style_field(
			array(
				'name'  => 'Background Image Size',
				'type'  => 'image_size',
				'group' => 'design',
			),
			$current,
			'background_image_size',
			array()
		);
		$html = ob_get_clean();

		$doc = new \DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR );

		$options = array();
		foreach ( $doc->getElementsByTagName( 'option' ) as $option ) {
			$options[ $option->getAttribute( 'value' ) ] = array(
				trim( $option->textContent ),
				$option->hasAttribute( 'selected' ),
			);
		}

		return $options;
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_each_size_shows_its_label_and_keeps_its_value() {
		$this->assertSame(
			array(
				'full'        => array( '[fr] Full', false ),
				'thumb'       => array( '[fr] Thumbnail (Theme-defined)', true ),
				'thumbnail'   => array( 'Thumbnail (150x150)', false ),
				'medium'      => array( 'Medium (300x300)', false ),
				'hero_banner' => array( 'Hero Banner (1600x600)', false ),
			),
			$this->render_options( 'thumb' )
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_stored_size_is_selected() {
		$selected = array();
		foreach ( $this->render_options( 'hero_banner' ) as $value => $option ) {
			if ( $option[1] ) {
				$selected[] = $value;
			}
		}

		$this->assertSame( array( 'hero_banner' ), $selected );
	}
}
