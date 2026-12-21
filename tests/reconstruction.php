<?php
/** Recover a legacy HTML-only mirror and leave its source byte-for-byte intact. */
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\MirrorImport;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\PostContentFilters;
use SiteOrigin\Panels\Routes;
use SiteOrigin\Panels\WidgetShortcode;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local administrator test account.' );
}
if ( ! class_exists( 'DOMDocument' ) ) {
	WP_CLI::warning( 'Reconstruction requires the optional PHP DOM module.' );
	return;
}
$checks    = 0;
$expect    = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$region    = static function ( $class, $html, $data = '' ) {
	return '<div class="' . $class . '" ' . $data . '>' . $html . '</div>';
};
$inner     = $region( 'so-panel widget widget_text', '<h3 class="widget-title">Winter</h3><div class="textwidget">الساحل • 東京</div>' );
$column    = $region( 'panel-grid-cell', $inner, 'data-weight="1"' );
$nested    = $region( 'panel-layout', $region( 'panel-grid', $column ) );
$nest      = $region( 'so-panel', $nested, 'data-index="1"' );
$left      = $region( 'panel-grid-cell', $region( 'panel-cell-style', $nest ), 'data-weight="0.35"' );
$link      = '<a href="#snow">Find snow</a>';
$damaged   = '{"instance":{"title":"Alpine","content":"' . $link . '"},"args":{"before_widget":"<div class="widget">"}}';
$hidden    = '<input type="hidden" value="' . esc_textarea( $damaged ) . '">';
$shortcode = '[siteorigin_widget class="WP_Widget_Custom_HTML"]' . $hidden . '[/siteorigin_widget]';
$direct    = $region( 'so-panel', $region( 'panel-widget-style', $shortcode ), 'data-label="Summit" data-index="0"' );
$right     = $region( 'panel-grid-cell', $direct, 'data-weight="0.65"' );
$row       = $region( 'panel-grid', $region( 'panel-row-style', $left . $right ), 'data-ratio="1.5" data-ratio-direction="left" data-label="Hike" data-color-label="3" data-style="{&quot;padding&quot;:&quot;8px&quot;}"' );
$source    = $region( 'panel-layout', $row ) . '<style class="panels-style">.old{display:block}</style>';
$read      = MirrorImport::read( $source );
$doc       = $read['panelsData'];
$expect( count( $doc['grids'] ) === 1 && count( $doc['grid_cells'] ) === 2 && count( $doc['widgets'] ) === 2, 'Nested rows escaped the layout.' );
$expect( $doc['grids'][0]['color_label'] === 3 && $doc['grids'][0]['ratio'] === 1.5 && $doc['grids'][0]['label'] === 'Hike' && $doc['grids'][0]['style']['padding'] === '8px', 'Row metadata was lost.' );
$expect( $doc['grid_cells'][0]['weight'] === 0.35 && $doc['grid_cells'][1]['weight'] === 0.65, 'Column sizes changed.' );
$expect( $doc['widgets'][0]['panels_info']['cell'] === 1 && $doc['widgets'][0]['panels_info']['label'] === 'Summit' && $doc['widgets'][0]['content'] === $link, 'DOM order overwrote indices or damaged a link.' );
$expect( $doc['widgets'][1]['panels_data']['widgets'][0]['text'] === 'الساحل • 東京', 'Nested Unicode text changed.' );
$expect( ! empty( $read['warnings'] ), 'A repaired wrapper needs an explicit warning.' );
$expect( WidgetShortcode::decode_data( $hidden, 'WP_Widget_Custom_HTML' )['instance']['content'] === $link, 'Shortcode and mirror recovery disagree.' );
$expect( WidgetShortcode::decode_data( $hidden, 'wp_widget_custom_html' )['instance']['content'] === $link, 'Recovery depended on the spelling of the widget class.' );
$encoded = WidgetShortcode::encode_data( array( 'instance' => array( 'text' => 'A "quoted" word & a backslash \ in a path.' ) ) );
$expect( WidgetShortcode::decode_data( $encoded )['instance']['text'] === 'A "quoted" word & a backslash \ in a path.', 'Intact data was treated as damaged.' );
foreach ( array( 'Plain text', '<p>Keep</p>' . $source, $source . $source, '<!-- wp:html -->' . $source . '<!-- /wp:html -->', str_replace( $hidden, '', $source ), str_replace( 'data-weight="1"', 'data-weight="bad"', $source ) ) as $unsupported ) {
	$expect( MirrorImport::read( $unsupported )['panelsData'] === null, 'An incomplete or mixed document should stay together.' );
}
$static = MirrorImport::read( Portable::layout( $doc ) );
$expect( $static['warnings'] && count( $static['panelsData']['widgets'] ) === 2 && $static['panelsData']['grid_cells'][0]['weight'] === 0.35, 'Static HTML was incorrectly promoted to an original live widget.' );
$base = array( 'class' => 'test' );
$meta = array(
	'label' => 'A test',
	'ratio' => 1.2,
);
PostContentFilters::add_filters( true );
try {
	PostContentFilters::add_filters();
	PostContentFilters::remove_filters();
	$annotated = apply_filters( 'siteorigin_panels_row_attributes', $base, $meta );
	$expect( $annotated['data-label'] === 'A test' && $annotated['data-ratio'] === 1.2, 'Nested filter removal ended the outer capture.' );
	$literal    = 'Dunes &quot;Tide&quot; &#38; &amp; Café → "東京"';
	$special    = array(
		'label' => $literal,
		'style' => array(
			'font' => $literal,
			'url'  => 'https://example.org/?a=1&b=2',
		),
	);
	$attributes = PostContentFilters::row_attributes( array( 'class' => 'panel-grid' ), $special );
	$markup     = $region( 'panel-layout', Html::div( $attributes ) . $column . '</div>' );
	$reloaded   = MirrorImport::read( $markup )['panelsData']['grids'][0] ?? array();
	$expect( ( $reloaded['style'] ?? null ) === $special['style'], 'HTML entities in a stored style must remain valid JSON after the HTML parser runs.' );
	$expect( $reloaded['label'] === $literal, 'A literal named entity was decoded inside the stored label.' );
	$mount = Html::capture(
		static function () use ( $special ) {
			Editor::mount( 'child', $special, 'data-so-nested', $special );
		}
	);
	$tree  = new DOMDocument();
	$tree->loadHTML( '<?xml encoding="UTF-8" ?>' . $mount, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
	$settings = $tree->getElementsByTagName( 'div' )->item( 0 )->getAttribute( 'data-builder-supports' );
	$input    = $tree->getElementsByTagName( 'textarea' )->item( 0 )->textContent;
	$expect( json_decode( $settings, true ) === $special && json_decode( $input, true ) === $special, 'Layout fields must retain literal entities in text and in child settings.' );
} finally {
	PostContentFilters::remove_filters( true );
}
$expect( ! isset( apply_filters( 'siteorigin_panels_row_attributes', $base, $meta )['data-label'] ), 'Mirror filters leaked to public output.' );
$id    = wp_insert_post(
	wp_slash(
		array(
			'post_type'    => 'page',
			'post_title'   => 'Mirror',
			'post_content' => $source,
		)
	)
);
$user  = get_current_user_id();
$draft = 0;
try {
	$plan = Conversion::describe( $id );
	$expect( isset( $plan['choices']['reconstruct'] ) && $plan['layout']['widgets'][0]['content'] === $source, 'The default conversion did not retain the complete original.' );
	$expect( is_wp_error( Conversion::run( $id, 'reconstruct', true ) ), 'A best-effort import overwrote the original.' );
	$draft = Conversion::run( $id, 'reconstruct', false, $plan['token'] );
	$expect( is_int( $draft ) && $draft !== $id && get_post_status( $draft ) === 'draft', 'No recovery draft was created.' );
	$stored = get_post_meta( $draft, 'panels_data', true );
	$expect( $stored['widgets'][0]['content'] === $link && count( $stored['widgets'] ) === 2 && $stored['grids'][0]['label'] === 'Hike', 'Recovery draft lost content.' );
	$req           = new WP_REST_Request( 'POST', '/' . Routes::API . '/reconstruct' );
	$req['postId'] = $id;
	$req['html']   = $source;
	$response      = rest_do_request( $req );
	$expect( $response->get_status() === 200 && $response->get_data() === $read, 'The editor received a different layout from the CLI.' );
	$req['html'] = array();
	$expect( rest_do_request( $req )->get_status() === 400, 'Invalid content type accepted.' );
	wp_set_current_user( 0 );
	$expect( rest_do_request( $req )->get_status() === 401, 'An editor-only preview should require authorization.' );
	$expect( get_post_field( 'post_content', $id, 'raw' ) === $source && ! get_post_meta( $id, 'panels_data', true ), 'The source document changed.' );
	WP_CLI::success( "$checks HTML recovery checks passed." );
} finally {
	wp_set_current_user( $user );
	if ( is_int( $draft ) && $draft ) {
		wp_delete_post( $draft, true );
	}
	wp_delete_post( $id, true );
}
