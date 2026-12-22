<?php
/** WPBakery source can occur in a Classic widget or beneath a Gutenberg Layout block. */
use SiteOrigin\Panels\Audience;
use SiteOrigin\Panels\Blocks;
use SiteOrigin\Panels\Conversion;
use SiteOrigin\Panels\Documents;
use SiteOrigin\Panels\Excerpts;
use SiteOrigin\Panels\Plugin;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\PortableBlocks;
use SiteOrigin\Panels\WidgetShortcode;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use a local WordPress site with disposable posts.' );
}
$checks = 0;
$expect = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$sample = array(
	'widget_class' => 'SiteOrigin_Widgets_ContactForm_Widget',
	'widget_data'  => array(
		'fields' => array( array( 'label' => 'Departure' ) ),
		'spam'   => array( 'recaptcha' => array( 'secret_key' => 'tide-private-example' ) ),
	),
);
$opaque = wp_json_encode( $sample );
$encode = static function ( $value ) {
	return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
};
$quoted = $encode(
	strtr(
		$encode( $opaque ),
		array(
			'[' => '&#91;',
			']' => '&#93;',
		)
	)
);
$tag    = '[siteorigin_widget_vc so_widget_data="' . $quoted . '"]';
$input  = "Before $tag After";
$check  = static function ( $value, $label ) use ( $expect ) {
	$expect( strpos( $value, 'Before' ) !== false && strpos( $value, 'After' ) !== false, "Missing neighboring words in $label." );
	$expect( strpos( $value, 'tide-private-example' ) === false && strpos( $value, 'so_widget_data' ) === false, "Saved widget fields in $label." );
};
$check( Portable::safe( $input ), 'saved HTML' );
foreach ( array(
	$input,
	'Before [siteorigin_widget_vc so_widget_data=' . "'" . $opaque . "'" . ' /] After',
	'Before &#91;siteorigin_widget_vc so_widget_data="' . $quoted . '"&#93; After',
	'Before &#x5B;siteorigin_widget_vc so_widget_data=&quot;' . $quoted . '&quot;&#x5D; After',
	"Before $tag Between [/siteorigin_widget_vc] After",
	'Before [siteorigin_widget_vc title="Harbour" so_widget_data="' . $quoted . '" /] After',
	"Before $tag $tag After",
) as $key => $source ) {
	$clean = WidgetShortcode::withoutSettings( $source );
	$check( $clean, "shortcode $key" );
	$expect( $clean === WidgetShortcode::withoutSettings( $clean ) && false === stripos( $clean, 'siteorigin_widget_vc' ), 'Keep the result stable.' );
	if ( false !== strpos( $source, 'Between' ) ) {
		$expect( false !== strpos( $clean, 'Between' ), 'Keep paired shortcode content.' );
	}
}
$brackets = array(
	'[' => '&#91;',
	']' => '&#93;',
);
foreach ( array( '&quot;Port&quot;: en français', 'A &quot; ]', 'مصدر [الاسم]', '空港 {山}', 'A ] closing mark', 'A } brace', '[siteorigin_widget_vc]', 'A &#093; and &quot;', 'A "quoted" \\ route', '[/siteorigin_widget_vc] inside' ) as $label ) {
	$fields                                      = $sample;
	$fields['widget_data']['fields'][0]['label'] = $label;
	$raw = wp_json_encode( $fields, JSON_UNESCAPED_SLASHES );
	foreach ( array( "'$raw'", '"' . $encode( $raw ) . '"', '"' . $encode( strtr( $encode( $raw ), $brackets ) ) . '"' ) as $param ) {
		$start = '[siteorigin_widget_vc so_widget_data=' . $param;
		foreach ( array(
			' /]'                            => '',
			']Inside[/siteorigin_widget_vc]' => 'Inside',
		) as $ending => $middle ) {
			$code = $start . $ending;
			foreach ( array( $code, esc_html( $code ), strtr( $code, $brackets ) ) as $form ) {
				$expect( "First{$middle}Second" === WidgetShortcode::withoutSettings( "First{$form}Second" ), 'A symbol in the form label changed the surrounding words.' );
			}
		}
	}
}
$broken = 'Before [siteorigin_widget_vc so_widget_data="tide-private-example';
$expect( trim( WidgetShortcode::withoutSettings( $broken ) ) === 'Before', 'Do not print incomplete settings.' );
foreach ( array( '', ' title="A ] label"', ' title="A [date] label"', ' title="A [siteorigin_widget_vc] label"', ' title="A &#93; label"' ) as $heading ) {
	foreach ( array( '"' . $encode( $opaque ) . '"', "'$opaque'", $encode( $opaque ), $opaque ) as $form ) {
		foreach ( array( '', ' extra="A ] label"', ' extra="A [date] label"' ) as $after ) {
			$code = "[siteorigin_widget_vc{$heading} so_widget_data={$form}{$after} /]";
			$expect( WidgetShortcode::withoutSettings( "Before{$code}After" ) === 'BeforeAfter', 'Keep brackets inside neighboring attributes.' );
		}
	}
}
$expect( ! Audience::contains( $input ), 'Widget fields alone are not a visibility rule.' );
$old = array(
	'instance' => array(
		'title' => '<em>Departure</em>[/siteorigin_widget]',
		'text'  => 'Ferry timetable',
		'spam'  => $sample['widget_data']['spam'],
	),
	'args'     => array( 'before_widget' => '<aside class="shore">' ),
);
foreach ( array(
	'<input type="hidden" value="' . esc_textarea( wp_json_encode( $old, JSON_UNESCAPED_SLASHES ) ) . '" />',
	WidgetShortcode::encode_data( $old ),
) as $field ) {
	foreach ( array( '', '[/siteorigin_widget]' ) as $closing ) {
		$earlier = '[siteorigin_widget class="WP_Widget_Text"]' . $field . $closing;
		foreach ( array( $earlier, esc_html( $earlier ), $encode( $earlier ), strtr( $earlier, $brackets ), strtr( esc_html( $earlier ), $brackets ) ) as $saved ) {
			$expect( WidgetShortcode::withoutSettings( "Before{$saved}After" ) === 'BeforeAfter', 'Hide the stored input even if a label includes a closing tag.' );
			$expect( Portable::safe( "Before{$saved}After" ) === 'BeforeAfter', 'A hidden field should not appear as readable text.' );
			$expect( WidgetShortcode::embedded( array( 'content' => $saved ) ), 'Detect an older copy before converting to static text.' );
			$expect( WidgetShortcode::withoutSettings( "&#91;siteorigin_widget&#93;Before{$saved}After" ) === '&#91;siteorigin_widget&#93;BeforeAfter', 'Retain a preceding encoded example.' );
		}
	}
}
foreach ( array(
	'[siteorigin_widget]',
	'[siteorigin_widget class="WP_Widget_Text"]Example[/siteorigin_widget]',
	'<input type="hidden" value="Some other form" />',
	'[siteorigin_widget_vc]',
	'[siteorigin_widget_vc other="test"]',
	'[siteorigin_widget_vc_info so_widget_data="example"]',
	'[custom so_widget_data="example"]',
	'An article about siteorigin_widget_vc and so_widget_data.',
) as $example ) {
	$expect( $example === WidgetShortcode::withoutSettings( $example ), 'Preserve unrelated text and examples without settings.' );
}
$doc = array(
	'grids'      => array( array( 'cells' => 1 ) ),
	'grid_cells' => array(
		array(
			'grid'   => 0,
			'weight' => 1,
		),
	),
	'widgets'    => array(),
);
foreach ( array(
	'WP_Widget_Text'                  => array( 'text' => $input ),
	'WP_Widget_Custom_HTML'           => array( 'content' => $input ),
	'WP_Widget_Block'                 => array( 'content' => '<!-- wp:paragraph --><p>' . $input . '</p><!-- /wp:paragraph -->' ),
	'SiteOrigin_Widget_Editor_Widget' => array( 'text' => $input ),
) as $kind => $values ) {
	$check( Portable::widget( $kind, $values ), $kind );
	$doc['widgets'][] = array(
		'panels_info' => array(
			'grid'  => 0,
			'cell'  => 0,
			'class' => $kind,
		),
	) + $values;
	$single           = array( 'widgets' => array( end( $doc['widgets'] ) ) ) + $doc;
	$expect( PortableBlocks::contains( $single ), "Do not replace the live $kind with a partial copy." );
}
$check( Portable::layout( $doc ), 'whole layout' );
$block = Blocks::block( $doc );
$check( $block['innerHTML'], 'Gutenberg saved HTML' );
$expect( $block['attrs']['panelsData']['widgets'][0]['text'] === $input, 'Leave the Site Editor source available to authorized editors.' );
$page = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'Boat schedule',
		'post_status' => 'draft',
	),
	true
);
$expect( $page && ! is_wp_error( $page ), 'Create the test page.' );
$prior   = $GLOBALS['post'] ?? null;
$handler = $GLOBALS['shortcode_tags']['siteorigin_widget_vc'] ?? null;
try {
	update_post_meta( $page, 'panels_data', wp_slash( $doc ) );
	remove_shortcode( 'siteorigin_widget_vc' );
	$check( apply_filters( 'the_content', $input ), 'a regular WordPress page without a provider' );
	foreach ( array( "'$opaque'", '"' . $encode( $opaque ) . '"' ) as $value ) {
		$unregistered = 'Before [siteorigin_widget_vc so_widget_data=' . $value . ' /] After';
		$check( apply_filters( 'the_content', $unregistered ), 'a regular page with typographic quotes and arrays' );
	}
	$check( apply_filters( 'get_the_excerpt', $input, get_post( $page ) ), 'a saved excerpt' );
	$check( Plugin::renderer()->render( $page, false, $doc ), 'direct rendering without Widgets Bundle' );
	$GLOBALS['post'] = get_post( $page );
	$check( apply_filters( 'the_content', '' ), 'a live layout without a provider' );
	$calls = 0;
	add_shortcode(
		'siteorigin_widget_vc',
		static function ( $args ) use ( &$calls ) {
			if ( ! empty( $args['so_widget_data'] ) ) {
				++$calls;
				return 'Boarding pass';
			}
			return '';
		}
	);
	$live = apply_filters( 'the_content', '' );
	$check( $live, 'a live layout with the provider reactivated' );
	$expect( $calls >= 3 && $calls === substr_count( $live, 'Boarding pass' ), 'Render Text, Custom HTML and Block widgets through the registered provider.' );
	$calls = 0;
	$check( Excerpts::forPost( '', get_post( $page ) ), 'automatic excerpt' );
	$plan = Conversion::describe( $page );
	$expect( ! is_wp_error( $plan ) && $plan['incomplete'], 'The conversion review must mention the live shortcode.' );
	$expect( isset( $plan['warnings']['legacy-shortcode'] ), 'Explain the missing live widget in the review.' );
	$before = Documents::read( $page );
	$expect( is_wp_error( Conversion::run( $page, 'portable', true ) ) && Documents::read( $page ) === $before, 'A partial static copy must not replace the original.' );
	$expect( Conversion::run( $page, 'refresh', true ) === $page, 'Refresh the generated copy without converting the source.' );
	$check( get_post_field( 'post_content', $page, 'raw' ), 'refreshed Classic copy' );
	$expect( Documents::read( $page )['layout'] === $doc, 'Preserve the stored fields exactly.' );
	$expect( ! $calls, 'Creating an excerpt, reviewing or refreshing a copy must never run the live shortcode.' );
} finally {
	$GLOBALS['post'] = $prior;
	remove_shortcode( 'siteorigin_widget_vc' );
	if ( $handler ) {
		add_shortcode( 'siteorigin_widget_vc', $handler );
	}
	wp_delete_post( $page, true );
}
WP_CLI::success( "$checks widget shortcode checks passed." );
