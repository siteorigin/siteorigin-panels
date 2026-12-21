<?php
/** Published mixed pages must not silently switch editors or lose either document. */
use SiteOrigin\Panels\Abilities;
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\Layout;
use SiteOrigin\Panels\Layouts;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\PostPreview;
use SiteOrigin\Panels\Seo;
use SiteOrigin\Panels\Sources;
use SiteOrigin\Panels\Tools;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a disposable local site and an administrator.' );
}
$checks                         = 0;
$expect                         = static function ( $condition, $reason ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $reason );
	}
	++$checks;
};
$legacy                         = array(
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
				'grid'  => 0,
				'cell'  => 0,
				'class' => 'WP_Widget_Custom_HTML',
			),
			'title'       => '',
			'content'     => '<p>Previous trail</p>',
		),
	),
);
$block                          = $legacy;
$block['widgets'][0]['content'] = '<p>Current trip</p>';
$paragraph                      = '<!-- wp:paragraph --><p>Current guide</p><!-- /wp:paragraph -->';
$button                         = '<!-- wp:sowb/siteorigin-widget-button-widget {"widgetData":{"text":"Walk with us","url":"https://example.org/path"}} --><a href="https://example.org/path">Walk with us</a><!-- /wp:sowb/siteorigin-widget-button-widget -->';
$group                          = '<!-- wp:group --><div class="wp-block-group">' . $paragraph . $button . '</div><!-- /wp:group -->';
$original                       = $GLOBALS['post'] ?? null;
$request                        = $_GET;
$owner                          = get_current_user_id();
$draft                          = 0;
$id                             = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_content' => $group,
			'post_title'   => 'Guide',
			'post_status'  => 'publish',
		)
	)
);
try {
	if ( defined( 'SOW_BUNDLE_VERSION' ) && version_compare( SOW_BUNDLE_VERSION, '2.0.0-dev', '<' ) && class_exists( 'SiteOrigin_Widgets_Bundle_Widget_Block', false ) &&
		method_exists( 'SiteOrigin_Widgets_Bundle_Widget_Block', 'clear_panels_data_for_widget_blocks' ) ) {
		$bundle = SiteOrigin_Widgets_Bundle_Widget_Block::single();
		foreach ( array( 'page', 'post' ) as $slug ) {
			$expect( has_action( 'rest_pre_insert_' . $slug, array( $bundle, 'server_side_validation' ) ) === 10, 'Retain the original Bundle widget validation.' );
			$expect( has_action( 'rest_after_insert_' . $slug, array( $bundle, 'clear_panels_data_for_widget_blocks' ) ) === false, 'The active Page Builder owns the retired layout.' );
		}
	}
	update_post_meta( $id, 'panels_data', wp_slash( $legacy ) );
	$post            = get_post( $id );
	$GLOBALS['post'] = $post;
	setup_postdata( $post );
	$state = Documents::read( $id );
	$expect( Sources::secondary( $post ) && ! Sources::classic( $id ), 'Saved nested blocks did not take precedence.' );
	$expect( ! Sources::blocks( '<div class="panel-layout" id="pl-4">' . $button . '</div>' ), 'A historic generated wrapper was mistaken for a block page.' );
	$expect( ! Sources::blocks( 'An unfinished <!-- wp: paragraph' ) && ! Sources::blocks( 'A post about &lt;!-- wp:paragraph --&gt;' ), 'An incomplete comment changed the selected editor.' );
	$expect( ! Plugin::is_panel() && ! PostPreview::layout( $id ) && ! Layout::get( $id ), 'The classic source remained active.' );
	$expect( Editor::choose( true, $post ) && ! Editor::choose( false, $post ), 'Editor choice did not respect WordPress.' );
	$_GET['siteorigin_panels'] = '1';
	$expect( Editor::choose( true, $post ), 'Old quick link selected the wrong layout.' );
	unset( $_GET['siteorigin_panels'] );
	$box = Html::capture(
		static function () use ( $post ) {
			Editor::box( $post );
		}
	);
	$expect( strpos( $box, Tools::SLUG ) !== false && strpos( $box, 'name="panels_data"' ) === false, 'A forced classic screen could submit the older layout.' );
	$output = apply_filters( 'the_content', $post->post_content );
	$expect( strpos( $output, 'Current guide' ) !== false && strpos( $output, 'Walk with us' ) !== false && strpos( $output, 'Previous trail' ) === false, 'Native button or surrounding content was hidden.' );
	$expect( Seo::media( 'New media', $post ) === 'New media' && Seo::analysis( 'New copy', $post ) === 'New copy', 'A search indexer received the old layout.' );
	$plan = Conversion::describe( $id );
	$expect( $plan['source'] === 'secondary' && array_keys( $plan['choices'] ) === array( 'recover' ), 'Only a separate recovery should be offered.' );
	$expect( is_wp_error( Conversion::run( $id, 'recover', true ) ) && is_wp_error( Conversion::run( $id, 'refresh', true ) ), 'An in-place conversion of competing sources was allowed.' );
	$expect( is_wp_error( Admin::single()->save( $id, $legacy ) ) && ! Admin::single()->copy_content_to_post( $post, $id, $legacy ), 'Classic save replaced a block page.' );
	$draft = Conversion::run( $id, 'recover', false, $plan['token'] );
	$expect( is_int( $draft ) && $draft !== $id && get_post_status( $draft ) === 'draft', 'Recovery did not create an unpublished draft.' );
	$expect( strpos( get_post_field( 'post_content', $draft ), 'Previous trail' ) !== false && Sources::classic( $draft ) && ! Sources::secondary( $draft ), 'Recovery draft lost the editable layout.' );
	$expect( Documents::read( $id ) === $state, 'Recovery changed the original.' );
	$save            = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $id );
	$save['content'] = $state['content'] . "\n" . serialize_block( Blocks::block( $block ) );
	$response        = rest_do_request( $save );
	$expect( $response->get_status() === 200 && get_post_meta( $id, 'panels_data', true ) === $legacy, 'REST save dropped the recoverable layout.' );
	$expect( is_wp_error( Conversion::run( $id, 'recover', false, $plan['token'] ) ), 'An obsolete recovery review created a draft.' );
	$current         = get_post( $id );
	$GLOBALS['post'] = $current;
	$output          = apply_filters( 'the_content', $current->post_content );
	$expect( strpos( $output, 'Current trip' ) !== false && strpos( $output, 'Current guide' ) !== false && strpos( $output, 'Previous trail' ) === false, 'A layout block in a mixed page disappeared.' );
	$expect( Layouts::single()->read_layouts( $id )['source'] === 'mixed', 'Programmatic clients lost visibility of an existing layout.' );
	$revision                        = wp_get_post_revisions(
		$id,
		array(
			'numberposts' => 1,
			'fields'      => 'ids',
		)
	);
	$revision                        = reset( $revision );
	$edited                          = $legacy;
	$edited['widgets'][0]['content'] = '<p>Updated older text</p>';
	$result                          = Abilities::single()->layout_update(
		array(
			'post_id'     => $id,
			'panels_data' => $edited,
		)
	);
	$expect( ! empty( $result['updated'] ) && get_post_field( 'post_content', $id, 'raw' ) === $current->post_content, 'Metadata ability replaced a neighbouring block.' );
	$save            = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $id );
	$save['content'] = '';
	$response        = rest_do_request( $save );
	$expect( $response->get_status() === 200 && get_post_field( 'post_content', $id, 'raw' ) === '' && Sources::secondary( $id ), 'Clearing the last block resurrected the obsolete layout.' );
	$expect( ! Sources::classic( $id ) && get_post_meta( $id, 'panels_data', true )['widgets'][0]['content'] === '<p>Updated older text</p>', 'An empty block page lost its archived copy.' );
	$emptyVersion = wp_get_post_revisions(
		$id,
		array(
			'numberposts' => 1,
			'fields'      => 'ids',
		)
	);
	$emptyVersion = reset( $emptyVersion );
	if ( $emptyVersion && $revision ) {
		wp_restore_post_revision( $revision );
		$expect( ! get_post_meta( $id, Sources::ARCHIVED, true ) && Sources::secondary( $id ), 'Block revision did not restore the source state.' );
		wp_restore_post_revision( $emptyVersion );
		$expect( get_post_meta( $id, Sources::ARCHIVED, true ) && ! Sources::classic( $id ), 'Revision of an empty block page resurrected its classic layout.' );
	}
	wp_set_current_user( 0 );
	$expect( is_wp_error( Conversion::describe( $id ) ) && is_wp_error( Conversion::run( $id, 'recover' ) ), 'Anonymous recovery should be unavailable.' );
	wp_set_current_user( $owner );
	delete_post_meta( $id, 'panels_data' );
	$expect( ! metadata_exists( 'post', $id, Sources::ARCHIVED ), 'A removed layout left a stale archive marker.' );
	update_post_meta( $id, 'panels_data', wp_slash( $legacy ) );
	$expect( Sources::classic( $id ) === $legacy, 'An intentional new layout stayed hidden.' );
	WP_CLI::success( "$checks mixed source and recovery checks passed." );
} finally {
	wp_set_current_user( $owner );
	$GLOBALS['post'] = $original;
	$_GET            = $request;
	if ( is_int( $draft ) && $draft && $draft !== $id ) {
		wp_delete_post( $draft, true );
	}
	wp_delete_post( $id, true );
}
