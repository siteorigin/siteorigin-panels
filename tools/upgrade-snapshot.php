<?php
/**
 * Compare stored values across a staging update, even without SiteOrigin active.
 * Run with wp eval-file tools/upgrade-snapshot.php 12 13 --user=operator.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

( static function ( array $ids ) {
	global $wpdb;
	if ( ! current_user_can( 'manage_options' ) || ! $ids ) {
		WP_CLI::error( 'Run as an administrator and specify one or more post IDs.' );
	}

	$posts = array();
	foreach ( $ids as $value ) {
		$id = (int) $value;
		if ( $id < 1 || (string) $id !== (string) $value ) {
			WP_CLI::error( 'Specify positive post IDs separated by spaces.' );
		}
		$type = get_post_type( $id );
		if ( ! $type || ! post_type_exists( $type ) || ! current_user_can( 'edit_post', $id ) ) {
			WP_CLI::error( 'Cannot review post ' . $id . '. Check the site, registered post type and your editing permissions.' );
		}
		$posts[ $id ] = true;
	}
	ksort( $posts, SORT_NUMERIC );

	// Read rows as stored. Option filters and deserialization can hide differences.
	$read   = static function ( $rows ) use ( $wpdb ) {
		if ( $wpdb->last_error || ! is_array( $rows ) ) {
			WP_CLI::error( 'Could not read all stored values. Discard this comparison.' );
		}
		return $rows;
	};
	$digest = static function ( array $rows ) {
		return hash( 'sha256', serialize( $rows ) );
	};
	$report = array(
		'site'     => get_current_blog_id(),
		'settings' => $digest(
			$read(
				$wpdb->get_results(
					"SELECT option_name, option_value FROM {$wpdb->options}
					WHERE option_name IN ('home','siteurl','siteorigin_css_mode','siteorigin_panels_settings',
						'siteorigin_panels_display','siteorigin_panels_post_types','siteorigin_panels_home_page_id',
						'siteorigin_widgets_active','siteorigin_premium_active')
					ORDER BY option_name",
					ARRAY_A
				)
			)
		),
	);

	// WP_Widget::save_settings() writes a marker even for a newly registered,
	// unused widget. Keep those rows visible without masking actual changes.
	$empty         = serialize( array( '_multiwidget' => 1 ) );
	$widgets       = array();
	$registrations = array();
	$options       = $read(
		$wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options}
				WHERE option_name IN ('sidebars_widgets','_so_before_rollback_widget_block',
					'_sowb_rollback_widget_block','_sowb_saved_copy_widgets')
					OR option_name LIKE %s OR option_name LIKE %s
				ORDER BY option_name",
				$wpdb->esc_like( 'widget_' ) . '%',
				$wpdb->esc_like( 'so_widget_settings[' ) . '%'
			),
			ARRAY_A
		)
	);
	foreach ( $options as $option ) {
		if ( strpos( $option['option_name'], 'widget_' ) === 0 && $option['option_value'] === $empty ) {
			$registrations[] = $option['option_name'];
		} else {
			$widgets[] = $option;
		}
	}
	$report['widget_areas']  = $digest( $widgets );
	$report['empty_widgets'] = array(
		'count'  => count( $registrations ),
		'digest' => $digest( $registrations ),
	);

	$groups       = array(
		'layout'   => array( 'panels_data' ),
		'premium'  => array( 'siteorigin_premium_meta', 'siteorigin_premium_logo_booster' ),
		'backups'  => array( '_so_archived_layout', '_so_before_conversion', '_so_before_rollback', '_so_panels_import_source', '_sowb_rollback_v2', '_sowb_saved_copy_source' ),
		'media'    => array( '_thumbnail_id', '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_image_alt' ),
		'template' => array( '_wp_page_template' ),
	);
	$keys         = array_merge( ...array_values( $groups ) );
	$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
	foreach ( array_keys( $posts ) as $id ) {
		$rows = $read(
			$wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_content, post_excerpt, post_title, post_name, post_status, post_author,
						post_parent, post_type, menu_order, post_date_gmt, post_modified_gmt
					FROM {$wpdb->posts} WHERE ID = %d",
					$id
				),
				ARRAY_A
			)
		);
		if ( count( $rows ) !== 1 ) {
			WP_CLI::error( 'Post ' . $id . ' disappeared. Repeat the comparison without concurrent edits.' );
		}
		$fields = $rows[0];
		$body   = $fields['post_content'];
		unset( $fields['post_content'] );
		$entry    = array(
			'content' => $digest( array( $body ) ),
			'fields'  => $digest( $fields ),
			'terms'   => $digest(
				$read(
					$wpdb->get_results(
						$wpdb->prepare(
							"SELECT term_taxonomy_id, term_order FROM {$wpdb->term_relationships}
							WHERE object_id = %d ORDER BY term_taxonomy_id",
							$id
						),
						ARRAY_A
					)
				)
			),
		);
		$metadata = $read(
			$wpdb->get_results(
				$wpdb->prepare(
					"SELECT meta_key, meta_value FROM {$wpdb->postmeta}
					WHERE post_id = %d AND meta_key IN ($placeholders) ORDER BY meta_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Generated %s markers only. All keys are passed separately.
					array_merge( array( $id ), $keys )
				),
				ARRAY_A
			)
		);
		foreach ( $groups as $name => $names ) {
			$values = array();
			foreach ( $metadata as $row ) {
				if ( in_array( strtolower( $row['meta_key'] ), $names, true ) ) {
					$values[] = $row;
				}
			}
			$entry[ $name ] = $digest( $values );
		}

		// Conservative hints for XML moves. Never execute shortcodes or load files.
		$hints = array();
		foreach ( array_merge( array( $body ), array_column( $metadata, 'meta_value' ) ) as $text ) {
			if ( preg_match( '/\[gallery\b/i', (string) $text ) ) {
				$hints['gallery'] = true;
			}
			// Select Content can store a quoted number in block JSON or serialized
			// metadata. A nested Layout Builder can add another layer of escaping.
			if ( preg_match( '/"post: [1-9][0-9]*[\\\\]*"/', (string) $text ) ) {
				$hints['post_link'] = true;
			}
			// A form query can contain URL delimiters, escaped separators or
			// bracketed ID lists. Record the field name without reading the IDs.
			if ( preg_match( '/\bpost__(?:not_)?in\b/', (string) $text ) ) {
				$hints['post_selection'] = true;
			}
			if ( preg_match( '~<!--\s+wp:(?:core/)?block\s~', (string) $text ) ) {
				$hints['synced_pattern'] = true;
			}
			if ( preg_match( '/-[0-9]+x[0-9]+\.(?:jpe?g|png|gif|webp|avif)\b/i', (string) $text ) ) {
				$hints['resized_file'] = true;
			}
		}
		ksort( $hints );
		$entry['review_on_import'] = array_keys( $hints );
		$report['posts'][ $id ]    = $entry;
	}
	WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT ) );
} )( $args );
