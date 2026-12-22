<?php
/** A theme can keep a query result past a second save, a status change or a permanent deletion. */
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\BlockStyles;
use SiteOrigin\Panels\DocumentAccess;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Settings;

return static function ( array $layout, callable $expect ) {
	$user                         = get_current_user_id();
	$prior                        = $GLOBALS['post'] ?? null;
	$loop                         = $GLOBALS['wp_query'];
	$main                         = $GLOBALS['wp_the_query'];
	$created                      = array();
	$count                        = 0;
	$styles                       = static function ( $css ) use ( &$count ) {
		++$count;
		return $css;
	};
	$location                     = static function ( $settings ) {
		return array( 'output-css-header' => 'header' ) + $settings;
	};
	$layout['grids'][0]['style']  = array( 'background' => '#fedcba' );
	$layout['widgets'][0]['text'] = 'Watershed access';
	$block                        = serialize_block( Blocks::block( $layout ) );
	$bodies                       = array(
		'classic' => '<p>Watershed mirror</p>',
		'layout'  => $block,
		'group'   => '<!-- wp:group --><div class="wp-block-group">' . $block . '</div><!-- /wp:group -->',
	);
	add_filter( 'siteorigin_panels_generated_css', $styles, 999 );
	add_filter( 'siteorigin_panels_settings', $location, 999 );
	Settings::single()->clear_cache();
	try {
		foreach ( $bodies as $kind => $body ) {
			foreach ( array( 'published', 'private', 'password', 'trash', 'removed' ) as $state ) {
				wp_set_current_user( $user );
				$test = "$kind after $state";
				$id   = wp_insert_post(
					wp_slash(
						array(
							'post_title'   => 'Catchment',
							'post_type'    => 'post',
							'post_status'  => 'publish',
							'post_content' => $body,
							'post_excerpt' => 'Watershed notes',
						)
					),
					true
				);
				$expect( is_int( $id ) && $id > 0, "Create $test." );
				$created[ $id ] = $id;
				if ( 'classic' === $kind ) {
					update_post_meta( $id, 'panels_data', $layout );
				}
				$old = clone get_post( $id );
				if ( 'private' === $state || 'trash' === $state ) {
					$expect(
						wp_update_post(
							array(
								'ID'          => $id,
								'post_status' => $state,
							)
						) === $id,
						"Set status for $test."
					);
				} elseif ( 'password' === $state ) {
					$expect(
						wp_update_post(
							array(
								'ID'            => $id,
								'post_password' => 'local-check',
							)
						) === $id,
						"Require a password for $test."
					);
				} elseif ( 'removed' === $state ) {
					$expect( wp_delete_post( $id, true ) && ! get_post( $id ), "Remove $test." );
					unset( $created[ $id ] );
				}

				wp_set_current_user( 0 );
				$GLOBALS['wp_query']      = new WP_Query();
				$query                    = $GLOBALS['wp_query'];
				$GLOBALS['wp_the_query']  = $query;
				$GLOBALS['post']          = $old;
				$query->post              = $old;
				$query->queried_object    = $old;
				$query->queried_object_id = $id;
				$query->is_singular       = true;
				$query->setup_postdata( $old );
				$public = 'published' === $state;
				$count  = 0;
				Plugin::single()->generate_post_css();
				$expect( ( $count > 0 ) === $public, "Check current access before header styles for $test." );
				if ( 'classic' !== $kind && ! $public ) {
					BlockStyles::preload( $old );
					$expect( $count === 0, "Check direct block styles for $test." );
				}
				$expect( DocumentAccess::visible( $old ) === $public, "Check the live status for $test." );
				$expect( DocumentAccess::visible( $old, true ) === $public, "Check the shared status for $test." );
				$expect( ( strpos( apply_filters( 'the_content', $old->post_content ), 'Watershed' ) !== false ) === $public, "Check content for $test." );
				$expect( ( strpos( get_the_excerpt( $old ), 'Watershed' ) !== false ) === $public, "Check the excerpt for $test." );
				$expect( $old->post_status === 'publish' && '' === $old->post_password && $old === $GLOBALS['post'], "Leave the caller's query result alone for $test." );
			}
		}
	} finally {
		remove_filter( 'siteorigin_panels_generated_css', $styles, 999 );
		remove_filter( 'siteorigin_panels_settings', $location, 999 );
		Settings::single()->clear_cache();
		wp_set_current_user( $user );
		$GLOBALS['post']         = $prior;
		$GLOBALS['wp_query']     = $loop;
		$GLOBALS['wp_the_query'] = $main;
		if ( $prior instanceof WP_Post && $loop instanceof WP_Query ) {
			$loop->setup_postdata( $prior );
		}
		foreach ( $created as $id ) {
			wp_delete_post( $id, true );
		}
	}
};
