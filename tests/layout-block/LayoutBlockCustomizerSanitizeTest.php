<?php

namespace SiteOrigin\Tests;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

if ( ! class_exists( 'SiteOrigin_Panels', false ) ) {
	eval(
		'class SiteOrigin_Panels {'
		. ' public static $instance_resolver = null;'
		. ' public static $renderer = null;'
		. ' public static function get_widget_instance( $class ) {'
		. '   return self::$instance_resolver ? call_user_func( self::$instance_resolver, $class ) : null;'
		. ' }'
		. ' public static function renderer() {'
		. '   return self::$renderer;'
		. ' }'
		. '}'
	);
}

// The same WP_Error stub the other tests in this suite define, so whichever
// file loads first, every test gets the full stub.
if ( ! class_exists( 'WP_Error', false ) ) {
	eval(
		'class WP_Error {'
		. ' public $code; public $message; public $data;'
		. ' public function __construct( $code = "", $message = "", $data = array() ) {'
		. '   $this->code = $code; $this->message = $message; $this->data = $data;'
		. ' }'
		. ' public function get_error_code() { return $this->code; }'
		. ' public function get_error_message() { return $this->message; }'
		. ' public function get_error_data() { return $this->data; }'
		. '}'
	);
}

/**
 * Widget stub that counts update() calls, so a test can prove a Customizer
 * read never runs a widget's save-time sanitizer.
 */
class CustomizerSanitizeCountingWidgetStub {
	public $update_calls = 0;

	public function update( $new, $old ) {
		$this->update_calls++;

		return $new;
	}
}

/**
 * Stand-in for the global WP_Customize_Manager: the values this request posted
 * and the changeset's per-setting data. unsanitized_post_values() merges them
 * as core does (POST over the changeset) unless asked to exclude the changeset,
 * and records the arguments it was called with.
 */
class CustomizerSanitizeManagerStub {
	public $posted = array();
	public $changeset = array();
	public $post_values_args = array();

	public function unsanitized_post_values( $args = array() ) {
		$this->post_values_args[] = $args;

		if ( ! empty( $args['exclude_changeset'] ) ) {
			return $this->posted;
		}

		$values = array();
		foreach ( $this->changeset as $id => $entry ) {
			if ( is_array( $entry ) && array_key_exists( 'value', $entry ) ) {
				$values[ $id ] = $entry['value'];
			}
		}

		return array_merge( $values, $this->posted );
	}

	public function changeset_data() {
		return $this->changeset;
	}
}

/**
 * Stand-in for a WP_Customize_Setting: only its ID is read.
 */
class CustomizerSanitizeSettingStub {
	public $id;

	public function __construct( $id ) {
		$this->id = $id;
	}
}

/**
 * The Customizer read floor for Layout Blocks in block widgets
 * (SiteOrigin_Panels_Compat_Layout_Block::customizer_widget_block_setting_args()
 * and floor_customizer_widget_block()).
 *
 * Every Customizer read of a changed widget_block[N] setting (the controls
 * pane, the preview, selective refresh, a shared preview link, Publish) runs
 * the setting's sanitize callback. The floor applies kses_deep() to every
 * Layout Block's widgets when the viewer or the setting's author lacks
 * unfiltered_html, first undoing the &amp; that core's kses leaves for a viewer
 * without it, and runs no widget update() and no save-time filter.
 *
 * Self-contained per this suite's conventions; avoids arrow functions and
 * anonymous classes; `: void` return types on setUp()/tearDown() are required
 * by PHPUnit 12.
 */
class LayoutBlockCustomizerSanitizeTest extends TestCase {
	use MockeryPHPUnitIntegration;

	/** @var array<int, bool> unfiltered_html by user ID; the current user is 1. */
	private $can_unfiltered = array();

	/** @var string[] Filter tags applied during the test. */
	private $applied_filters = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->can_unfiltered  = array( 1 => false );
		$this->applied_filters = array();
		$test                  = $this;

		Functions\when( '__' )->returnArg();

		Functions\when( 'apply_filters' )->alias(
			function ( $tag, $value = null ) use ( $test ) {
				$test->record_filter( $tag );

				return $value;
			}
		);

		// wp_kses_post(): remove script elements and inline handlers, enough to
		// show the floor ran.
		Functions\when( 'wp_kses_post' )->alias(
			function ( $value ) {
				$value = preg_replace( '#<script\b[^>]*>.*?</script>#is', '', (string) $value );

				return preg_replace( '/\s*on\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $value );
			}
		);

		Functions\when( 'wp_kses_no_null' )->alias(
			function ( $value, $options = null ) {
				return str_replace( "\0", '', (string) $value );
			}
		);

		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );

