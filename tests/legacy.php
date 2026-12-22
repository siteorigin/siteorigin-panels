<?php
/** Run with wp eval-file tests/legacy.php --user=<administrator>. */

use SiteOrigin\Panels\Editor;
use SiteOrigin\Panels\Admin;
use SiteOrigin\Panels\Historic;
use SiteOrigin\Panels\Html;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\WidgetShortcode;
use SiteOrigin\Panels\Widgets;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use an administrator and a local disposable site.' );
}

$checks = 0;
$expect = static function ( $ok, $message ) use ( &$checks ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};

$button   = array(
	'button_text'       => 'Visit the park',
	'button_url'        => '/walks/',
	'button_new_window' => true,
);
$spec     = array(
	'animated-image' => array(
		'image'     => '/plover.jpg',
		'animation' => 'slide-left',
	),
	'button'         => array(
		'text'         => 'Book a day',
		'url'          => '/book/',
		'new_window'   => true,
		'origin_style' => 'simple:blue',
	),
	'call-to-action' => $button + array(
		'title'    => 'Day walks',
		'subtitle' => 'Near the city',
	),
	'price-box'      => $button + array(
		'title'       => 'Family',
		'information' => 'A day out',
		'price'       => '$45',
		'features'    => "Two adults\nTwo children",
	),
	'list'           => array(
		'title' => 'Birds',
		'text'  => "Heron\nPlover",
	),
	'testimonial'    => array(
		'name'     => 'Jo',
		'location' => 'Cape Town',
		'text'     => 'Superb',
		'url'      => '/about/',
	),
	'gallery'        => array(
		'ids'     => '1000001,1000002',
		'columns' => 2,
	),
	'image'          => array(
		'src'  => '/reef.jpg',
		'href' => '/reef/',
	),
	'embedded-video' => array( 'video' => 'https://media.example.test/walks' ),
	'video'          => array(
		'url'    => 'https://media.example.test/walk.mp4',
		'poster' => '/poster.jpg',
	),
);
$expected = array(
	'animated-image' => '/plover.jpg',
	'button'         => 'Book a day',
	'call-to-action' => 'Visit the park',
	'price-box'      => 'Two children',
	'list'           => 'Plover',
	'testimonial'    => 'Superb',
	'image'          => '/reef.jpg',
	'embedded-video' => 'media.example.test',
	'video'          => 'walk.mp4',
);

