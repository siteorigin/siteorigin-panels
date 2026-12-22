<?php
/** Edit saved site templates and parts through their own WordPress controllers. */
use SiteOrigin\Panels\BlockSpans;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\TemplateSource;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'edit_theme_options' ) ) {
	throw new RuntimeException( 'Use a local template editor test account.' );
}
$checks      = 0;
$expect      = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$call        = static function ( $method, $route, $parameters = array() ) use ( $expect ) {
	$request = new WP_REST_Request( $method, $route );
	if ( $method === 'GET' ) {
		$request->set_query_params( $parameters );
	} else {
		$request->set_body_params( $parameters );
	}
	$result = rest_do_request( $request );
	$data   = $result->get_data();
	$expect( in_array( $result->get_status(), array( 200, 201 ), true ), $method . ' ' . $route . ' ' . ( $data['message'] ?? $result->get_status() ) );
	return $data;
};
$document    = array(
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
				'cell'  => 0,
				'grid'  => 0,
			),
			'text'        => 'Low tide',
		),
	),
	'extension'  => json_decode( '{"all":{"0":"Coast","1":{}},"empty":{},"list":[],"steps":[{},{"0":[]}]}' ),
);
$make        = static function ( $key ) use ( $document ) {
	return get_comment_delimited_block_content(
		Editor::BLOCK,
		array(
			'builder_id' => $key,
			'panelsData' => $document,
		),
		''
	);
};
$paragraph   = '<!-- wp:paragraph --><p>Harbour report</p><!-- /wp:paragraph -->';
$check       = static function ( $body, $message ) use ( $expect, $document ) {
	$layout = BlockSpans::layoutSource( $body );
	$expect( wp_json_encode( $layout->extension ?? null ) === wp_json_encode( $document['extension'] ), $message . ' changed the layout extension objects.' );
};
$removed     = array();
$owner       = get_current_user_id();
$patternName = 'so-test/tide-' . wp_generate_uuid4();
$registered  = function_exists( 'resolve_pattern_blocks' ) && register_block_pattern(
	$patternName,
	array(
		'title'   => 'Tidal chart',
		'content' => $make( 'from-pattern' ),
	)
);
try {
	if ( $registered ) {
		$cycle     = $patternName . '-cycle';
		$reference = get_comment_delimited_block_content( 'core/pattern', array( 'slug' => $cycle ), '' );
		$real      = get_comment_delimited_block_content( 'core/pattern', array( 'slug' => $patternName ), '' );
		$expect(
			register_block_pattern(
				$cycle,
				array(
					'title'   => 'Cycle',
					'content' => $reference,
				)
			),
			'Set up a circular pattern.'
		);
		try {
			$expect( ( new TemplateSource() )->expand( $real . $reference, 0 ) === '', 'Discard all hints from a circular pattern.' );
			$expect( ( new TemplateSource() )->expand( str_repeat( $real, 257 ), 0 ) === '', 'Repeated references have a work limit.' );
			$expect( ( new TemplateSource() )->expand( $real . str_repeat( 'x', 1048576 ), 0 ) === '', 'Bound the size of a repeated pattern.' );
			$expect( substr_count( ( new TemplateSource() )->expand( $real . $real, 0 ), 'from-pattern' ) === 2, 'Allow independent occurrences of a named pattern.' );
		} finally {
			unregister_block_pattern( $cycle );
		}
	}
	foreach ( array( 'wp_template', 'wp_template_part' ) as $type ) {
		$entity          = new WP_Block_Template();
		$entity->id      = get_stylesheet() . '//so-harbour-' . wp_generate_uuid4();
		$entity->type    = $type;
		$entity->source  = 'theme';
		$entity->content = $paragraph;
		if ( $registered ) {
			$entity->content .= get_comment_delimited_block_content( 'core/pattern', array( 'slug' => $patternName ), '' );
		}
		$entity->content .= $paragraph . $make( 'on-page' );
		$parsed           = parse_blocks( $entity->content );
		$expanded         = $registered ? resolve_pattern_blocks( $parsed ) : $parsed;
		$lossy            = str_replace( 'Harbour report', 'Port ouvert', serialize_blocks( $expanded ) );
		$record           = array(
			'id'      => $entity->id,
			'content' => array( 'raw' => $lossy ),
		);
		$lookups          = 0;
		$lookup           = static function ( $value, $key, $kind ) use ( $entity, &$lookups ) {
			++$lookups;
			return $key === $entity->id && $kind === $entity->type ? $entity : $value;
		};
		add_filter( 'pre_get_block_template', $lookup, 10, 3 );
		add_filter( 'pre_get_block_file_template', $lookup, 10, 3 );
		try {
			foreach ( array( array( 'wp_id' => 0 ), array( 'wp_id' => '0' ), array() ) as $projection ) {
				$result = BlockSpans::templateItem( $projection + $record, $type );
				$fixed  = $result['content']['raw'];
				$expect( substr_count( $fixed, '"all":{"0":"Coast","1":{}}' ) === ( $registered ? 2 : 1 ), "Container types in $type with no stored post." );
				$expect( parse_blocks( $fixed ) === parse_blocks( $lossy ) && substr_count( $fixed, 'Port ouvert' ) === 2, 'Preserve translated values and block-hook metadata.' );
				$expect( ! $registered || strpos( $fixed, 'from-pattern' ) < strpos( $fixed, 'on-page' ), 'Keep the order of layouts supplied by a pattern.' );
			}
			$before = $lookups;
			foreach ( array( 'foreign-theme//page', 'no-theme-id', get_stylesheet() . '//', get_stylesheet() . '//../page', get_stylesheet() . '///page', get_stylesheet() . '//foo//page', get_stylesheet() . "//pa\0ge" ) as $unrelated ) {
				$test = array( 'id' => $unrelated ) + $record;
				$expect( BlockSpans::templateItem( $test, $type ) === $test, 'Ignore unrelated files.' );
			}
			$expect( BlockSpans::templateItem( $record, 'page' ) === $record, 'Only process template and template part controllers.' );
			wp_set_current_user( 0 );
			$expect( BlockSpans::templateItem( $record, $type ) === $record && $before === $lookups, 'No theme lookups for invalid entities or a logged-out visitor.' );
		} finally {
			wp_set_current_user( $owner );
			remove_filter( 'pre_get_block_template', $lookup, 10 );
			remove_filter( 'pre_get_block_file_template', $lookup, 10 );
		}
	}
} finally {
	if ( $registered ) {
		unregister_block_pattern( $patternName );
	}
}
try {
	foreach ( array( 'wp_template', 'wp_template_part' ) as $type ) {
		$base   = '/wp/v2/' . get_post_type_object( $type )->rest_base;
		$key    = 'so-harbour-' . wp_generate_uuid4();
		$text   = $paragraph . '<!-- wp:group --><div class="wp-block-group">' . $make( $key ) . '</div><!-- /wp:group -->';
		$fields = array(
			'slug'    => $key,
			'title'   => 'Harbour',
			'status'  => 'publish',
			'content' => $text,
		);
		if ( $type === 'wp_template_part' ) {
			// The 5.9 controller otherwise reads the area from a missing original.
			$fields['area'] = WP_TEMPLATE_PART_AREA_UNCATEGORIZED;
		}
		$created = $call( 'POST', $base, $fields );
		$id      = (int) ( $created['wp_id'] ?? 0 );
		if ( $id && get_post_type( $id ) === $type && get_post_field( 'post_name', $id, 'raw' ) === $key ) {
			$removed[] = $id;
		}
		$expect( in_array( $id, $removed, true ), 'Missing database-backed template of type ' . $type );
		$route = $base . '/' . $created['id'];
		$read  = static function () use ( $id ) {
			return get_post_field( 'post_content', $id, 'raw' );
		};
		$saved = $read();
		$check( $saved, $type . ' creation in storage' );
		$check( $created['content']['raw'], $type . ' creation response' );
		foreach ( array( 'edit', 'view' ) as $context ) {
			foreach ( array( array(), array( '_fields' => 'content.raw' ) ) as $fields ) {
				$params = array( 'context' => $context ) + $fields;
				$record = $call( 'GET', $route, $params );
				$check( $record['content']['raw'], "$type $context single" );
				$list = $call( 'GET', $base, $params + array( 'wp_id' => $id ) );
				$expect( count( $list ) === 1, 'The collection did not return the requested record.' );
				$check( $list[0]['content']['raw'], "$type $context list" );
			}
		}
		$summary = $call(
			'GET',
			$route,
			array(
				'context' => 'edit',
				'_fields' => 'id,slug',
			)
		);
		$expect( ! isset( $summary['content'] ) && $saved === $read(), 'A summary must not add content or change storage.' );
		// Earlier callbacks can annotate the Layout, insert siblings, or localize values.
		$lossy    = serialize_blocks( parse_blocks( $saved ) );
		$extra    = '<!-- wp:paragraph {"className":"tide"} --><p>High water</p><!-- /wp:paragraph -->';
		$filtered = $extra . str_replace( '"builder_id":', '"report":"added","builder_id":', $lossy );
		$inject   = static function ( $response, $handler, $request ) use ( &$filtered, $route ) {
			if ( $request->get_route() === $route ) {
				$response->data['content']['raw'] = $filtered;
			}
			return $response;
		};
		add_filter( 'rest_request_after_callbacks', $inject, 50, 3 );
		try {
			$record = $call( 'GET', $route, array( 'context' => 'edit' ) );
			$live   = $record['content']['raw'];
			$check( $live, $type . ' filtered response' );
			$expect( strpos( $live, $extra ) === 0 && strpos( $live, '"report":"added"' ) !== false, 'A block annotation or sibling was overwritten.' );
			foreach ( array( str_replace( 'Coast', 'Küste', $lossy ), str_replace( $key, 'another', $lossy ), $lossy . $lossy, $paragraph ) as $change ) {
				$expect( $change !== $lossy, 'The response filter fixture did not change.' );
				$filtered = $change;
				$record   = $call( 'GET', $route, array( 'context' => 'edit' ) );
				$expect( $record['content']['raw'] === $change, 'A different or ambiguous Layout was overwritten.' );
			}
		} finally {
			remove_filter( 'rest_request_after_callbacks', $inject, 50 );
		}
		$item       = array(
			'wp_id'   => $id,
			'content' => array( 'raw' => $lossy ),
		);
		$request    = new WP_REST_Request( 'GET', $route );
		$controller = get_post_type_object( $type )->get_rest_controller();
		$callback   = array( 'callback' => array( $controller, 'get_item' ) );
		$dispatch   = static function ( $handler, $request, $status = 200 ) use ( $item ) {
			return Blocks::templateResponse( new WP_REST_Response( $item, $status ), $handler, $request )->get_data();
		};
		$check( $dispatch( $callback, $request )['content']['raw'], 'Template handler' );
		$expect( $dispatch( $callback, $request, 400 ) === $item, 'Changed a failed response.' );
		$expect( $dispatch( $callback, new WP_REST_Request( 'GET', '/wp/v2/templates-alternate' ) ) === $item, 'Changed a different route.' );
		$expect( $dispatch( array( 'callback' => array( $controller, 'delete_item' ) ), $request ) === $item, 'Changed a deletion response.' );
		$expect( $dispatch( array( 'callback' => array( new stdClass(), 'get_item' ) ), $request ) === $item, 'Changed an unrelated callback.' );
		$other = $type === 'wp_template' ? 'wp_template_part' : 'wp_template';
		$expect( BlockSpans::templateItem( $item, $other ) === $item, 'A different entity type acquired map hints.' );
		foreach ( array( null, 'extension', array( 'content' => new stdClass() ), array( 'wp_id' => 0 ) + $item, array( 'wp_id' => true ) + $item ) as $unknown ) {
			$expect( BlockSpans::templateItem( $unknown, $type ) === $unknown, 'An unknown entity was changed.' );
		}
		try {
			wp_set_current_user( 0 );
			$expect( $dispatch( $callback, $request ) === $item && BlockSpans::templateItem( $item, $type ) === $item, 'A logged-out response gained editing information.' );
		} finally {
			wp_set_current_user( $owner );
		}
		$metadata = $call( 'POST', $route, array( 'title' => 'Harbour today' ) );
		$check( $metadata['content']['raw'], $type . ' title save' );
		$expect( $read() === $saved, 'The title edit changed stored block content.' );
		$edit    = str_replace( 'Harbour report', 'High tide forecast', $metadata['content']['raw'] );
		$updated = $call( 'POST', $route, array( 'content' => array( 'raw' => $edit ) ) );
		$check( $updated['content']['raw'], $type . ' sibling edit response' );
		$check( $read(), $type . ' sibling edit in storage' );
		$expect( strpos( $read(), 'High tide forecast' ) !== false, 'The sibling edit did not reach the template.' );
	}
	$pattern = wp_insert_post(
		wp_slash(
			array(
				'post_type'    => 'wp_block',
				'post_title'   => 'Harbour sign',
				'post_status'  => 'draft',
				'post_content' => $make( 'sign' ),
			)
		)
	);
	$expect( $pattern > 0, 'Could not create the synced pattern.' );
	$removed[] = $pattern;
	$post      = get_post( $pattern );
	$input     = array( 'content' => array( 'raw' => serialize_blocks( parse_blocks( $post->post_content ) ) ) );
	foreach ( array( 'view', 'edit', 'embed' ) as $context ) {
		$result = BlockSpans::editResponse( new WP_REST_Response( $input ), $post, array( 'context' => $context ) )->get_data();
		if ( $context === 'embed' ) {
			$expect( $result === $input, 'Changed a pattern embed.' );
		} else {
			$check( $result['content']['raw'], $context . ' pattern' );
		}
	}
} finally {
	wp_set_current_user( $owner );
	foreach ( $removed as $id ) {
		wp_delete_post( $id, true );
	}
}
WP_CLI::success( "$checks template object checks passed." );