		Functions\when( 'current_user_can' )->alias(
			function ( $capability ) use ( $test ) {
				return 'unfiltered_html' === $capability && $test->user_can_unfiltered( 1 );
			}
		);

		Functions\when( 'user_can' )->alias(
			function ( $user, $capability ) use ( $test ) {
				return 'unfiltered_html' === $capability && $test->user_can_unfiltered( (int) $user );
			}
		);

		Functions\when( 'wp_use_widgets_block_editor' )->justReturn( true );

		Functions\when( 'is_wp_error' )->alias(
			function ( $value ) {
				return $value instanceof \WP_Error;
			}
		);

		// A minimal block codec: one self-closing block as real block markup, or
		// a nested tree as 'TREE:' + JSON (enough to carry innerBlocks).
		Functions\when( 'parse_blocks' )->alias(
			function ( $content ) {
				$content = trim( (string) $content );
				if ( 0 === strpos( $content, 'TREE:' ) ) {
					return json_decode( substr( $content, 5 ), true );
				}

				$blocks = array();
				if ( preg_match( '#^<!-- wp:([a-z0-9/-]+) (\{.*\}) /-->$#s', $content, $matches ) ) {
					$blocks[] = array(
						'blockName'    => $matches[1],
						'attrs'        => json_decode( $matches[2], true ),
						'innerBlocks'  => array(),
						'innerHTML'    => '',
						'innerContent' => array(),
					);
				}

				return $blocks;
			}
		);

		Functions\when( 'serialize_blocks' )->alias(
			function ( $blocks ) {
				foreach ( $blocks as $block ) {
					if ( ! empty( $block['innerBlocks'] ) ) {
						return 'TREE:' . json_encode( $blocks, JSON_UNESCAPED_SLASHES );
					}
				}

				$serialized = array();
				foreach ( $blocks as $block ) {
					$serialized[] = '<!-- wp:' . $block['blockName'] . ' ' . json_encode( $block['attrs'] ) . ' /-->';
				}

				return implode( "\n", $serialized );
			}
		);

		$this->require_classes();