$expect( shortcode_exists( 'siteorigin_widget' ), 'Shortcode registration' );
$expect( shortcode_exists( 'self_video' ) && siteorigin_panels_video_shortcode( array() ) === '', 'Legacy video shortcode handler.' );
$movie = do_shortcode( '[self_video src="https://media.example.test/footage.mp4" url="https://media.example.test/other.mp4" poster="https://media.example.test/still.jpg" autoplay="false"]' );
$expect( strpos( $movie, 'footage.mp4' ) !== false && strpos( $movie, 'still.jpg' ) !== false && strpos( $movie, 'other.mp4' ) === false, 'Shortcode src takes precedence and its poster is preserved.' );
$expect( ! preg_match( '/\bautoplay(?:[ =]|>)/', $movie ), 'String false does not enable playback.' );
$gallery = Widgets::form( 'SiteOrigin_Panels_Widgets_Gallery', array() )['html'];
$expect( preg_match( '/name="[^"]+\[columns\]"[^>]*value="3"/', $gallery ) && preg_match( '/\[size\]"[^>]*>\s*<option value="" selected/', $gallery ), 'Gallery defaults are three columns and the WordPress default image size.' );
$types = static function () {
	return array( 'masonry' => 'Photo wall' );
};
$kind  = static function () {
	return 'masonry';
};
$size  = static function () {
	return 'large';
};
add_filter( 'siteorigin_panels_gallery_types', $types );
add_filter( 'siteorigin_panels_gallery_default_type', $kind );
add_filter( 'siteorigin_panels_gallery_default_size', $size );
add_image_size( 'coastal-thumbnail', 680, 540, true );
try {
	$new = Widgets::form( 'SiteOrigin_Panels_Widgets_Gallery', array() )['html'];
	$expect( strpos( $new, 'value="coastal-thumbnail"' ) !== false, 'Sizes registered after the widget are available to existing editors.' );
	$expect( strpos( $new, 'value="masonry" selected' ) !== false && strpos( $new, 'Photo wall' ) !== false && strpos( $new, 'value="large" selected' ) !== false, 'Gallery extensions can set the initial type and size.' );
	$existing = Widgets::form(
		'SiteOrigin_Panels_Widgets_Gallery',
		array(
			'size' => 'medium',
			'type' => 'custom-wall',
		)
	)['html'];
	$expect( strpos( $existing, 'value="custom-wall" selected' ) !== false && strpos( $existing, 'value="medium" selected' ) !== false, 'Existing choices take priority over defaults.' );
} finally {
	remove_filter( 'siteorigin_panels_gallery_types', $types );
	remove_filter( 'siteorigin_panels_gallery_default_type', $kind );
	remove_filter( 'siteorigin_panels_gallery_default_size', $size );
	remove_image_size( 'coastal-thumbnail' );
}
$widget  = Widgets::registered( 'SiteOrigin_Panels_Widgets_Gallery' );
$retired = array( 'size' => 'coastal-thumbnail' );
$expect( $widget->update( $retired, array() )['size'] === 'coastal-thumbnail', 'A theme change does not discard a saved image size.' );
$form = Widgets::form( get_class( $widget ), $retired )['html'];
$expect( strpos( $form, 'value="coastal-thumbnail" selected' ) !== false, 'The previous size survives reopening the form.' );
$historic  = array(
	'widgets' => array(
		array(
			'panels_info' => array(
				'class' => 'SiteOrigin_Panels_Widgets_Gallery',
				'grid'  => 3,
				'cell'  => 0,
			),
			'ids'         => '18,7,13',
			'columns'     => 2,
			'vendor'      => 'saved',
		),
		array(
			'panels_info' => array(
				'class' => 'SiteOrigin_Panels_Widgets_Image',
				'grid'  => 3,
				'cell'  => 1,
			),
			'src'         => '/reef.jpg',
			'href'        => '/photo/',
		),
		array(
			'panels_info' => array( 'class' => 'WP_Widget_Text' ),
			'text'        => 'Leave me alone',
		),
	),
);
$converted = siteorigin_panels_legacy_widget_migration( $historic );
$first     = $converted['widgets'][0];
$expect( $first['panels_info']['class'] === 'SiteOrigin_Widget_Editor_Widget' && $first['panels_info']['grid'] === 3 && $first['vendor'] === 'saved' && $first['text'] === '[gallery ids="18,7,13" columns="2"]', 'Explicit gallery conversion preserves placement, options and extension values.' );
$expect( strpos( $converted['widgets'][1]['text'], 'href="/photo/"' ) !== false && strpos( $converted['widgets'][1]['text'], '/reef.jpg' ) !== false, 'Explicit image conversion keeps source and destination.' );
$expect( $converted['widgets'][2] === $historic['widgets'][2] && siteorigin_panels_legacy_widget_migration( $converted ) === $converted && ! has_filter( 'siteorigin_panels_data', 'siteorigin_panels_legacy_widget_migration' ), 'Migration is explicit and repeatable.' );
foreach ( Historic::WIDGETS as $class => $slug ) {
	$widget = Widgets::registered( $class );
	$expect( $widget instanceof WP_Widget, "Resolve $slug for old content" );
	$values = $widget->update( $spec[ $slug ], array() );
	$form   = Widgets::form( $class, $values );
	$expect( strpos( $form['html'], $form['prefix'] . '[' ) !== false, "Legacy widget form for $slug" );
	$preview = Html::capture(
		static function () use ( $widget, $values ) {
			$widget->widget(
				array(
					'before_widget' => '<aside>',
					'after_widget'  => '</aside>',
				),
				$values
			);
		}
	);
	if ( isset( $expected[ $slug ] ) ) {
		$expect( strpos( $preview, $expected[ $slug ] ) !== false, "Widget display for $slug" );
		$portable = Portable::widget( $class, $values );
		if ( $slug !== 'video' ) {
			$expect( strpos( $portable, $expected[ $slug ] ) !== false, "Fallback content for $slug" );
		} else {
			$expect( strpos( $portable, '/walk.mp4' ) !== false, 'Video fallback link' );
		}
	}
}
$raw     = array(
	'instance' => array(
		'title'  => 'Abalone & shells',
		'text'   => 'Açaí 海辺 “coast”',
		'filter' => true,
	),
	'args'     => array( 'before_title' => '<h3>' ),
);
$encoded = WidgetShortcode::encode_data( $raw );
$expect( WidgetShortcode::decode_data( $encoded ) === $raw, 'Unicode and entities in a saved hidden field' );
$expect( WidgetShortcode::decode_data( 'Incomplete export' ) === array(), 'Malformed hidden field is ignored' );
$shortcode = WidgetShortcode::get_shortcode( Widgets::registered( 'WP_Widget_Text' ), $raw['args'], $raw['instance'] );
$expect( strpos( do_shortcode( $shortcode ), '海辺' ) !== false, 'Simple historic text shortcode renders' );
$expect( do_shortcode( '[siteorigin_widget class="Removed"][/siteorigin_widget]' ) === '', 'No placeholder markup for malformed shortcodes' );
$button_widget = Widgets::registered( 'SiteOrigin_Panels_Widget_Button' );
$expect( $button_widget->id_base === 'origin_button', 'Saved button sidebar identifier' );
$expect( Widgets::registered( 'SiteOrigin_Panels_Widgets_EmbeddedVideo' )->id_base === 'siteorigin-panels-embedded-video', 'Embedded video identifier' );

