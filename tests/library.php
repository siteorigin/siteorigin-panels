<?php
/** Import and discovery through real WordPress REST callbacks. No external requests. */
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\LayoutDirectory;
use SiteOrigin\Panels\Library;
use SiteOrigin\Panels\Routes;
use SiteOrigin\Panels\Settings;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'This test creates temporary data on a local installation.' );
}
$count   = 0;
$expect  = static function ( $ok, $note ) use ( &$count ) {
	if ( ! $ok ) {
		throw new RuntimeException( $note );
	}
	++$count;
};
$api     = static function ( $suffix, $args ) {
	$request = new WP_REST_Request( $suffix === '/directory' ? 'POST' : 'GET', '/' . Routes::API . '/library' . $suffix );
	foreach ( $args as $key => $value ) {
		$request[ $key ] = $value;
	}
	return rest_do_request( $request );
};
$doc     = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(
		array(
			'panels_info'         => array(
				'class' => 'Local_Example',
				'grid'  => 0,
				'cell'  => 0,
			),
			'_sow_form_id'        => 'edit-screen',
			'_sow_form_timestamp' => 1234,
			'subgroup'            => array( 'so_field_container_state' => 'open' ),
			'text'                => 'Next Thursday',
		),
	),
	'vendor'     => array( 'version' => 3 ),
);
$library = Library::single();
$actor   = get_current_user_id();
$old     = get_user_meta( $actor, LayoutDirectory::PREFERENCE, true );
$existed = metadata_exists( 'user', $actor, LayoutDirectory::PREFERENCE );
$slug    = 'so-example-' . wp_generate_uuid4();
$dir     = trailingslashit( get_temp_dir() ) . $slug;
if ( ! wp_mkdir_p( $dir ) ) {
	throw new RuntimeException( 'Unable to create the temporary fixture folder.' );
}
$folder                           = static function () use ( $dir ) {
	return array( $dir );
};
$source                           = static function ( $directories ) use ( $slug ) {
	$directories['fixture']      = array(
		'title' => 'Test directory',
		'url'   => 'https://directory.invalid/',
		'args'  => array( 'locale' => $slug ),
	);
	$directories['Grève + Côte'] = $directories['fixture'];
	return $directories;
};
$typed                            = $doc;
$typed['widgets'][0]['languages'] = array(
	'en' => (object) array(),
	'fr' => (object) array( 'Plage' ),
	'ar' => array(),
);
$typed['widgets'][0]['retired']   = (object) array( 'old' );
$typed['vendor']['options']       = (object) array();
$wire                             = static function ( $value, $location ) use ( $expect ) {
	$widget = $value['widgets'][0];
	$expect( wp_json_encode( $widget['languages'] ) === '{"en":{},"fr":{"0":"Plage"},"ar":[]}', 'Widget maps became lists in ' . $location );
	$expect( $value['vendor']['options'] instanceof stdClass && ! isset( $widget['_sow_form_id'] ), 'Metadata or form state was wrong in ' . $location );
};
$activity                         = array();
$transport                        = static function ( $response, $options, $url ) use ( &$activity, $typed ) {
	if ( wp_parse_url( $url, PHP_URL_HOST ) !== 'directory.invalid' ) {
		return new WP_Error( 'local_only', 'Network access is disabled for this test.' );
	}
	parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $args );
	$activity[] = array( $args, $options['reject_unsafe_urls'] ?? false );
	if ( ( $args['action'] ?? '' ) === 'download' ) {
		$body = wp_json_encode( wp_json_encode( $typed ) );
	} elseif ( ( $args['search'] ?? '' ) === 'offline' ) {
		return new WP_Error( 'offline', 'No connection' );
	} elseif ( ( $args['search'] ?? '' ) === 'invalid' ) {
		$body = 'invalid';
	} else {
		$body = wp_json_encode(
			array(
				'items'         => array(
					array(
						'slug'     => 'walk',
						'title'    => 'Coastal walk',
						'category' => 'Travel',
						'niches'   => '["Local Guides","Hiking"]',
						'access'   => 'Free',
						'preview'  => 'https://directory.invalid/layout/walk/',
					),
					array(
						'slug'  => 'event',
						'title' => 'Studio evening',
					),
				),
				'max_num_pages' => 4,
				'categories'    => array( 'so-travel' => 'Travel' ),
				'niches'        => array( 'so-hiking' => 'Hiking' ),
			)
		);
	}
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => $body,
		'headers'  => array(),
		'cookies'  => array(),
	);
};
$ids                              = array();
$path                             = $dir . '/trail.json';
$broken                           = $dir . '/broken.json';
add_filter( 'siteorigin_panels_local_layouts_directories', $folder );
add_filter( 'siteorigin_panels_external_layout_directories', $source );
add_filter( 'pre_http_request', $transport, 999, 3 );
try {
	$presets = array(
		'name'        => 'Walking guide',
		'description' => 'A day out',
	) + $doc;
	$json    = wp_json_encode( $presets );
	file_put_contents( $path, wp_json_encode( $json ) );
	file_put_contents( $broken, '{"widgets"' );
	$expect( $library->decode_panels_data( wp_json_encode( wp_json_encode( $json ) ) ) === $presets, 'Three levels of encoding are readable' );
	$local = $library->get_local_layouts( array( 'plugin-example' => array() ) );
	$expect( count( $local ) === 2 && isset( $local['walking-guide'] ), 'Read valid local files and preserve other providers' );
	$expect( $library->load_layout( 'file', 'Alternative title', $path )['name'] === 'Walking guide', 'Retain a bundled title' );
	$list = $api(
		'',
		array(
			'source' => 'prebuilt',
			'search' => 'Guide',
		)
	)->get_data();
	$expect( in_array( 'walking-guide', array_column( $list['items'], 'id' ), true ), 'Discover a local theme preset through REST' );
	$item = $api(
		'/item',
		array(
			'source' => 'prebuilt',
			'id'     => 'walking-guide',
		)
	)->get_data()['panelsData'];
	$expect( ! isset( $item['filename'], $item['name'] ) && $item['vendor']['version'] === 3, 'Only catalog metadata is omitted on import' );
	$expect( $item['widgets'][0]['subgroup']['so_field_container_state'] === 'closed' && ! isset( $item['widgets'][0]['_sow_form_id'] ), 'Reset containers and form state' );
	$pick = static function ( $id ) use ( $api ) {
		$result = $api(
			'/item',
			array(
				'source' => 'prebuilt',
				'id'     => $id,
			)
		);
		return $result->get_data()['panelsData'] ?? null;
	};
	// Distinct theme layouts may have the same translated label and numeric IDs.
	// Some hosts also use wp-content for get_temp_dir(). Keep the two
	// directories distinct so each cleanup owns just its own fixtures.
	$theme = WP_CONTENT_DIR . '/presets-' . $slug;
	$expect( mkdir( $theme ), 'Create an isolated preset directory.' );
	$directories = static function () use ( $theme ) {
		return array( $theme );
	};
	add_filter( 'siteorigin_panels_local_layouts_directories', $directories, 99 );
	try {
		foreach ( array( 71, 72 ) as $number ) {
			$entry                       = $typed;
			$entry['name']               = 'ÉTÉ au large';
			$entry['id']                 = $number;
			$entry['widgets'][0]['text'] = 'Plan ' . $number;
			$encoded                     = wp_json_encode( $entry );
			file_put_contents( $theme . '/' . $number . '.json', 71 === $number ? $encoded : "\xEF\xBB\xBF" . wp_json_encode( $encoded ) );
		}
		$hits  = $library->query( 'prebuilt', 'été au large', 1 );
		$found = array_column( $hits['items'], 'id' );
		foreach ( array( 71, 72 ) as $number ) {
			$expect( in_array( (string) $number, $found, true ), 'A shared label must not replace a numeric layout ID.' );
			$selected = $pick( (string) $number );
			$expect( 'Plan ' . $number === $selected['widgets'][0]['text'], 'Pick the intended layout by ID.' );
			$wire( $selected, 'theme layout ' . $number );
		}
		foreach ( array( 'webp', 'jpg', 'jpeg', 'gif', 'png' ) as $extension ) {
			$preview = '71.' . $extension;
			touch( $theme . '/' . $preview );
			$local = $library->get_local_layouts( array() );
			$expect( $preview === basename( $local[71]['screenshot'] ), 'Keep the theme preview order when multiple formats exist.' );
		}
	} finally {
		remove_filter( 'siteorigin_panels_local_layouts_directories', $directories, 99 );
		foreach ( array( '71.json', '72.json', '71.webp', '71.jpg', '71.jpeg', '71.gif', '71.png' ) as $file ) {
			if ( is_file( $theme . '/' . $file ) ) {
				unlink( $theme . '/' . $file );
			}
		}
		rmdir( $theme );
	}
	$packed = wp_json_encode( $typed );
	file_put_contents(
		$path,
		wp_json_encode(
			wp_json_encode(
				array(
					'id'          => 'dunes',
					'panels_data' => $typed,
				)
			)
		)
	);
	$provider = static function ( $items ) use ( $library, $path, $packed ) {
		$items['coast']   = array( 'filename' => $path );
		$items['beach']   = $library->load_layout( 'beach', 'Beach', $path );
		$items['harbour'] = array( 'panels_data' => $packed );
		return $items;
	};
	$amend    = static function ( $item, $id ) use ( $pick ) {
		if ( $id === 'dunes' ) {
			$other = $pick( 'harbour' );
			unset( $item['panels_data']['widgets'][0]['retired'] );
			$item['panels_data']['widgets'][0]['text'] = $other['widgets'][0]['text'] . ' at noon';
		}
		return $item;
	};
	add_filter( 'siteorigin_panels_prebuilt_layouts', $provider, 20 );
	add_filter( 'siteorigin_panels_prebuilt_layout', $amend, 20, 2 );
	try {
		$fromTheme = $pick( 'dunes' );
		$wire( $fromTheme, 'the theme directory' );
		$expect( $fromTheme['widgets'][0]['text'] === 'Next Thursday at noon' && ! isset( $fromTheme['widgets'][0]['retired'] ), 'An extension edit was undone by restoring types.' );
		foreach ( array( 'coast', 'beach', 'harbour' ) as $id ) {
			$wire( $pick( $id ), 'provider ' . $id );
		}
		$legacy = $library->item( 'prebuilt', 'beach' );
		$expect( is_array( $legacy['widgets'][0]['languages']['en'] ), 'Legacy PHP callers must keep receiving arrays.' );
		// Capture the JSON that old editors receive. Intercept only the normal
		// AJAX exit so the same WordPress process can clean up these fixtures.
		$request  = $_REQUEST;
		$sent     = new RuntimeException( 'Response complete' );
		$finish   = static function () use ( $sent ) {
			return static function () use ( $sent ) {
				throw $sent;
			};
		};
		$_REQUEST = array(
			'type'         => 'prebuilt',
			'lid'          => 'dunes',
			'_panelsnonce' => wp_create_nonce( 'panels_action' ),
		);
		add_filter( 'wp_doing_ajax', '__return_true', 100 );
		add_filter( 'wp_die_ajax_handler', $finish, 100 );
		$tooBig      = (string) PHP_INT_MAX . '0';
		$baseRequest = $_REQUEST;
		set_error_handler(
			static function ( $severity, $message ) {
				throw new RuntimeException( $message );
			},
			E_WARNING
		);
		try {
			foreach ( array( array(), array( 'postId' => $tooBig ), array( 'postId' => '4.5' ), array( 'page' => $tooBig ), array( 'page' => (string) PHP_INT_MAX ) ) as $extra ) {
				$_REQUEST = $extra + $baseRequest;
				ob_start();
				try {
					if ( isset( $extra['page'] ) ) {
						$library->action_get_prebuilt_layouts();
					} else {
						$library->action_get_prebuilt_layout();
					}
					$expect( false, 'No response for the AJAX client.' );
				} catch ( RuntimeException $stop ) {
					if ( $stop !== $sent ) {
						throw $stop;
					}
					$ajax = json_decode( ob_get_contents() );
					if ( $extra ) {
						$expect( isset( $ajax->success ) && ! $ajax->success, 'Invalid context reached the legacy provider.' );
					} else {
						$expect( $ajax->success && wp_json_encode( $ajax->data ) === wp_json_encode( $fromTheme ), 'Classic AJAX and REST returned different preset data.' );
					}
				} finally {
					ob_end_clean();
				}
			}
		} finally {
			restore_error_handler();
			remove_filter( 'wp_die_ajax_handler', $finish, 100 );
			remove_filter( 'wp_doing_ajax', '__return_true', 100 );
			$_REQUEST = $request;
		}
		file_put_contents(
			$path,
			wp_json_encode(
				array(
					'name'        => 'Cliff',
					'panels_data' => $packed,
				)
			)
		);
		$wire( $pick( 'cliff' ), 'a string inside a theme file' );
	} finally {
		remove_filter( 'siteorigin_panels_prebuilt_layout', $amend, 20 );
		remove_filter( 'siteorigin_panels_prebuilt_layouts', $provider, 20 );
		file_put_contents( $path, wp_json_encode( $json ) );
	}
	$expect(
		$api(
			'/item',
			array(
				'source' => 'prebuilt',
				'id'     => 'missing',
			)
		)->get_status() === 404,
		'Unknown local presets return a useful error'
	);
	$expect( is_wp_error( Library::normalize( null, true, true ) ), 'An invalid filter result cannot create a document' );

	$draft = array(
		'post_title'  => $slug,
		'post_status' => 'draft',
		'post_type'   => 'page',
	);
	$ids[] = wp_insert_post( $draft );
	update_post_meta( $ids[0], 'panels_data', wp_slash( $doc ) );
	$target = $ids[0];
	$scoped = static function ( $presets, $context ) use ( $target, $doc ) {
		if ( $context === array(
			'id'     => 'wc-product-example',
			'postId' => $target,
		) ) {
			$presets['wc-product-example'] = array( 'name' => 'Store product' ) + $doc;
		}
		return $presets;
	};
	add_filter( 'siteorigin_panels_prebuilt_layouts', $scoped, 10, 2 );
	try {
		$paths = array(
			'source' => 'prebuilt',
			'id'     => 'wc-product-example',
		);
		$expect( $api( '/item', $paths )->get_status() === 404, 'An unrelated editing session cannot list this preset.' );
		$paths['postId'] = $target;
		$expect( $api( '/item', $paths )->get_status() === 200, 'The library passes both the item slug and post ID.' );
		$expect( ! in_array( 'wc-product-example', array_column( $api( '', $paths )->get_data()['items'], 'id' ), true ), 'A specific import does not add the preset to every catalog.' );
		$direct           = new WP_REST_Request( 'GET', '/' . Routes::API . '/layouts/wc-product-example' );
		$direct['postId'] = $target;
		$expect( rest_do_request( $direct )->get_status() === 200, 'The pattern picker passes the same context.' );
	} finally {
		remove_filter( 'siteorigin_panels_prebuilt_layouts', $scoped );
	}
	$block    = get_comment_delimited_block_content( Editor::BLOCK, array( 'panelsData' => $doc ), '' );
	$ids[]    = wp_insert_post( wp_slash( $draft + array( 'post_content' => $block . $block ) ) );
	$ids[]    = wp_insert_post( $draft + array( 'post_content' => 'Just an ordinary page.' ) );
	$params   = array(
		'source' => 'clone_page',
		'search' => $slug,
	);
	$response = $api( '', $params )->get_data();
	$expect( count( $response['items'] ) === 3, 'List classic and individual block layouts, omitting ordinary pages' );
	$expect( in_array( $ids[1] . ':1', array_column( $response['items'], 'id' ), true ), 'A second Gutenberg layout is independently selectable' );
	$clone = $api(
		'/item',
		array(
			'source' => 'clone_page',
			'id'     => $ids[0],
		)
	)->get_data()['panelsData'];
	$expect( ! isset( $clone['widgets'][0]['_sow_form_timestamp'] ) && $clone['widgets'][0]['text'] === 'Next Thursday', 'Copies omit stale edit timestamps' );
	$expect( get_post_meta( $ids[0], 'panels_data', true ) === $doc, 'Cloning never updates the source' );
	// Premium 1.74's original Custom Layouts importer passes the builder
	// context instead of a post type. It expects the layout itself as data.
	$attached = static function ( $reference, $extra = array() ) use ( $library, $finish, $sent ) {
		$original = $_REQUEST;
		$_REQUEST = $extra + array(
			'type'         => 'editor_attached',
			'lid'          => $reference,
			'_panelsnonce' => wp_create_nonce( 'panels_action' ),
		);
		add_filter( 'wp_doing_ajax', '__return_true', 100 );
		add_filter( 'wp_die_ajax_handler', $finish, 100 );
		ob_start();
		try {
			$library->action_get_prebuilt_layout();
			throw new RuntimeException( 'Missing importer response.' );
		} catch ( RuntimeException $stop ) {
			if ( $stop !== $sent ) {
				throw $stop;
			}
			return json_decode( ob_get_contents() );
		} finally {
			ob_end_clean();
			$_REQUEST = $original;
			remove_filter( 'wp_die_ajax_handler', $finish, 100 );
			remove_filter( 'wp_doing_ajax', '__return_true', 100 );
		}
	};
	$private  = wp_insert_post( array( 'post_status' => 'private' ) + $draft );
	$ids[]    = $private;
	update_post_meta( $private, 'panels_data', wp_slash( $doc ) );
	$lid  = (string) $private;
	$copy = $attached( $lid );
	$expect( $copy->success && wp_json_encode( $copy->data ) === wp_json_encode( $clone ), 'An editable private page must import through the original Custom Layouts control.' );
	$expect( get_post_meta( $private, 'panels_data', true ) === $doc, 'The importer cannot change the private page.' );
	foreach ( array( '', '0', $lid . ':0', $lid . '.0', $lid . 'x', $tooBig, array( $lid ), (string) $ids[2] ) as $bad ) {
		$rejected = $attached( $bad );
		$expect( $rejected->success === false && ! isset( $rejected->data->widgets ), 'Only an unambiguous page ID can load a layout.' );
	}
	$expect( false === $attached( $lid, array( 'type' => 'unknown' ) )->success, 'Other source names cannot become post lookups.' );
	$expect( is_wp_error( $library->item( 'editor_attached', $lid ) ), 'The compatibility spelling is private to the AJAX importer.' );
	$prohibit = static function ( $caps, $name, $user, $args ) use ( $private ) {
		return $name === 'edit_post' && (int) ( $args[0] ?? 0 ) === $private ? array( 'do_not_allow' ) : $caps;
	};
	add_filter( 'map_meta_cap', $prohibit, 60, 4 );
	try {
		$expect( ! $attached( $lid )->success, 'Import still requires source editing access.' );
		$expect( ! $attached( (string) $target, array( 'postId' => $lid ) )->success, 'Check access to the target when provided.' );
	} finally {
		remove_filter( 'map_meta_cap', $prohibit, 60 );
	}
	add_filter( 'siteorigin_panels_library_post_types', '__return_empty_array', 1000 );
	try {
		$expect( ! $attached( $lid )->success, 'A disabled library post type stays unavailable.' );
	} finally {
		remove_filter( 'siteorigin_panels_library_post_types', '__return_empty_array', 1000 );
	}
	$expect(
		$api(
			'/item',
			array(
				'source' => 'clone_post',
				'id'     => (string) $ids[0],
			)
		)->get_status() === 404,
		'Require a matching source type'
	);
	$expect(
		$api(
			'/item',
			array(
				'source' => 'clone_page',
				'id'     => $ids[1] . ':1',
			)
		)->get_status() === 200,
		'A selected block loads through REST'
	);
	set_error_handler(
		static function ( $severity, $message ) {
			throw new RuntimeException( $message );
		},
		E_WARNING
	);
	try {
		$oversize = (string) PHP_INT_MAX . '9';
		foreach ( array( $oversize, $ids[1] . ':' . $oversize ) as $badId ) {
			$expect(
				$api(
					'/item',
					array(
						'source' => 'clone_page',
						'id'     => $badId,
					)
				)->get_status() === 404,
				'An unknown numeric reference must not select the first layout.'
			);
		}
		$expect(
			$api(
				'/item',
				array(
					'source' => 'clone_page',
					'id'     => $ids[1] . ':00',
				)
			)->get_status() === 200,
			'Padded first layout index stopped working.'
		);
	} finally {
		restore_error_handler();
	}
	wp_set_current_user( 0 );
	$expect( $api( '', $params )->get_status() === 401, 'The library is private to editors' );
	wp_set_current_user( $actor );

	// A template extension may share drafts with the layout picker without
	// turning Page Builder on for every edit screen of that post type.
	$template = 'so_test_' . substr( wp_generate_uuid4(), 0, 8 );
	$share    = static function ( $allowed ) use ( $template ) {
		return array_merge( $allowed, array( $template, $template, 'no_such_source', array(), null ) );
	};
	$deny     = static function ( $caps, $name ) {
		return $name === 'edit_theme_options' ? array( 'do_not_allow' ) : $caps;
	};
	register_post_type(
		$template,
		array(
			'map_meta_cap' => true,
			'capabilities' => array( 'edit_posts' => 'edit_theme_options' ),
		)
	);
	$shared  = wp_insert_post( array( 'post_type' => $template ) + $draft );
	$exclude = static function ( $caps, $name, $user, $args ) use ( $shared ) {
		return $name === 'edit_post' && (int) ( $args[0] ?? 0 ) === $shared ? array( 'do_not_allow' ) : $caps;
	};
	try {
		$expect( $shared > 0, 'Unable to seed a separate template.' );
		update_post_meta( $shared, 'panels_data', wp_slash( $doc ) );
		$list = array( 'source' => 'clone_' . $template );
		$load = $list + array( 'id' => $shared );
		$expect( $api( '/item', $load )->get_status() === 404, 'Unlisted template is visible.' );
		add_filter( 'siteorigin_panels_library_post_types', $share );
		$available = array_count_values( Library::single()->post_types() );
		$expect( $available[ $template ] === 1 && ! isset( $available['no_such_source'] ) && ! in_array( $template, Settings::single()->types(), true ), 'Clone sources changed editor post types.' );
		$expect( count( $api( '', $list )->get_data()['items'] ) === 1, 'Template missing from layout search.' );
		$expect( $api( '/item', $load )->get_data()['panelsData']['widgets'][0]['text'] === 'Next Thursday', 'Failed to open a listed template.' );
		add_filter( 'map_meta_cap', $exclude, 60, 4 );
		$expect( $api( '', $list )->get_data()['items'] === array() && $api( '/item', $load )->get_status() === 404, 'An inaccessible item was available in an allowed source.' );
		remove_filter( 'map_meta_cap', $exclude, 60 );
		add_filter( 'map_meta_cap', $deny, 60, 2 );
		$expect( $api( '', $list )->get_status() === 404 && $api( '/item', $load )->get_status() === 404, 'A capability change left a template available.' );
	} finally {
		remove_filter( 'map_meta_cap', $exclude, 60 );
		remove_filter( 'map_meta_cap', $deny, 60 );
		remove_filter( 'siteorigin_panels_library_post_types', $share );
		if ( $shared ) {
			wp_delete_post( $shared, true );
		}
		unregister_post_type( $template );
	}

	$external = array(
		'source' => 'directory-fixture',
		'page'   => 2,
	);
	$download = array(
		'source' => 'directory-fixture',
		'id'     => 'walk',
	);
	$api( '/directory', array( 'enabled' => false ) );
	$expect( $api( '', $external )->get_status() === 403 && ! $activity, 'The catalog stays offline until enabled' );
	$expect( $api( '/item', $download )->get_status() === 403 && ! $activity, 'Consent also applies to individual downloads' );
	$expect( $api( '/directory', array( 'enabled' => true ) )->get_data()['enabled'] === true, 'A signed-in editor can enable the directory' );
	$result = $api( '', $external )->get_data();
	$expect( $result['max_num_pages'] === 4 && count( $result['items'] ) === 2, 'Directory keeps server pagination intact' );
	$expect( $result['items'][0]['class'] === 'so-travel so-local-guides so-hiking' && $result['categories']['so-travel'] === 'Travel', 'Preserve filter terms with their prefixes' );
	$expect( $activity[0][0]['page'] === '2' && $activity[0][0]['locale'] === $slug && $activity[0][1], 'Pass provider options and pagination through the WordPress safe HTTP client' );
	$expect( $api( '', $external )->get_data() === $result && count( $activity ) === 1, 'Unfiltered pages have an editor-specific cache' );
	$api( '', $external + array( 'search' => 'rain & sea' ) );
	$expect( $activity[1][0]['search'] === 'rain & sea', 'Multiword searches retain their separators' );
	$expect( $api( '', $external + array( 'search' => 'offline' ) )->get_status() === 502, 'A failed directory request reports the outage' );
	$expect( $api( '', $external + array( 'search' => 'invalid' ) )->get_status() === 502, 'A broken directory response does not look like an empty result' );
	$remote = $api( '/item', $download )->get_data()['panelsData'];
	$expect( $remote['widgets'][0]['text'] === 'Next Thursday', 'Decode historical directory downloads' );
	$wire( $remote, 'a directory download' );
	foreach ( array( 'Grève + Côte', urlencode( 'Grève + Côte' ) ) as $alias ) {
		$source_id = array( 'source' => 'directory-' . $alias );
		$expect( $api( '', $source_id + $external )->get_status() === 200, 'Directory names survive REST and legacy menu encoding.' );
		$expect( $api( '/item', $source_id + $download )->get_status() === 200, 'Named directory items load consistently.' );
	}
	$unchanged = count( $activity );
	$expect( $api( '', array( 'source' => 'directory-FIXTURE' ) )->get_status() !== 200 && count( $activity ) === $unchanged, 'Distinct source names must not resolve to another directory.' );
	$expect( ! $api( '/directory', array( 'enabled' => false ) )->get_data()['enabled'] && $api( '', $external )->get_status() === 403, 'Opting out prevents use of previously cached listings' );
} finally {
	wp_set_current_user( $actor );
	remove_filter( 'pre_http_request', $transport, 999 );
	remove_filter( 'siteorigin_panels_local_layouts_directories', $folder );
	remove_filter( 'siteorigin_panels_external_layout_directories', $source );
	if ( $existed ) {
		update_user_meta( $actor, LayoutDirectory::PREFERENCE, $old );
	} else {
		delete_user_meta( $actor, LayoutDirectory::PREFERENCE );
	}
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( array( $path, $broken ) as $file ) {
		if ( is_file( $file ) ) {
			unlink( $file );
		}
	}
	rmdir( $dir );
}
WP_CLI::success( "$count library checks passed." );
