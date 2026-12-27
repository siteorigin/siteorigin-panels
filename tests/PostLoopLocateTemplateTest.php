<?php

use SiteOrigin\Tests\SiteOriginTests;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;

/*
 * The default bootstrap doesn't load WP_Widget. The template list is read from a new widget, so the
 * stand-in needs a constructor.
 */
if ( ! class_exists( 'WP_Widget' ) ) {
	class WP_Widget {
		public function __construct() {}
	}
}

require_once __DIR__ . '/../inc/widgets/post-loop.php';

/**
 * SiteOrigin_Panels_Widgets_PostLoop::locate_template() loads any theme template, and a plugin's
 * template only when a filter registered it.
 */
class PostLoopLocateTemplateTest extends SiteOriginTests {

	const NAMES = 'siteorigin_panels_postloop_templates';
	const DIRS = 'siteorigin_panels_postloop_template_directory';

	private $root;
	private $loaded = array();

	protected function setUp(): void {
		parent::setUp();

		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/so-post-loop-' . getmypid() . '/plugins' );
		}
		$this->root = dirname( WP_PLUGIN_DIR );
		foreach ( array(
			'theme/loop.php',
			'theme/loops/loop-grid.php',
			'theme/parts/deep/custom.php',
			'plugins/acme/loop-acme.php',
			'plugins/acme/views/list.php',
			'plugins/siteorigin-panels/tpl/live-editor-preview.php',
			'elsewhere/acme/loop-acme.php',
		) as $file ) {
			if ( ! is_dir( dirname( "$this->root/$file" ) ) ) {
				mkdir( dirname( "$this->root/$file" ), 0777, true );
			}
			touch( "$this->root/$file" );
		}