$factory = $GLOBALS['wp_widget_factory'];
$prior   = $factory->widgets;
try {
	$one              = new WP_Widget_Text();
	$two              = new WP_Widget_Text();
	$factory->widgets = array(
		'TextOne' => $one,
		'TextTwo' => $two,
	);
	$all              = Editor::widgets();
	$expect( isset( $all['TextOne'], $all['TextTwo'] ), 'Two third-party widgets sharing one class' );
	$one->widget_options['panels_title']                  = 'options.heading';
	$one->widget_options['panels_title_check_sub_fields'] = true;
	$rename = static function ( $catalog ) use ( $expect ) {
		$expect( $catalog['TextOne']['installed'] && $catalog['TextOne']['title'] === $catalog['TextOne']['name'], 'Legacy widget list filter receives installed and title' );
		$catalog['TextOne']['title'] = 'Zulu';
		$catalog['TextTwo']['name']  = 'Alpha';
		$catalog['Uninstalled']      = array(
			'title'     => 'Recommended',
			'installed' => false,
		);
		return $catalog;
	};
	add_filter( 'siteorigin_panels_widgets', $rename, 90 );
	try {
		$catalog = Editor::widgets();
		$expect( $catalog['TextOne']['name'] === 'Zulu' && $catalog['TextTwo']['title'] === 'Alpha' && ! $catalog['Uninstalled']['installed'], 'Names and recommendation states stay consistent' );
		$expect( $catalog['TextOne']['panels_title'] === 'options.heading' && $catalog['TextOne']['panels_title_check_sub_fields'], 'Nested title declarations reach the editor' );
		$expect( array_keys( array_intersect_key( $catalog, $factory->widgets ) ) === array( 'TextTwo', 'TextOne' ), 'Renamed catalog entries sorted' );
	} finally {
		remove_filter( 'siteorigin_panels_widgets', $rename, 90 );
	}
	$keys = array( spl_object_hash( $one ), spl_object_hash( $two ), 'Plugin_' . spl_object_hash( $one ) . '_Widget' );
	if ( function_exists( 'spl_object_id' ) ) {
		$objectId = spl_object_id( $one ); // phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.spl_object_idFound -- Guarded above for PHP 7.0 and 7.1.
		$keys[]   = $objectId;
		$keys[]   = 'spl_object_id:' . $objectId;
	}
	foreach ( $keys as $key ) {
		$factory->widgets = array( $key => $one );
		$expect( isset( Editor::widgets()['WP_Widget_Text'] ), 'Object-based registry key resolution' );
	}
	$expect( Widgets::catalogKey( 'spl_object_id:custom', $one ) === 'spl_object_id:custom', 'Unrelated factory alias retained' );
	$short = str_repeat( 'a', 31 );
	$expect( Widgets::catalogKey( $short, $one ) === $short, 'Short named aliases stay intact.' );
	// Mix automatic keys and ordinary aliases for objects of the same class.
	// Rotating the registration order also changes which duplicate survives.
	$kinds = array( 'hash', 'prefixed', 'named', 'numeric', 'short', 'upper', 'similar', 'class' );
	if ( function_exists( 'spl_object_id' ) ) {
		$kinds = array_merge( $kinds, array( 'object', 'object-prefix', 'other-object', 'other-prefix' ) );
	}
	for ( $step = 0; $step < 24; ++$step ) {
		$factory->widgets = array();
		$expected         = array();
		$first            = array_shift( $kinds );
		$kinds[]          = $first;
		foreach ( $kinds as $kind ) {
			$item       = clone $one;
			$item->name = 'Catalogue ' . $step . ' ' . $kind;
			$token      = str_pad( dechex( $step + 1000 ), 32, 'd', STR_PAD_LEFT );
			$aliases    = array(
				'hash'     => $token,
				'prefixed' => 'legacy/' . spl_object_hash( $item ),
				'named'    => 'Seaside_' . $step,
				'numeric'  => 900000 + $step,
				'short'    => substr( $token, 1 ),
				'upper'    => strtoupper( $token ),
				'similar'  => 'spl_object_id:form_' . $step,
				'class'    => get_class( $item ),
			);
			if ( function_exists( 'spl_object_id' ) ) {
				$objectId                 = spl_object_id( $item ); // phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.spl_object_idFound -- Guarded for PHP 7.0 and 7.1.
				$otherId                  = spl_object_id( $two ); // phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.spl_object_idFound -- Guarded for PHP 7.0 and 7.1.
				$aliases['object']        = $objectId;
				$aliases['object-prefix'] = 'spl_object_id:' . $objectId;
				$aliases['other-object']  = $otherId;
				$aliases['other-prefix']  = 'spl_object_id:' . $otherId;
			}
			$key                      = $aliases[ $kind ];
			$automatic                = in_array( $kind, array( 'hash', 'prefixed', 'object', 'object-prefix' ), true );
			$name                     = $automatic ? get_class( $item ) : $key;
			$factory->widgets[ $key ] = $item;
			$expected[ $name ]        = $item->name;
		}
		$entries = Admin::single()->get_widgets();
		foreach ( $expected as $name => $caption ) {
			$expect( isset( $entries[ $name ] ) && $entries[ $name ]['class'] === $name && $entries[ $name ]['title'] === $caption, "Generated factory $step changed the name or type of $name." );
		}
	}
	$descriptor       = (object) array(
		'name'           => 'A catalog entry',
		'widget_options' => array( 'panels_title' => 'caption' ),
	);
	$factory->widgets = array( 'Descriptor' => $descriptor );
	$legacy           = Admin::single()->get_widgets();
	$expect( isset( $legacy['Descriptor'] ) && $legacy['Descriptor']['title'] === 'A catalog entry' && $legacy['Descriptor']['panels_title'] === 'caption', 'The PHP widget catalog keeps descriptors.' );
	$expect( ! isset( Editor::widgets()['Descriptor'] ) && ! Widgets::registered( 'Descriptor' ), 'A descriptor cannot be rendered or offered as a live widget.' );
} finally {
	$factory->widgets = $prior;
}
WP_CLI::success( "$checks legacy widget checks passed." );
