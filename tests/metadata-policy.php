<?php
/** Simulate collation and read failures without changing the site's database configuration. */
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\ClassicMaps;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\LayoutImport;
use SiteOrigin\Panels\Rollback;
use SiteOrigin\Panels\Sources;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable administrator fixture.' );
}

$checks  = 0;
$expect  = static function ( $condition, $message ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$mapped  = array( 'edit_pages', 'read' );
$denied  = array( 'do_not_allow' );
$owner   = get_current_user_id();
$trusted = user_can( $owner, 'unfiltered_html' );
$keys    = array( 'panels_data', ClassicMaps::KEY, Documents::BACKUP, Sources::ARCHIVED, LayoutImport::BACKUP, Rollback::BACKUP, '_so_layout_revision' );
$actions = array( 'add_post_meta', 'edit_post_meta', 'delete_post_meta' );
$fields  = array( 'Catalogue label', 'Long caption', 'Location details' );

foreach ( $keys as $name ) {
	foreach ( array( strtoupper( $name ), " \t$name ", $name . '.' ) as $alias ) {
		$expect( Admin::protectedMeta( false, $alias, 'post' ) && ! Admin::protectedMeta( false, $alias, 'user' ), 'The reserved field policy must be scoped to post storage.' );
		foreach ( $actions as $action ) {
			$expect( Admin::protect( $mapped, $action, 0, array( 13, $alias ) ) === $denied, 'The layout field policy changed with spelling.' );
			$expect( Admin::protect( $mapped, $action, $owner, array( 14, $alias ) ) === ( $trusted ? $mapped : $denied ), 'The supplied account must determine which capabilities are required.' );
		}
	}
}

// A real SQL check for unrelated fields is part of tests/wordpress.php.
// Control the answer here to exercise both collations and a failed read on
// every installation, even with a SQLite drop-in or no custom fields yet.
global $wpdb;
$real  = $wpdb;
$probe = new class( $wpdb ) {
	public $last_error = '';
	public $answer;
	public $calls      = array();
	public $parameters = array();
	private $real;
	public function __construct( $database ) {
		$this->real = $database;
	}
	public function __get( $key ) {
		return $this->real->$key;
	}
	public function __call( $name, $args ) {
		return call_user_func_array( array( $this->real, $name ), $args );
	}
	public function prepare( $sql, ...$args ) {
		$values = count( $args ) === 1 && is_array( $args[0] ) ? $args[0] : $args;
		if ( strpos( $sql, $this->real->postmeta ) !== false && in_array( 'panels_data', $values, true ) ) {
			$this->parameters = $values;
			return 'layout key lookup';
		}
		return $this->real->prepare( $sql, ...$args );
	}
	public function get_var( $sql, ...$args ) {
		if ( $sql !== 'layout key lookup' ) {
			return $this->real->get_var( $sql, ...$args );
		}
		$this->calls[]    = $this->parameters;
		$this->last_error = $this->answer === false ? 'The key comparison is unavailable' : '';
		return $this->answer ?: null;
	}
};

try {
	$wpdb = $probe;
	foreach ( $actions as $action ) {
		$index = count( $probe->calls );
		foreach ( array( 'edit_post', 'edit_term_meta', 'read_post_meta' ) as $unrelated ) {
			$expect( Admin::protect( $mapped, $unrelated, 0, array( 13, $fields[0] ) ) === $mapped, 'A different action must retain the existing permissions.' );
		}
		$expect( Admin::protect( $denied, $action, $owner, array( 13, $fields[1] ) ) === $denied, 'An external refusal must stand.' );
		foreach ( array( array(), array( 14 ), array( 14, '' ), array( 14, null ) ) as $missing ) {
			$expect( Admin::protect( $mapped, $action, 0, $missing ) === $mapped, 'An omitted key leaves the previous decision intact.' );
		}
		if ( $trusted ) {
			$probe->answer = false;
			foreach ( $fields as $name ) {
				$expect( Admin::protect( $mapped, $action, $owner, array( 13, $name ) ) === $mapped, 'The administrator need not compare a field name.' );
			}
		}
		$expect( count( $probe->calls ) === $index, 'The capability filter did unnecessary lookups.' );
		$name = wp_slash( "Editor's caption" );
		foreach ( array( null, '1', false, null ) as $answer ) {
			$probe->answer = $answer;
			foreach ( array( 13, 14 ) as $post ) {
				$result = Admin::protect( $mapped, $action, 0, array( $post, $name ) );
				$expect( $result === ( $answer === null ? $mapped : $denied ), 'A match or unavailable comparison needs a denial on either post.' );
				$expect( count( $probe->calls ) === ++$index, 'An ordinary field must be looked up exactly once on every request.' );
				$lookup = $probe->calls[ $index - 1 ];
				$expect( ! in_array( $post, $lookup, true ) && ! in_array( (string) $post, $lookup, true ), 'The comparison is independent of the target post.' );
				$expect( ! array_diff( $keys, $lookup ) && in_array( $name, $lookup, true ) && in_array( wp_unslash( $name ), $lookup, true ), 'Check both spellings against all protected data.' );
			}
		}
	}
} finally {
	$wpdb = $real;
}
WP_CLI::success( "$checks metadata capability checks passed." );