		$GLOBALS['wp_customize'] = new CustomizerSanitizeManagerStub();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp_customize'] );
		\SiteOrigin_Panels::$instance_resolver = null;
		\SiteOrigin_Panels::$renderer = null;
		Monkey\tearDown();
		parent::tearDown();
	}

	public function record_filter( $tag ) {
		$this->applied_filters[] = $tag;
	}

	public function user_can_unfiltered( $user_id ) {
		return ! empty( $this->can_unfiltered[ $user_id ] );
	}

	private function require_classes() {
		$collaborators = array(
			'SiteOrigin_Panels_Admin_Widget_Dialog',
			'SiteOrigin_Panels_Admin_Widgets_Bundle',
			'SiteOrigin_Panels_Admin_Layouts',
			'SiteOrigin_Panels_Admin_Dashboard',
		);

		foreach ( $collaborators as $collaborator ) {
			if ( ! class_exists( $collaborator, false ) ) {
				eval(
					'class ' . $collaborator . ' {'
					. ' public static function single() {'
					. '   static $single;'
					. '   return empty( $single ) ? $single = new self() : $single;'
					. ' }'
					. '}'
				);
			}
		}

		if ( ! class_exists( 'SiteOrigin_Installer', false ) ) {
			eval( 'class SiteOrigin_Installer {}' );
		}

		if ( ! class_exists( 'SiteOrigin_Panels_Styles_Admin', false ) ) {
			eval(
				'class SiteOrigin_Panels_Styles_Admin {'
				. ' public static function single() {'
				. '   static $single;'
				. '   return empty( $single ) ? $single = new self() : $single;'
				. ' }'
				. ' public function sanitize_all( $panels_data ) {'
				. '   return $panels_data;'
				. ' }'
				. '}'
			);
		}

		if ( ! function_exists( 'add_action' ) ) {
			Functions\when( 'add_action' )->justReturn( true );
		}

		if ( ! function_exists( 'add_filter' ) ) {
			Functions\when( 'add_filter' )->justReturn( true );
		}

		if ( ! class_exists( 'SiteOrigin_Panels_Admin', false ) ) {
			require_once dirname( dirname( __DIR__ ) ) . '/inc/admin.php';
		}

		if ( ! class_exists( 'SiteOrigin_Panels_Compat_Layout_Block', false ) ) {
			require_once dirname( dirname( __DIR__ ) ) . '/compat/layout-block.php';
		}
	}

	private function layout_block() {
		$reflection = new \ReflectionClass( \SiteOrigin_Panels_Compat_Layout_Block::class );

		return $reflection->newInstanceWithoutConstructor();
	}

	private function construct_layout_block() {
		$reflection = new \ReflectionClass( \SiteOrigin_Panels_Compat_Layout_Block::class );
		$instance   = $reflection->newInstanceWithoutConstructor();
		$reflection->getConstructor()->invoke( $instance );

		return $instance;
	}

	private function panels_data( $widget_content ) {
		return array(
			'widgets'    => array(
				array(
					'title'       => '',
					'content'     => $widget_content,
					'panels_info' => array( 'class' => 'WP_Widget_Custom_HTML', 'grid' => 0, 'cell' => 0, 'id' => 0 ),
				),
			),
			'grids'      => array( array( 'cells' => 1, 'style' => array( 'class' => '<b>grid-class</b>' ) ) ),
			'grid_cells' => array( array( 'grid' => 0, 'index' => 0, 'weight' => 1, 'style' => array() ) ),
		);
	}

	private function widget_value( $panels_data ) {
		return array(
			'content' => '<!-- wp:siteorigin-panels/layout-block ' . json_encode( array( 'panelsData' => $panels_data ) ) . ' /-->',
		);
	}

	private function read_panels_data( $value ) {
		$blocks = parse_blocks( $value['content'] );

		return $blocks[0]['attrs']['panelsData'];
	}

	private function setting() {
		return new CustomizerSanitizeSettingStub( 'widget_block[2]' );
	}

	private function counting_widget() {
		$stub = new CustomizerSanitizeCountingWidgetStub();
		\SiteOrigin_Panels::$instance_resolver = function () use ( $stub ) {
			return $stub;
		};

		return $stub;
	}

	// --- Hook registration and the setting-args wrapper. --------------------

	public function test_widget_customizer_setting_args_filter_registered() {
		Functions\when( 'siteorigin_panels_setting' )->justReturn( array( 'post', 'page' ) );
		Filters\expectAdded( 'widget_customizer_setting_args' )
			->once()
			->with( Mockery::type( 'array' ), 10, 2 );

		$instance = $this->construct_layout_block();

		$this->assertNotFalse(
			has_filter( 'widget_customizer_setting_args', array( $instance, 'customizer_widget_block_setting_args' ) )
		);
	}

	public function test_only_block_widget_settings_are_wrapped() {
		$core = function ( $value ) {
			return $value;
		};
		$block = $this->layout_block();

		foreach ( array( 'widget_text[2]', 'sidebars_widgets[sidebar-1]', 'widget_block', 'nav_menu[3]' ) as $id ) {
			$args = $block->customizer_widget_block_setting_args( array( 'sanitize_callback' => $core ), $id );
			$this->assertSame( $core, $args['sanitize_callback'], "$id must keep core's callback." );
		}

		$args = $block->customizer_widget_block_setting_args( array( 'sanitize_callback' => $core ), 'widget_block[2]' );
		$this->assertNotSame( $core, $args['sanitize_callback'], 'widget_block[2] must be wrapped.' );
	}

	public function test_wrapper_runs_core_first_and_passes_null_and_errors_through() {
		$block = $this->layout_block();
		$calls = array();
		$core  = function ( $value ) use ( &$calls ) {
			$calls[] = $value;

			return 'null' === $value ? null : ( 'error' === $value ? new \WP_Error( 'invalid' ) : $value );
		};
		$args  = $block->customizer_widget_block_setting_args( array( 'sanitize_callback' => $core ), 'widget_block[2]' );

		$this->assertNull( call_user_func( $args['sanitize_callback'], 'null', $this->setting() ) );
		$this->assertInstanceOf( \WP_Error::class, call_user_func( $args['sanitize_callback'], 'error', $this->setting() ) );
		$this->assertSame( array( 'null', 'error' ), $calls );

		$value  = $this->widget_value( $this->panels_data( '<p>Kept text</p><script>window.x = 1;</script>' ) );
		$result = call_user_func( $args['sanitize_callback'], $value, $this->setting() );
		$this->assertStringNotContainsString( '<script', $this->read_panels_data( $result )['widgets'][0]['content'] );
	}

	// --- When the floor applies. ---------------------------------------------

	public function test_viewer_without_unfiltered_html_gets_the_floor_on_widgets_only() {
		$this->can_unfiltered = array( 1 => false );
		$stub                 = $this->counting_widget();
		$panels_data          = $this->panels_data( '<p>Kept text</p><script>window.x = 1;</script>' );

		$result = $this->layout_block()->floor_customizer_widget_block( $this->widget_value( $panels_data ), $this->setting() );
		$read   = $this->read_panels_data( $result );

		$this->assertSame( '<p>Kept text</p>', $read['widgets'][0]['content'] );
		$this->assertSame( $panels_data['grids'], $read['grids'], 'Grid fields are not floored.' );
		$this->assertSame( $panels_data['grid_cells'], $read['grid_cells'] );
		$this->assertSame( 0, $stub->update_calls, 'A read runs no widget update().' );
		$this->assertNotContains( 'siteorigin_panels_ai_block_layout_pre_save', $this->applied_filters );
		$this->assertNotContains( 'widget_update_callback', $this->applied_filters );
	}

	public function test_capable_viewer_and_author_leave_the_value_unchanged() {
		$this->can_unfiltered                        = array( 1 => true, 7 => true );
		$GLOBALS['wp_customize']->changeset          = array( 'widget_block[2]' => array( 'user_id' => 7 ) );
		$value                                       = $this->widget_value( $this->panels_data( '<p>Kept text</p><script>window.x = 1;</script>' ) );

		$this->assertSame( $value, $this->layout_block()->floor_customizer_widget_block( $value, $this->setting() ) );
	}

	public function test_restricted_changeset_author_is_floored_for_a_capable_viewer() {
		$this->can_unfiltered               = array( 1 => true, 7 => false );
		$GLOBALS['wp_customize']->changeset = array( 'widget_block[2]' => array( 'user_id' => 7 ) );
		$value                              = $this->widget_value( $this->panels_data( '<p>Kept text</p><script>window.x = 1;</script>' ) );

		$result = $this->layout_block()->floor_customizer_widget_block( $value, $this->setting() );

		$this->assertSame( '<p>Kept text</p>', $this->read_panels_data( $result )['widgets'][0]['content'] );
	}

	public function test_unknown_author_is_floored() {
		$this->can_unfiltered = array( 1 => true );
		$value                = $this->widget_value( $this->panels_data( '<p>Kept text</p><script>window.x = 1;</script>' ) );

		$result = $this->layout_block()->floor_customizer_widget_block( $value, $this->setting() );
		$this->assertSame( '<p>Kept text</p>', $this->read_panels_data( $result )['widgets'][0]['content'] );

		$result = $this->layout_block()->floor_customizer_widget_block( $value, null );
		$this->assertSame( '<p>Kept text</p>', $this->read_panels_data( $result )['widgets'][0]['content'], 'No setting means no author: floored.' );
	}

	public function test_a_changeset_value_is_not_taken_for_this_requests_post() {
		// The changeset holds the value a restricted user wrote; nothing was
		// posted. The author must come from the changeset, not the merged values.
		$this->can_unfiltered               = array( 1 => true, 7 => false );
		$GLOBALS['wp_customize']->changeset = array( 'widget_block[2]' => array( 'value' => array( 'raw_instance' => array() ), 'user_id' => 7 ) );
		$value                              = $this->widget_value( $this->panels_data( '<p>Kept text</p><script>window.x = 1;</script>' ) );

		$result = $this->layout_block()->floor_customizer_widget_block( $value, $this->setting() );

		$this->assertSame( '<p>Kept text</p>', $this->read_panels_data( $result )['widgets'][0]['content'] );
		$this->assertSame(
			array( array( 'exclude_changeset' => true ) ),
			$GLOBALS['wp_customize']->post_values_args,
			'Only this request\'s POST values decide the current user is the author.'
		);
	}

	public function test_this_requests_post_value_takes_the_current_user_as_author() {
		// The changeset says a restricted user wrote the setting, but this
		// request's POST carries it: core reads the POST value, so its author is
		// the current user, who has unfiltered_html.
		$this->can_unfiltered               = array( 1 => true, 7 => false );
		$GLOBALS['wp_customize']->changeset = array( 'widget_block[2]' => array( 'user_id' => 7 ) );
		$GLOBALS['wp_customize']->posted    = array( 'widget_block[2]' => array( 'raw_instance' => array() ) );
		$value                              = $this->widget_value( $this->panels_data( '<p>Kept text</p><script>window.x = 1;</script>' ) );

		$this->assertSame( $value, $this->layout_block()->floor_customizer_widget_block( $value, $this->setting() ) );

		// And the other way round: a restricted current user posting over a
		// setting a capable user wrote is floored.
		$this->can_unfiltered               = array( 1 => false, 7 => true );
		$result                             = $this->layout_block()->floor_customizer_widget_block( $value, $this->setting() );
		$this->assertSame( '<p>Kept text</p>', $this->read_panels_data( $result )['widgets'][0]['content'] );
	}

	// --- The ampersand repair. -----------------------------------------------

	public function test_core_kses_ampersand_is_undone_after_core_kses() {
		$this->can_unfiltered = array( 1 => false );
		$value                = $this->widget_value( $this->panels_data( 'post_type=post&amp;tax_query=category:jobs' ) );

		$result = $this->layout_block()->floor_customizer_widget_block( $value, $this->setting(), true );

		$this->assertSame( 'post_type=post&tax_query=category:jobs', $this->read_panels_data( $result )['widgets'][0]['content'] );
	}

	public function test_an_ampersand_entity_is_kept_when_core_did_not_kses() {
		// A restricted viewer, but core's sanitizer took the classic-widget
		// path and ran no kses: the &amp; is the author's.
		$this->can_unfiltered = array( 1 => false );
		$value                = $this->widget_value( $this->panels_data( 'Fish &amp; chips' ) );

		$result = $this->layout_block()->floor_customizer_widget_block( $value, $this->setting(), false );

		$this->assertSame( 'Fish &amp; chips', $this->read_panels_data( $result )['widgets'][0]['content'] );
	}

	public function test_wrapper_repairs_only_a_block_editor_value_read_by_a_restricted_viewer() {
		$this->can_unfiltered = array( 1 => false );
		$block                = $this->layout_block();
		$content              = $this->widget_value( $this->panels_data( 'A &amp; B' ) );
		$core                 = function ( $value ) {
			// Core returns the instance: the raw_instance for a block-editor value.
			return isset( $value['raw_instance'] ) ? $value['raw_instance'] : $value;
		};
		$args                 = $block->customizer_widget_block_setting_args( array( 'sanitize_callback' => $core ), 'widget_block[2]' );

		$result = call_user_func( $args['sanitize_callback'], array( 'raw_instance' => $content ), $this->setting() );
		$this->assertSame( 'A & B', $this->read_panels_data( $result )['widgets'][0]['content'], 'A block-editor value went through core kses.' );

		$result = call_user_func( $args['sanitize_callback'], $content, $this->setting() );
		$this->assertSame( 'A &amp; B', $this->read_panels_data( $result )['widgets'][0]['content'], 'A classic value did not.' );
	}

	public function test_capable_viewer_keeps_an_intentional_ampersand_entity() {
		$this->can_unfiltered               = array( 1 => true, 7 => true );
		$GLOBALS['wp_customize']->changeset = array( 'widget_block[2]' => array( 'user_id' => 7 ) );
		$value                              = $this->widget_value( $this->panels_data( 'Fish &amp; chips' ) );

		$this->assertSame( $value, $this->layout_block()->floor_customizer_widget_block( $value, $this->setting() ) );
	}

	// --- Nested blocks and pass-through. -------------------------------------

	public function test_nested_layout_block_is_floored() {
		$this->can_unfiltered = array( 1 => false );
		$tree                 = array(
			array(
				'blockName'    => 'core/group',
				'attrs'        => array(),
				'innerBlocks'  => array(
					array(
						'blockName'    => 'siteorigin-panels/layout-block',
						'attrs'        => array( 'panelsData' => $this->panels_data( '<p>Inner</p><script>window.y = 1;</script>' ) ),
						'innerBlocks'  => array(),
						'innerHTML'    => '',
						'innerContent' => array(),
					),
				),
				'innerHTML'    => '',
				'innerContent' => array(),
			),
		);
		$value = array( 'content' => 'TREE:' . json_encode( $tree, JSON_UNESCAPED_SLASHES ) );

		$result = $this->layout_block()->floor_customizer_widget_block( $value, $this->setting() );
		$blocks = parse_blocks( $result['content'] );

		$this->assertSame( '<p>Inner</p>', $blocks[0]['innerBlocks'][0]['attrs']['panelsData']['widgets'][0]['content'] );
	}

	public function test_values_without_a_layout_block_pass_through() {
		$this->can_unfiltered = array( 1 => false );
		$block                = $this->layout_block();

		foreach ( array(
			array( 'content' => '<!-- wp:paragraph --><p>Hi<script>x</script></p><!-- /wp:paragraph -->' ),
			array( 'title' => 'no content' ),
			array( 'content' => 42 ),
			'not-an-array',
			array(),
		) as $value ) {
			$this->assertSame( $value, $block->floor_customizer_widget_block( $value, $this->setting() ) );
		}
	}
}
