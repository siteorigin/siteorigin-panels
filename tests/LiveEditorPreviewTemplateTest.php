<?php

use SiteOrigin\Tests\SiteOriginTests;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * tpl/live-editor-preview.php renders a layout only for a request with a valid
 * live-editor-preview nonce, whichever code includes it.
 */
class LiveEditorPreviewTemplateTest extends SiteOriginTests {

	protected function setUp(): void {
		parent::setUp();

		foreach ( array( 'ABSPATH' => '/', 'SITEORIGIN_PANELS_CSS_SUFFIX' => '', 'SITEORIGIN_PANELS_VERSION' => 'dev' ) as $name => $value ) {
			if ( ! defined( $name ) ) {
				define( $name, $value );
			}
		}

		Functions\when( 'wp_verify_nonce' )->alias(
			function ( $nonce, $action ) {
				return $nonce === 'valid' && $action === 'live-editor-preview' ? 1 : false;
			}
		);
	}

	protected function tearDown(): void {
		unset( $_REQUEST['_panelsnonce'], $_POST['live_editor_panels_data'] );
		parent::tearDown();
	}

	/**
	 * Include the template, with any PHP warning or notice thrown.
	 *
	 * @return string What it printed.
	 */
	private function render() {
		set_error_handler(
			function ( $severity, $message ) {
				throw new ErrorException( $message, 0, $severity );
			}
		);
		ob_start();
		try {
			include __DIR__ . '/../tpl/live-editor-preview.php';
		} finally {
			$html = ob_get_clean();
			restore_error_handler();
		}

		return $html;
	}

	public static function refused_nonces() {
		return array(
			'missing'      => array( null ),
			'empty'        => array( '' ),
			'zero'         => array( '0' ),
			'invalid'      => array( 'invalid' ),
			'array'        => array( array( 'valid' ) ),
			'nested array' => array( array( array( 'valid' ) ) ),
		);
	}

	#[DataProvider( 'refused_nonces' )]
	public function test_prints_and_enqueues_nothing_without_a_valid_nonce( $nonce ) {
		if ( $nonce !== null ) {
			$_REQUEST['_panelsnonce'] = $nonce;
		}
		$_POST['live_editor_panels_data'] = '{"widgets":[]}';
		Functions\expect( 'wp_enqueue_style' )->never();
		Functions\expect( 'wp_head' )->never();
		Functions\expect( 'wp_footer' )->never();

		$this->assertSame( '', $this->render() );
	}

	public function test_renders_with_a_valid_nonce() {
		$_REQUEST['_panelsnonce'] = 'valid';
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'siteorigin_panels_url' )->returnArg();
		Functions\when( 'language_attributes' )->justReturn();
		Functions\when( 'bloginfo' )->justReturn();
		Functions\when( 'body_class' )->justReturn();
		Functions\expect( 'wp_enqueue_style' )->once();
		Functions\expect( 'wp_head' )->once();
		Functions\expect( 'wp_footer' )->once();

		$this->assertStringContainsString( '<div class="entry-content">', $this->render() );
	}
}
