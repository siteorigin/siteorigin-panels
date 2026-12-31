<?php
/**
 * Run on an isolated network as super admin with WP_SECOND_SITE set to another blog ID.
 * Exercises the same numeric page ID on two sites, including nested switch_to_blog calls.
 */
use SiteOrigin\Panels\Abilities;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\BlockStyles;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\CssMode;
use SiteOrigin\Panels\DocumentAccess;
use SiteOrigin\Panels\Drafts;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Rollback;
use SiteOrigin\Panels\Settings;
use SiteOrigin\Panels\Sidebars;

$first  = (int) get_current_blog_id();
$second = (int) getenv( 'WP_SECOND_SITE' );
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() || ! is_super_admin() || ! $second || $first === $second ||
	! get_site( $second ) || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
	throw new RuntimeException( 'Select two different test sites and a super administrator on a disposable network.' );
}
$checks     = 0;
$expect     = static function ( $condition, $note ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $note );
	}
	++$checks;
};
$visit      = static function ( $site, $callback ) {
	switch_to_blog( $site );
	try {
		return $callback();
	} finally {
		restore_current_blog();
	}
};
$admin      = get_current_user_id();
$user       = 0;
$created    = array();
$settings   = array();
$appearance = array();
$sites      = array( $first, $second );
$top        = static function () {
	global $wpdb;
	return (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
};
$id         = max( $top(), $visit( $second, $top ) ) + 2;
$doc        = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(
		array(
			'panels_info' => array(
				'class' => 'WP_Widget_Text',
				'grid'  => 0,
				'cell'  => 0,
			),
			'text'        => 'One network, separate sites',
			'visual'      => true,
		),
	),
);
$raw        = serialize_block( Blocks::block( $doc ) );
$draft      = static function ( $save = null ) use ( $id ) {
	$request           = new WP_REST_Request( $save ? 'POST' : 'GET' );
	$request['postId'] = $id;
	if ( $save ) {
		$request['base']       = Drafts::version( $id );
		$request['panelsData'] = $save;
	}
	return Drafts::handle( $request );
};
try {
	foreach ( $sites as $blog ) {
		$visit(
			$blog,
			static function () use ( $id, $blog, $raw, $expect, &$created, &$settings, &$appearance, $first ) {
				$post = wp_insert_post(
					array(
						'import_id'   => $id,
						'post_type'   => 'page',
						'post_status' => 'draft',
						'post_title'  => 'Network fixture ' . $blog,
						'post_name'   => 'network-example',
					)
				);
				if ( $post ) {
					$created[ $blog ] = $post;
				}
				$expect( $post === $id && Blocks::storePrepared( $id, $raw ) === $id, 'Create equivalent pages.' );
				$settings[ $blog ]   = get_option( Settings::OPTION, null );
				$appearance[ $blog ] = get_option( CssMode::OPTION, null );
				CssMode::save( $blog === $first ? 'legacy' : 'modern' );
				Settings::single()->set( 'margin-bottom', $blog + 22 );
				Settings::single()->set( 'legacy-layout', $blog === $first ? 'never' : 'always' );
				$expect( siteorigin_panels_setting( 'margin-bottom' ) === $blog + 22, 'Store site-specific margins.' );
				$local   = wp_parse_url( home_url( '/network-example/' ), PHP_URL_PATH );
				$located = Sidebars::single()->lookup( $local );
				$expect( $located && $located->ID === $id && $located->post_title === 'Network fixture ' . $blog, 'Resolve subdirectory paths on the current site.' );
				$localized = static function ( $url ) {
					return trailingslashit( $url ) . 'network-example/';
				};
				$language  = static function () {
					return 'network-example';
				};
				add_filter( 'home_url', $localized );
				add_filter( 'wpml_current_language', $language );
				try {
					$translated = Sidebars::single()->lookup( $local . 'network-example/' );
					$expect( $translated && $translated->ID === $id && $translated->post_title === $located->post_title, 'Resolve a slug that repeats the language after a site prefix.' );
				} finally {
					remove_filter( 'wpml_current_language', $language );
					remove_filter( 'home_url', $localized );
				}
			}
		);
	}
	$expect( siteorigin_panels_setting( 'margin-bottom' ) === $first + 22, 'Re-entering the original site restores its settings.' );
	$version    = Drafts::version( $id );
	$rollback   = Rollback::inspect( $id );
	$conversion = Conversion::describe( $id );
	$expect( $rollback['count'] === 1 && $conversion['source'] === 'block', 'Both tools recognized the first page.' );
	$sheet = Plugin::renderer();
	$expect( ! ( $sheet instanceof SiteOrigin_Panels_Renderer_Legacy ), 'Original site selected grid.' );
	$expect( siteorigin_panels_css_mode() === 'legacy', 'Classic on the primary site.' );
	$expect( $visit( $second, 'siteorigin_panels_css_mode' ) === 'modern', 'Modern on the second site.' );
	$expect( siteorigin_panels_css_mode() === 'legacy', 'Restore the style after a nested network call.' );
	$sheet->add_inline_css( $id, '.first-site{padding:1px}' );
	$instance = static function () {
		return BlockStyles::forRender( array( 'builder_id' => 'shared-layout' ), array(), null );
	};
	$expect( $instance() === 'shared-layout', 'Open a block style scope.' );
	Settings::single()->set( 'sidebars-emulator', true );
	$sidebar   = Sidebars::single();
	$classic   = wp_insert_post(
		array(
			'import_id'   => max( $top(), $visit( $second, $top ) ) + 2,
			'post_type'   => 'page',
			'post_title'  => 'Sidebar test',
			'post_status' => 'draft',
		)
	);
	$old_query = $GLOBALS['wp_query'];
	try {
		$local            = $doc;
		$local['widgets'] = $sidebar->generate_sidebar_widget_ids( $doc['widgets'], $classic );
		update_post_meta( $classic, 'panels_data', $local );
		$GLOBALS['wp_query']                    = new WP_Query();
		$GLOBALS['wp_query']->is_singular       = true;
		$GLOBALS['wp_query']->queried_object    = get_post( $classic );
		$GLOBALS['wp_query']->queried_object_id = $classic;
		$sidebar->register_widgets();
		$key = 'sidebar-siteorigin_panels-post-' . $classic;
		$expect( isset( wp_get_sidebars_widgets()[ $key ] ), 'Register a page-specific widget group.' );
		$visit(
			$second,
			static function () use ( $expect, $key, $instance ) {
				$expect( ! isset( wp_get_sidebars_widgets()[ $key ] ), 'Projected widgets do not cross sites.' );
				$expect( $instance() === 'shared-layout', 'Another site can reuse the same builder ID.' );
			}
		);
		$expect( isset( wp_get_sidebars_widgets()[ $key ] ), 'Restore the original sidebar registration.' );
		$expect( $instance() === 'shared-layout-so-2', 'Resume the previous block style scope.' );
		$virtual              = clone get_post( $classic );
		$virtual->post_status = 'publish';
	} finally {
		$GLOBALS['wp_query'] = $old_query;
		$sidebar->reset();
		if ( $classic ) {
			wp_delete_post( $classic, true );
		}
	}
	$expect( ! DocumentAccess::visible( $virtual ), 'Retire the original layout after its deletion.' );
	$visit(
		$second,
		static function () use ( $virtual, $expect ) {
			$expect( ! get_post( $virtual->ID ) && DocumentAccess::visible( $virtual ), 'A virtual page on another site can use the same numeric ID.' );
		}
	);
	$expect( ! DocumentAccess::visible( $virtual ), 'Returning restores the original site’s deletion record.' );
	$user = wp_insert_user(
		array(
			'user_login' => 'network_' . wp_generate_uuid4(),
			'user_pass'  => wp_generate_password(),
			'role'       => 'editor',
		)
	);
	$expect( is_int( $user ) && is_user_member_of_blog( $user, $first ) && ! is_user_member_of_blog( $user, $second ), 'Create an editor on just the first site.' );
	$edit                       = $doc;
	$edit['widgets'][0]['text'] = 'Keep the edit on its original site';
	$arguments                  = array(
		'post_id'     => $id,
		'panels_data' => $edit,
	);
	foreach ( array( 'site', 'account' ) as $scope ) {
		$change = static function ( $ok ) use ( $scope, $second, $user ) {
			if ( $scope === 'site' ) {
				switch_to_blog( $second );
			} else {
				wp_set_current_user( $user );
			}
			return $ok;
		};
		add_filter( 'siteorigin_panels_layout_update_pre_write', $change );
		try {
			$result = Abilities::single()->layout_update( $arguments );
			$expect( is_wp_error( $result ) && $result->get_error_code() === 'siteorigin_panels_layout_update_conflict', 'The active ' . $scope . ' changed during review.' );
			$expect( get_post( $id )->post_content === $raw, 'A reviewer cannot redirect an edit to an equivalent page.' );
		} finally {
			remove_filter( 'siteorigin_panels_layout_update_pre_write', $change );
			if ( get_current_blog_id() !== $first ) {
				restore_current_blog();
			}
			wp_set_current_user( $admin );
		}
		$expect( get_post( $id )->post_content === $raw && Drafts::version( $id ) === $version, 'The original page must also be unchanged.' );
	}
	wp_set_current_user( $user );
	$expect( ! current_user_can( 'unfiltered_html' ), 'Ordinary network editors have filtered HTML.' );
	$expect( current_user_can( 'edit_post', $id ), 'The local editor can edit this page.' );
	$reviewer = static function ( $caps ) {
		$caps['manage_options'] = true;
		return $caps;
	};
	add_filter( 'user_has_cap', $reviewer );
	try {
		$otherPlan   = Rollback::inspect( $id );
		$otherSource = Conversion::describe( $id );
		$expect( is_array( $otherPlan ) && $otherPlan['token'] !== $rollback['token'], 'Two qualified operators must review the downgrade separately.' );
		$expect( is_array( $otherSource ) && $otherSource['token'] !== $conversion['token'], 'Conversion reviews belong to the account that inspected the document.' );
		$denied  = Rollback::apply( $id, false, $rollback['token'] );
		$blocked = Conversion::run( $id, 'builder', true, $conversion['token'] );
		$expect( is_wp_error( $denied ) && $denied->get_error_code() === 'so_downgrade_stale' && ! Rollback::saved( $id ), 'Reject an earlier account’s downgrade review.' );
		$expect( is_wp_error( $blocked ) && $blocked->get_error_code() === 'so_conversion_stale' && get_post( $id )->post_content === $raw, 'Reject an earlier account’s conversion review.' );
	} finally {
		remove_filter( 'user_has_cap', $reviewer );
	}
	foreach ( array( 'add_post_meta', 'edit_post_meta', 'delete_post_meta' ) as $operation ) {
		$expect( ! current_user_can( $operation, $id, 'panels_data' ), 'A network editor must use the layout save path.' );
		$expect( ! current_user_can( $operation, $id, Rollback::BACKUP ), 'The rollback source must stay read-only to the editor.' );
		$expect( current_user_can( $operation, $id, 'so_test_caption' ), 'The layout policy changed an ordinary custom field.' );
	}
	$copy = $draft( $doc );
	$expect( $copy instanceof WP_REST_Response, 'An editor can save a recovery draft on their site.' );
	$token = $copy->get_data()['draft']['token'];
	$visit(
		$second,
		static function () use ( $admin, $user, $id, $draft, $version, $rollback, $conversion, $expect, $visit, $first, $second, $sheet ) {
			$expect( is_wp_error( $draft() ) && is_wp_error( Conversion::describe( $id ) ), 'An editor from another site cannot access the same page ID.' );
			wp_set_current_user( $admin );
			$expect( siteorigin_panels_setting( 'margin-bottom' ) === $second + 22, 'Settings follow switch_to_blog.' );
			$expect( Drafts::version( $id ) !== $version, 'A recovery version belongs to one site even for identical documents.' );
			$expect( Rollback::inspect( $id )['token'] !== $rollback['token'] && Conversion::describe( $id )['token'] !== $conversion['token'], 'Review tokens include site identity.' );
			$expect( is_wp_error( Rollback::apply( $id, false, $rollback['token'] ) ) && ! Rollback::saved( $id ), 'A different site cannot reuse a review.' );
			$expect( strpos( $sheet->pending_css(), '.first-site' ) === false, 'Pending CSS stays on the originating site.' );
			$expect( Plugin::renderer() instanceof SiteOrigin_Panels_Renderer_Legacy, 'The second site selected floats.' );
			Plugin::renderer()->add_inline_css( $id, '.second-site{padding:2px}' );
			$visit(
				$first,
				static function () use ( $sheet, $expect ) {
					$expect( Plugin::renderer() === $sheet && strpos( $sheet->pending_css(), '.second-site' ) === false, 'A nested switch does not inherit the parent queue or layout mode.' );
				}
			);
			$expect( strpos( $sheet->pending_css(), '.second-site' ) !== false, 'Restoring the middle site preserves its CSS.' );
			wp_set_current_user( $user );
		}
	);
	$expect( get_current_blog_id() === $first && get_current_user_id() === $user, 'Blog and editor restored.' );
	$expect( $draft()->get_data()['draft']['token'] === $token && Drafts::clear( $id, $token ), 'The original recovery copy remains available.' );
	wp_set_current_user( $admin );
	$expect( strpos( $sheet->pending_css(), '.first-site' ) !== false && strpos( $sheet->pending_css(), '.second-site' ) === false, 'Only the original CSS is pending.' );
	$expect( Rollback::apply( $id, false, $rollback['token'] ) === 1, 'Prepare the original only.' );
	$visit(
		$second,
		static function () use ( $id, $raw, $expect ) {
			$expect( ! Rollback::saved( $id ) && get_post( $id )->post_content === $raw, 'The neighbor stayed byte identical and has no snapshot.' );
		}
	);
	$expect( Rollback::apply( $id, true, Rollback::inspect( $id, true )['token'] ) === 1 && get_post( $id )->post_content === $raw, 'The original can be restored independently.' );
	$review = require __DIR__ . '/network/conversion.php';
	$review( $id, $first, $second, $user, $visit, $expect );
	$cleanup = require __DIR__ . '/network/draft-cleanup.php';
	$cleanup( $id, $first, $second, $visit, $expect );
	$downgrade = require __DIR__ . '/network/downgrade.php';
	$downgrade( $id, $first, $second, $user, $raw, $visit, $expect );
	$revisions = require __DIR__ . '/network/revisions.php';
	$revisions( $id, $first, $second, $user, $doc, $visit, $expect );
	$placements = require __DIR__ . '/network/sidebars.php';
	$placements( $first, $second, $visit, $expect );
	foreach ( $sites as $blog ) {
		$visit(
			$blog,
			static function () use ( $id, $doc, $blog ) {
				wp_update_post(
					array(
						'ID'           => $id,
						'post_content' => 'Static text',
					)
				);
				$doc['widgets'][0]['text'] = 'Network story ' . $blog;
				update_post_meta( $id, 'panels_data', $doc );
			}
		);
	}
	$prior = $GLOBALS['post'] ?? null;
	$modes = array();
	$embed = static function ( $html ) use ( $first, $second, $visit, $id, &$modes ) {
		$modes[] = siteorigin_panels_css_mode();
		if ( get_current_blog_id() === $first ) {
			$html   .= $visit(
				$second,
				static function () use ( $id, &$modes ) {
					$modes[]         = siteorigin_panels_css_mode();
					$GLOBALS['post'] = get_post( $id );
					return Plugin::single()->generate_post_content( 'Static text' );
				}
			);
			$modes[] = siteorigin_panels_css_mode();
		}
		return $html;
	};
	add_filter( 'siteorigin_panels_render', $embed );
	try {
		$GLOBALS['post'] = get_post( $id );
		$combined        = Plugin::single()->generate_post_content( 'Static text' );
		$expect( $modes === array( 'legacy', 'modern', 'modern', 'legacy' ), 'Style resolution must follow the active site even before its own renderer runs.' );
		foreach ( $sites as $blog ) {
			$expect( substr_count( $combined, 'Network story ' . $blog ) === 1, 'A network loop may embed the same post ID from a different site.' );
		}
		$expect( $GLOBALS['post']->post_title === 'Network fixture ' . $first, 'A nested loop must restore the original post.' );
	} finally {
		remove_filter( 'siteorigin_panels_render', $embed );
		$GLOBALS['post'] = $prior;
	}
} finally {
	wp_set_current_user( $admin );
	foreach ( $created as $blog => $post ) {
		$visit(
			$blog,
			static function () use ( $post, $settings, $appearance, $blog, $user ) {
				if ( is_int( $user ) ) {
					delete_transient( 'so_panels_draft_' . $user . '_' . $post );
				}
				wp_delete_post( $post, true );
				if ( array_key_exists( $blog, $appearance ) ) {
					if ( $appearance[ $blog ] === null ) {
						delete_option( CssMode::OPTION );
					} else {
						update_option( CssMode::OPTION, $appearance[ $blog ] );
					}
				}
				if ( array_key_exists( $blog, $settings ) ) {
					if ( $settings[ $blog ] === null ) {
						delete_option( Settings::OPTION );
					} else {
						update_option( Settings::OPTION, $settings[ $blog ] );
					}
				}
			}
		);
	}
	if ( is_int( $user ) && $user ) {
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		wpmu_delete_user( $user );
	}
}
WP_CLI::success( "$checks multisite checks passed." );