		Functions\when( 'get_template_directory' )->justReturn( "$this->root/theme" );
		Functions\when( 'get_stylesheet_directory' )->justReturn( "$this->root/theme" );
		Functions\when( 'trailingslashit' )->alias(
			function ( $path ) {
				return rtrim( $path, '/\\' ) . '/';
			}
		);
		Functions\when( 'wp_normalize_path' )->alias(
			function ( $path ) {
				return preg_replace( '|(?<=.)/+|', '/', str_replace( '\\', '/', $path ) );
			}
		);
		Functions\when( 'validate_file' )->alias(
			function ( $file ) {
				return strpos( $file, '..' ) !== false ? 1 : ( substr( $file, 1, 1 ) === ':' ? 2 : 0 );
			}
		);
		Functions\when( 'locate_template' )->alias(
			function ( $name ) {
				return file_exists( "$this->root/theme/$name" ) ? "$this->root/theme/$name" : '';
			}
		);
		Functions\when( 'load_template' )->alias(
			function ( $file ) {
				$this->loaded[] = substr( $file, strlen( "$this->root/" ) );
			}
		);
	}

	protected function tearDown(): void {
		if ( strpos( $this->root, sys_get_temp_dir() . '/so-post-loop-' ) === 0 && is_dir( $this->root ) ) {
			$files = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $this->root, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $files as $file ) {
				$file->isDir() ? rmdir( $file ) : unlink( $file );
			}
			rmdir( $this->root );
		}
		parent::tearDown();
	}

	private function filter( $hook, $callback ) {
		Filters\expectApplied( $hook )->andReturnUsing( $callback );
	}

	private function register( $name ) {
		$this->filter(
			self::NAMES,
			function ( $templates ) use ( $name ) {
				$templates[] = $name;

				return $templates;
			}
		);
	}

	private function load( $template ) {
		SiteOrigin_Panels_Widgets_PostLoop::locate_template( $template, true, false );

		return $this->loaded;
	}

	public static function theme_templates() {
		return array(
			'listed'                => array( 'loop.php' ),
			'listed in a subfolder' => array( 'loops/loop-grid.php' ),
			'never listed'          => array( 'parts/deep/custom.php' ),
		);
	}

	#[DataProvider( 'theme_templates' )]
	public function test_theme_template_loads( $template ) {
		$this->assertSame( array( "theme/$template" ), $this->load( $template ) );
	}

	#[DataProvider( 'theme_templates' )]
	public function test_theme_template_removed_from_the_list_loads( $template ) {
		Filters\expectApplied( self::NAMES )->andReturn( array() );

		$this->assertSame( array( "theme/$template" ), $this->load( $template ) );
	}

	public static function spellings() {
		return array(
			'plain'         => array( 'acme/views/list.php' ),
			'leading slash' => array( '/acme/views/list.php' ),
			'backslashes'   => array( 'acme\\views\\list.php' ),
			'padded'        => array( ' acme/views/list.php ' ),
		);
	}

	#[DataProvider( 'spellings' )]
	public function test_registered_plugin_template_loads_however_it_was_saved( $spelling ) {
		$this->register( 'acme/views/list.php' );

		$this->assertSame( array( 'plugins/acme/views/list.php' ), $this->load( $spelling ) );
	}

	#[DataProvider( 'spellings' )]
	public function test_registered_plugin_template_loads_however_it_was_registered( $spelling ) {
		$this->register( $spelling );

		$this->assertSame( array( 'plugins/acme/views/list.php' ), $this->load( 'acme/views/list.php' ) );
	}

	/**
	 * A folder's templates are offered by relative name, so a folder outside the plugins folder that
	 * holds the same name registers it too.
	 */
	#[DataProvider( 'template_folders' )]
	public function test_plugin_template_offered_by_a_folder_loads( $folder ) {
		$this->filter(
			self::DIRS,
			function ( $dirs ) use ( $folder ) {
				$dirs[] = "$this->root/$folder";

				return $dirs;
			}
		);

		$this->assertSame( array( 'plugins/acme/loop-acme.php' ), $this->load( 'acme/loop-acme.php' ) );
	}

	public static function template_folders() {
		return array(
			'the plugins folder' => array( 'plugins' ),
			'another folder'     => array( 'elsewhere' ),
		);
	}

	public static function unregistered_templates() {
		return array(
			'loop file'          => array( 'acme/loop-acme.php' ),
			'preview'            => array( 'siteorigin-panels/tpl/live-editor-preview.php' ),
			'leading slash'      => array( '/siteorigin-panels/tpl/live-editor-preview.php' ),
			'backslashes'        => array( 'siteorigin-panels\\tpl\\live-editor-preview.php' ),
			'doubled slashes'    => array( 'siteorigin-panels//tpl//live-editor-preview.php' ),
			'padded'             => array( " siteorigin-panels/tpl/live-editor-preview.php\n" ),
			'uppercase'          => array( 'siteorigin-panels/tpl/live-editor-preview.PHP' ),
			'current directory'  => array( './siteorigin-panels/tpl/live-editor-preview.php' ),
			'array'              => array( array( 'siteorigin-panels/tpl/live-editor-preview.php' ) ),
			'array, theme first' => array( array( 'loop.php', 'siteorigin-panels/tpl/live-editor-preview.php' ) ),
			'traversal'          => array( 'acme/../siteorigin-panels/tpl/live-editor-preview.php' ),
			'null byte'          => array( "siteorigin-panels/tpl/live-editor-preview.php\0.php" ),
			'empty'              => array( '' ),
			'number'             => array( 5 ),
			'null'               => array( null ),
			'nested array'       => array( array( array( 'siteorigin-panels/tpl/live-editor-preview.php' ) ) ),
		);
	}

	#[DataProvider( 'unregistered_templates' )]
	public function test_unregistered_plugin_template_does_not_load( $template ) {
		$this->register( 'acme/views/list.php' );

		$this->assertSame( array(), $this->load( $template ) );
	}

	public function test_array_loads_its_theme_template_after_an_unregistered_one() {
		$this->assertSame( array( 'theme/loop.php' ), $this->load( array( 'siteorigin-panels/tpl/live-editor-preview.php', 'loop.php' ) ) );
	}

	/**
	 * The widget form reads the list while it is being built, so finding a template without loading it
	 * can't depend on the list.
	 */
	public function test_unregistered_plugin_template_is_still_found_without_loading() {
		Filters\expectApplied( self::NAMES )->never();

		$this->assertSame( WP_PLUGIN_DIR . '/acme/loop-acme.php', SiteOrigin_Panels_Widgets_PostLoop::locate_template( 'acme/loop-acme.php' ) );
		$this->assertSame( array(), $this->loaded );
	}

	public static function failing_callbacks() {
		$throw = function () {
			throw new Error( 'Call to undefined function get_current_screen()' );
		};
		$cases = array();
		foreach ( array( self::NAMES, self::DIRS ) as $hook ) {
			$cases["$hook throws"] = array( $hook, $throw );
			$cases["$hook returns null"] = array( $hook, function () {
				return null;
			} );
			$cases["$hook returns a string"] = array( $hook, function () {
				return 'acme/views/list.php';
			} );
		}
		$cases['the list holds an object'] = array( self::NAMES, function () {
			return array( 'acme/views/list.php', new stdClass() );
		} );

		return $cases;
	}

	#[DataProvider( 'failing_callbacks' )]
	public function test_failing_filter_callback_loads_nothing_and_does_not_throw( $hook, $callback ) {
		$this->filter( $hook, $callback );

		$this->assertSame( array(), $this->load( 'acme/views/list.php' ) );
	}

	public function test_entries_that_are_not_strings_are_ignored() {
		Filters\expectApplied( self::NAMES )->andReturn( array( 5, null, 'acme/views/list.php' ) );

		$this->assertSame( array( 'plugins/acme/views/list.php' ), $this->load( 'acme/views/list.php' ) );
	}

	public function test_nested_array_in_the_list_is_ignored() {
		Filters\expectApplied( self::NAMES )->andReturn( array( 'acme/views/list.php', array( 'x' ) ) );

		// array_unique() warns about the nested array, as it does in the widget form.
		$this->assertSame( array( 'plugins/acme/views/list.php' ), @$this->load( 'acme/views/list.php' ) );
	}
}
