<?php
/** Real Polylang term groups, the plugin's metadata copier and independent translated layouts. */
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\ClassicMaps;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Routes;
use SiteOrigin\Panels\Translations;
use SiteOrigin\Panels\Sources;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) || ! function_exists( 'PLL' ) ) {
	throw new RuntimeException( 'Run on an isolated local Polylang site as administrator.' );
}
$languages = pll_languages_list();
if ( count( $languages ) < 3 || ! isset( PLL()->sync->post_metas ) ) {
	throw new RuntimeException( 'Configure at least three languages first.' );
}
$checks = 0;
$expect = static function ( $condition, $details ) use ( &$checks ) {
	if ( ! $condition ) {
		throw new RuntimeException( $details );
	}
	++$checks;
};
$pages  = array();
$drafts = array();
$docs   = array();
try {
	foreach ( $languages as $lang ) {
		$id = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Language test ' . $lang,
				'post_status' => 'draft',
			),
			true
		);
		$expect( ! is_wp_error( $id ), 'Could not create a temporary page.' );
		$pages[ $lang ] = $id;
		pll_set_post_language( $id, $lang );
		$docs[ $lang ] = array(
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
					'text'        => "$lang • Été \\ الصّيف",
				),
			),
		);
		update_post_meta( $id, 'panels_data', wp_slash( $docs[ $lang ] ) );
	}
	pll_save_post_translations( $pages );
	$sorted = static function ( $post_id ) {
		$links = pll_get_post_translations( $post_id );
		ksort( $links );
		return $links;
	};
	$group  = $sorted( reset( $pages ) );
	foreach ( $pages as $lang => $id ) {
		$before = Documents::read( $id );
		$plan   = Conversion::describe( $id );
		foreach ( array( 'refresh', 'block', 'portable' ) as $format ) {
			$draft = Conversion::run( $id, $format, false, $plan['token'] );
			$expect( is_int( $draft ) && $draft !== $id && $draft > 0, "Could not create the $lang $format draft." );
			$drafts[] = $draft;
			$expect( pll_get_post_language( $draft ) === $lang, "The $format copy defaulted to a different language from $lang." );
			$members = pll_get_post_translations( $draft );
			$expect( ! array_intersect( $pages, $members ) && count( $members ) <= 1, 'A draft was linked to an existing translation.' );
			$expect( $sorted( $id ) === $group && Documents::read( $id ) === $before, 'The original document or translation group changed during conversion.' );
			$updated = wp_update_post(
				array(
					'ID'         => $draft,
					'post_title' => 'Another ' . $lang . ' walk',
				),
				true
			);
			$expect( $updated === $draft && pll_get_post_language( $draft ) === $lang && $sorted( $id ) === $group, 'Editing an independent copy changed a language or group.' );
		}
		$expect( Conversion::run( $id, 'block', true, $plan['token'] ) === $id && pll_get_post_language( $id ) === $lang, 'An in-place conversion changed a language.' );
		$expect( Documents::restore( $id ) === $id && Documents::read( $id ) === $before && $sorted( $id ) === $group, 'Reversing an in-place conversion changed a translation.' );
	}
	$sample = end( $drafts );
	$plan   = Conversion::describe( $sample );
	pll_set_post_language( $sample, $languages[0] );
	$stale = Conversion::run( $sample, 'builder', false, $plan['token'] );
	$expect( is_wp_error( $stale ) && $stale->get_error_code() === 'so_conversion_stale', 'A stale conversion review did not account for the changed language.' );
	$beforeLocale    = get_locale();
	$beforeDirection = is_rtl();
	foreach ( $pages as $lang => $id ) {
		$choice    = array(
			'postId'     => $id,
			'panelsData' => $docs[ $lang ],
		);
		$locale    = str_replace( '_', '-', pll_get_post_language( $id, 'locale' ) );
		$direction = pll_get_post_language( $id, 'is_rtl' ) ? 'rtl' : 'ltr';
		foreach ( array( '', 'unregistered', array( $lang ) ) as $invalid ) {
			$preview = Routes::preview( $choice + array( 'previewLanguage' => $invalid ) );
			$expect( $preview['previewLang'] === $locale && $preview['previewDir'] === $direction, 'The stored translation lost its preview language.' );
		}
		$new = Routes::preview(
			array(
				'postId'          => reset( $pages ),
				'panelsData'      => $docs[ $lang ],
				'previewLanguage' => $lang,
			)
		);
		$expect( $new['previewLang'] === $locale && $new['previewDir'] === $direction, 'A draft could not preview the selected Polylang language.' );
		$expect( get_locale() === $beforeLocale && is_rtl() === $beforeDirection && pll_get_post_language( reset( $pages ) ) === $languages[0], 'An unsaved preview changed the site, user or post language.' );
	}
	list( $one, $two, $three ) = $languages;
	$source                    = $pages[ $one ];
	$target                    = $pages[ $two ];
	$independent               = $pages[ $three ];
	$expect( count( pll_get_post_translations( $source ) ) === count( $pages ), 'Polylang did not join all translations.' );
	$expect( has_filter( 'pll_copy_post_metas', array( Translations::single(), 'copy_panels_data' ) ) === 22, 'WPML ownership must be resolved before applying an explicit sync decision.' );
	$engine = PLL()->sync->post_metas;
	$engine->copy( $source, $target, $two );
	$expect( get_post_meta( $target, 'panels_data', true ) === $docs[ $two ], 'An independent translation was overwritten during an ordinary copy.' );
	$term   = wp_get_object_terms( $source, 'post_translations' )[0];
	$sync   = array(
		$one   => 'pair',
		$two   => 'pair',
		$three => 'separate',
	);
	$result = wp_update_term( $term->term_id, 'post_translations', array( 'description' => maybe_serialize( $pages + array( 'sync' => $sync ) ) ) );
	$expect( ! is_wp_error( $result ), 'Could not set the group metadata.' );
	clean_object_term_cache( $source, 'page' );
	$input = array( '_thumbnail_id', 'panels_data', 'panels_data', Documents::BACKUP, '_so_layout_revision', Sources::ARCHIVED, ClassicMaps::KEY );
	$keys  = apply_filters( 'pll_copy_post_metas', $input, true, $source, $target, $two );
	$expect( count( array_keys( $keys, 'panels_data', true ) ) === 1 && in_array( '_thumbnail_id', $keys, true ), 'Linked translation missing its layout or duplicated keys.' );
	$keys = apply_filters( 'pll_copy_post_metas', $input, true, (string) $source, (string) $target, $two );
	$expect( in_array( 'panels_data', $keys, true ), 'A copy with decimal string IDs was omitted.' );
	foreach ( array( $target . 'x', true, array( $target ), $target + 0.2 ) as $other ) {
		$invalid = apply_filters( 'pll_copy_post_metas', $input, true, $source, $other, $two );
		$expect( ! in_array( 'panels_data', $invalid, true ), 'A malformed target identifier was treated as a real translation.' );
	}
	$expect( ! in_array( Documents::BACKUP, $keys, true ) && ! in_array( '_so_layout_revision', $keys, true ), 'A translation received private restore metadata.' );
	$expect( ! in_array( Sources::ARCHIVED, $keys, true ), 'A translation inherited another editor’s source decision.' );
	$first = Widgets::update(
		'WP_Widget_Text',
		array(
			'pll_lang' => $two,
			'text'     => 'Une promenade',
		),
		array(),
		true
	);
	$expect( $first['pll_lang'] === $two, 'The widget did not accept an installed language.' );
	$second = Widgets::update( 'WP_Widget_Text', array( 'text' => 'Le sentier' ), $first, true );
	$expect( $second['pll_lang'] === $two, 'An editor without the language field reset the widget language.' );
	$third = Widgets::update(
		'WP_Widget_Text',
		array(
			'pll_lang' => '0',
			'text'     => 'All languages',
		),
		$second,
		true
	);
	$expect( ! isset( $third['pll_lang'] ), 'An explicit all-languages selection did not clear the old language.' );
	$fourth = Widgets::update(
		'WP_Widget_Text',
		array(
			'pll_lang' => 'missing-language',
			'text'     => 'A guide',
		),
		array(),
		true
	);
	$expect( ! isset( $fourth['pll_lang'] ), 'Widget language must refer to an installed language.' );
	$engine->copy( $source, $target, $two, true );
	$expect( get_post_meta( $target, 'panels_data', true ) === $docs[ $one ], 'Polylang did not carry the grouped layout through its actual metadata API.' );
	$engine->copy( $source, $independent, $three, true );
	$expect( get_post_meta( $independent, 'panels_data', true ) === $docs[ $three ], 'A separate sync group inherited another language’s content.' );
	$typed                 = $docs[ $one ] + array( 'translations' => array() );
	$shape                 = $typed;
	$shape['translations'] = new stdClass();
	$maps                  = ClassicMaps::capture( $typed, wp_json_encode( $shape ) );
	update_post_meta( $source, 'panels_data', wp_slash( $typed ) );
	$expect( $maps && ClassicMaps::store( $source, $typed, $maps ), 'Could not create a layout with an empty translation map.' );
	$engine->copy( $source, $target, $two, true );
	$engine->copy( $source, $independent, $three, true );
	$expect( ClassicMaps::read( $target, get_post_meta( $target, 'panels_data', true ) ) === $maps, 'An explicitly linked locale lost its JSON object types.' );
	$expect( ! metadata_exists( 'post', $independent, ClassicMaps::KEY ), 'An independent locale inherited type metadata.' );
	ClassicMaps::store( $source, $typed, array() );
	$engine->copy( $source, $target, $two, true );
	$expect( ! metadata_exists( 'post', $target, ClassicMaps::KEY ), 'The linked locale retained an obsolete type hint.' );
	$expect( ! in_array( 'panels_data', apply_filters( 'pll_copy_post_metas', $input, false ), true ), 'Legacy two-argument lookup included private layout fields.' );
	$sync[ $two ] = 'separate';
	wp_update_term( $term->term_id, 'post_translations', array( 'description' => maybe_serialize( $pages + array( 'sync' => $sync ) ) ) );
	update_object_term_cache( $source, 'page' );
	$expect( ! in_array( 'panels_data', apply_filters( 'pll_copy_post_metas', $input, true, $source, $target, $two ), true ), 'A changed language grouping was cached for too long.' );
	// Two locales can temporarily point to the same page during an import.
	// The order of entries must not decide which translation gets overwritten.
	$duplicate           = $pages;
	$duplicate[ $three ] = (string) $target;
	$sync[ $three ]      = $sync[ $one ];
	try {
		foreach ( array( $sync, array_reverse( $sync, true ) ) as $mapping ) {
			$details = $duplicate + array( 'sync' => $mapping );
			$result  = wp_update_term( $term->term_id, 'post_translations', array( 'description' => maybe_serialize( $details ) ) );
			$expect( ! is_wp_error( $result ), 'The ambiguous translation fixture could not be saved.' );
			clean_object_term_cache( $source, 'page' );
			$keys = apply_filters( 'pll_copy_post_metas', $input, true, $source, $target, $two );
			$expect( ! in_array( 'panels_data', $keys, true ), 'Duplicate translation IDs allowed one locale to overwrite another.' );
			$keys = apply_filters( 'pll_copy_post_metas', $input, true, $target, $source, $one );
			$expect( ! in_array( 'panels_data', $keys, true ), 'An ambiguous translation was used as a source.' );
		}
	} finally {
		wp_update_term( $term->term_id, 'post_translations', array( 'description' => maybe_serialize( $pages ) ) );
		clean_object_term_cache( $source, 'page' );
	}
	WP_CLI::success( "$checks Polylang checks passed with " . count( $languages ) . ' languages.' );
} finally {
	foreach ( array_merge( $drafts, $pages ) as $id ) {
		wp_delete_post( $id, true );
	}
}
