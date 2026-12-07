<?php

namespace SiteOrigin\Tests\Renderer;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The CSS container breaker's rules for each kind of layout render (#1483).
 *
 * A theme turns the breaker on by naming its content container. A layout with a
 * stretched row then gets the row rules, which lay out the .so-panels-full-wrapper
 * that render_row() prints, and, when the layout owns its container, the page-wide
 * container override. A layout in a widget area owns its container on every page;
 * a post shown as a search or archive result never does (#1443).
 *
 * Each test runs in its own process: the override defines the siteorigin_css_override
 * constant, and a constant cannot be undefined. No arrow functions or anonymous
 * classes (build-toolchain parser compatibility).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class ContainerBreakerGateTest extends TestCase {
	use MockeryPHPUnitIntegration;

	const SELECTOR = '.site > .container';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( 'siteorigin_panels_setting' )->alias(
			function ( $key = '' ) {
				$settings = array(
					'tablet-width'                       => 1024,
					'mobile-width'                       => 780,
					'margin-bottom'                      => 30,
					'row-mobile-margin-bottom'           => '',
					'margin-bottom-last-row'             => false,
					'margin-sides'                       => 30,
					'inline-styles'                      => false,
					'display-empty-rows-with-background' => true,
					'responsive'                         => true,
					'tablet-layout'                      => false,
					'mobile-cell-margin'                 => 30,
					'widget-mobile-margin-bottom'        => '',
				);

				return $key === '' ? $settings : ( isset( $settings[ $key ] ) ? $settings[ $key ] : false );
			}
		);
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'is_singular' )->justReturn( false );
		Functions\when( 'is_search' )->justReturn( false );
		Functions\when( 'is_post_type_archive' )->justReturn( false );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'absint' )->alias( 'abs' );
		Functions\when( 'is_rtl' )->justReturn( false );

		$root = dirname( dirname( __DIR__ ) );
		require_once $root . '/inc/css-builder.php';
		require_once $root . '/inc/styles.php';
		require_once $root . '/inc/renderer.php';
		require_once $root . '/compat/woocommerce.php';
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A renderer built without its constructor, with the breaker on or off.
	 */
	private function renderer( $breaker = true ) {
		$reflection = new \ReflectionClass( 'SiteOrigin_Panels_Renderer' );
		$renderer   = $reflection->newInstanceWithoutConstructor();
		$container  = $reflection->getProperty( 'container' );
		$container->setAccessible( true );
		$container->setValue(
			$renderer,
			array(
				'selector'     => $breaker ? self::SELECTOR : '',
				'width'        => $breaker ? '1200px' : '',
				'full_width'   => false,
				'css_override' => $breaker,
			)
		);

		return $renderer;
	}

	/**
	 * The CSS the renderer generates for a layout of one row, stretched or not.
	 */
	private function layout_css( $renderer, $layout_id, $stretch = 'full', $cells = 1 ) {
		$panels_data = array(
			'widgets'    => array(),
			'grids'      => array( array( 'cells' => 1, 'style' => $stretch ? array( 'row_stretch' => $stretch ) : array() ) ),
			'grid_cells' => array( array( 'grid' => 0, 'index' => 0, 'weight' => 1, 'style' => array() ) ),
		);
		$layout_data = array(
			array(
				'style' => $panels_data['grids'][0]['style'],
				'cells' => $cells ? array( array( 'weight' => 1, 'style' => array(), 'widgets' => array() ) ) : array(),
			),
		);

		return $renderer->generate_css( $layout_id, $panels_data, $layout_data );
	}

	private function has_override( $css ) {
		return strpos( $css, self::SELECTOR . ' { width:auto;max-width:none' ) !== false;
	}

	/**
	 * The three row rules, each with its full declarations: rows held at the theme's width,
	 * the wrapper's flex layout, and full width cells in the wrapper below the mobile width.
	 */
	private function has_row_rules( $css ) {
		return strpos( $css, '.so-panels-full-wrapper, .panel-grid.panel-no-style, .panel-row-style:not([data-stretch-type]) { max-width:1200px;margin:0 auto }' ) !== false &&
			strpos( $css, '.so-panels-full-wrapper { display:flex;flex-wrap:nowrap;justify-content:space-between;align-items:flex-start;width:100% }' ) !== false &&
			preg_match( '/@media \(max-width:780px\)\{[^@]*\.so-panels-full-wrapper \.panel-grid-cell \{ width:100% \}/', $css ) === 1;
	}

	public function test_a_widget_area_layout_on_an_archive_gets_the_override_and_the_row_rules() {
		$renderer = $this->renderer();
		$renderer->enter_widget_area();
		$css = $this->layout_css( $renderer, 'wfooter' );
		$renderer->leave_widget_area();

		$this->assertTrue( $this->has_override( $css ) );
		$this->assertTrue( $this->has_row_rules( $css ) );
	}

	public function test_a_result_layout_on_an_archive_gets_only_the_row_rules() {
		$css = $this->layout_css( $this->renderer(), 42 );

		$this->assertFalse( $this->has_override( $css ) );
		$this->assertTrue( $this->has_row_rules( $css ) );
	}

	public function test_a_widget_area_layout_rendered_inside_a_result_still_owns_its_container() {
		$renderer = $this->renderer();
		$css      = '';
		Actions\expectDone( 'the_content' )->once()->whenHappen(
			function () use ( $renderer, &$css ) {
				$renderer->enter_widget_area();
				$css = $this->layout_css( $renderer, 'wincontent' );
				$renderer->leave_widget_area();
			}
		);
		do_action( 'the_content' );

		$this->assertTrue( $this->has_override( $css ) );
	}

	public function test_a_singular_layout_gets_the_override() {
		Functions\when( 'is_singular' )->justReturn( true );

		$this->assertTrue( $this->has_override( $this->layout_css( $this->renderer(), 42 ) ) );
	}

	public function test_the_legacy_home_layout_gets_the_override() {
		$this->assertTrue( $this->has_override( $this->layout_css( $this->renderer(), 'home' ) ) );
	}

	public function test_the_shop_page_layout_gets_the_override() {
		eval( 'class WooCommerce {}' );
		Functions\when( 'is_post_type_archive' )->justReturn( true );
		$renderer = $this->renderer();
		$css      = '';
		Actions\expectDone( 'woocommerce_archive_description' )->once()->whenHappen(
			function () use ( $renderer, &$css ) {
				$css = $this->layout_css( $renderer, 7 );
			}
		);
		do_action( 'woocommerce_archive_description' );

		$this->assertTrue( $this->has_override( $css ) );
	}

	public function test_every_stretch_type_gets_the_rules() {
		foreach ( array( 'full', 'full-width-stretch', 'full-stretched', 'full-stretched-padded' ) as $stretch ) {
			$this->assertTrue( $this->has_row_rules( $this->layout_css( $this->renderer(), 42, $stretch ) ), $stretch );
		}
	}

	public function test_a_stretched_row_with_no_cells_still_gets_the_rules() {
		Functions\when( 'is_singular' )->justReturn( true );
		$css = $this->layout_css( $this->renderer(), 42, 'full', 0 );

		$this->assertTrue( $this->has_override( $css ) );
		$this->assertTrue( $this->has_row_rules( $css ) );
	}

	public function test_a_layout_with_no_stretched_row_gets_no_rules() {
		Functions\when( 'is_singular' )->justReturn( true );
		$css = $this->layout_css( $this->renderer(), 42, false );

		$this->assertFalse( $this->has_override( $css ) );
		$this->assertFalse( $this->has_row_rules( $css ) );
	}

	public function test_a_stretched_result_does_not_give_a_later_unstretched_layout_the_rules() {
		$renderer = $this->renderer();
		$this->layout_css( $renderer, 42 );
		$renderer->enter_widget_area();
		$css = $this->layout_css( $renderer, 'wfooter', false );
		$renderer->leave_widget_area();

		$this->assertFalse( $this->has_override( $css ) );
		$this->assertFalse( $this->has_row_rules( $css ) );
	}

	public function test_no_rules_without_the_breaker() {
		Functions\when( 'is_singular' )->justReturn( true );
		$css = $this->layout_css( $this->renderer( false ), 42 );

		$this->assertFalse( $this->has_override( $css ) );
		$this->assertFalse( $this->has_row_rules( $css ) );
		$this->assertStringNotContainsString( 'so-panels-full-wrapper', $css );
	}

	public function test_a_theme_that_defines_the_constant_first_gets_no_rules() {
		define( 'siteorigin_css_override', true );
		Functions\when( 'is_singular' )->justReturn( true );
		$css = $this->layout_css( $this->renderer(), 42 );

		$this->assertFalse( $this->has_override( $css ) );
		$this->assertFalse( $this->has_row_rules( $css ) );
	}

	public function test_each_qualifying_layout_gets_the_override_and_the_constant_is_defined() {
		Functions\when( 'is_singular' )->justReturn( true );
		$renderer = $this->renderer();

		// The first layout's CSS can be generated and thrown away; the next layout still needs the override.
		$this->layout_css( $renderer, 42 );
		$second = $this->layout_css( $renderer, 43 );

		$this->assertTrue( defined( 'siteorigin_css_override' ) );
		$this->assertTrue( $this->has_override( $second ) );
		$this->assertTrue( $this->has_row_rules( $second ) );
	}

	public function test_the_widget_area_depth_returns_to_zero() {
		$renderer = $this->renderer();
		$renderer->enter_widget_area();
		$renderer->enter_widget_area();
		$renderer->leave_widget_area();
		$renderer->leave_widget_area();
		$renderer->leave_widget_area();

		$this->assertFalse( $this->has_override( $this->layout_css( $renderer, 42 ) ) );
		$renderer->enter_widget_area();
		$this->assertTrue( $this->has_override( $this->layout_css( $renderer, 43 ) ) );
	}

	public function test_a_result_layout_rendered_again_in_a_widget_area_needs_its_css_refreshed() {
		$renderer = $this->renderer();
		$refresh  = new \ReflectionMethod( 'SiteOrigin_Panels_Renderer', 'needs_container_css_refresh' );
		$refresh->setAccessible( true );

		$this->layout_css( $renderer, 42 );
		$this->assertFalse( $refresh->invoke( $renderer, 42 ), 'not while it is still a result' );

		$renderer->enter_widget_area();
		$this->assertTrue( $refresh->invoke( $renderer, 42 ) );

		$this->layout_css( $renderer, 42 );
		$this->assertFalse( $refresh->invoke( $renderer, 42 ), 'only once' );
		$this->assertFalse( $refresh->invoke( $renderer, 99 ), 'never for a layout with no CSS yet' );
	}
}
