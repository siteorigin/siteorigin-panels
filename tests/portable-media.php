<?php
/** Readable content is also used in themes with no media-width defaults. */
use SiteOrigin\Panels\MirrorImport;
use SiteOrigin\Panels\MissingWidget;
use SiteOrigin\Panels\Portable;
use SiteOrigin\Panels\PortableMedia;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Use an administrator on a local WordPress site.' );
}
$checks = 0;
$expect = static function ( $pass, $description ) use ( &$checks ) {
	if ( ! $pass ) {
		throw new RuntimeException( $description );
	}
	++$checks;
};
// A theme may produce the fallback in a shortcode, then filter the full page.
$calls = 0;
$expect( ! shortcode_exists( 'sop_tide_note' ) && ! shortcode_exists( 'sop_tide_copy' ), 'The shortcode fixture names are already registered.' );
add_shortcode(
	'sop_tide_note',
	static function () use ( &$calls ) {
		++$calls;
		return 'Live note';
	}
);
$content = '';
add_shortcode(
	'sop_tide_copy',
	static function () use ( &$content ) {
		return $content;
	}
);
try {
	$literal = 'Write [sop_tide_note] in your example.';
	$entity  = 'Write &#91;sop_tide_note&#93; in your example.';
	foreach ( array(
		Portable::safe( '<p>' . $literal . '</p>' ),
		Portable::safe( '<p>' . $entity . '</p>' ),
		Portable::safe( '<p>Write &#091;sop_tide_note&#093; in your example.</p>' ),
		Portable::safe( '<p title="[sop_tide_note]">' . $literal . '</p>' ),
		Portable::widget( 'WP_Widget_Text', array( 'text' => $literal ) ),
		Portable::widget( 'SiteOrigin_Widget_Editor_Widget', array( 'text' => $literal ) ),
	) as $content ) {
		$expect( $content !== '' && $content === Portable::safe( $content ), 'Repeated cleaning changed shortcode examples.' );
		$expect( $content === unescape_invalid_shortcodes( $content ), 'Fallback text used core’s temporary placeholder.' );
		$filtered = wp_kses_post( $content );
		$expect( $filtered === unescape_invalid_shortcodes( $filtered ), 'A later KSES pass turned the brackets back into placeholders.' );
		$before = $calls;
		$first  = do_shortcode( '[sop_tide_copy]' );
		$twice  = do_shortcode( $first . ' [sop_tide_note]' );
		$expect( $calls === $before + 1 && substr_count( $twice, 'Live note' ) === 1, 'The example was executed or its active neighbor was lost.' );
		$expect( strpos( html_entity_decode( wp_strip_all_tags( $twice ), ENT_QUOTES, 'UTF-8' ), $literal ) !== false, 'The reader did not see the exact shortcode example.' );
	}
} finally {
	remove_shortcode( 'sop_tide_copy' );
	remove_shortcode( 'sop_tide_note' );
}
$input = '<figure><img width="1024" height="683" alt="Cape &amp; bay" src="/photo.jpg" /></figure>';
$media = Portable::safe( $input );
$expect( false !== strpos( $media, 'max-width:100%;height:auto' ), 'The attachment must fit a narrow column.' );
$expect( false !== strpos( $media, 'alt="Cape &amp; bay"' ) && false !== strpos( $media, 'width="1024"' ) && false !== strpos( $media, 'height="683"' ), 'Retain intrinsic size and description.' );
$expect( Portable::safe( $media ) === $media, 'A second pass changed the portable image.' );
$tag = Portable::safe( "<img style='border-color:#336699;max-width:75%' src='/img' />" );
$expect( 1 === substr_count( $tag, 'style=' ) && 1 === substr_count( $tag, 'max-width:' ) && false !== strpos( $tag, 'max-width:75%' ) && false !== strpos( $tag, 'border-color:' ), 'Keep author styling in one attribute.' );
$text = Portable::safe( '<p>Use &lt;img src="/file.jpg"&gt; here.</p>' );
$expect( false === strpos( $text, 'max-width' ), 'Encoded markup is plain text.' );
$sound = Portable::safe( '<audio controls src="/wildlife.mp3"></audio>' );
$expect( false !== strpos( $sound, 'max-width:100%' ) && false === strpos( $sound, 'height:' ), 'Fit audio while leaving player height alone.' );
$film = Portable::safe( '<video height="400" width="800" controls><source src="/scenery.mp4"></video>' );
$expect( false !== strpos( $film, 'max-width:100%;height:auto' ) && false !== strpos( $film, '/scenery.mp4' ), 'Scale portable video.' );
$local = Portable::safe( '<video><source src="/first.mp4"><source src="/second.webm"></video>' );
$expect( false !== strpos( $local, '/first.mp4' ) && Portable::safe( $local ) === $local, 'Preserve a video with no attributes or direct URL.' );
$sound = Portable::safe( '<audio src="/original.mp3"><source src="/second.ogg"></audio>' );
$expect( false !== strpos( $sound, '/original.mp3' ), 'A nested source replaced the supplied player URL.' );
$closed = Portable::safe( '<video></video><audio><source src="/sound.mp3"></audio>' );
$expect( false === strpos( strstr( $closed, '</video>', true ), '/sound.mp3' ), 'An earlier player acquired a sibling URL.' );

// The Hero editor stores the button group separately from its position in the text.
$heroClass = 'SiteOrigin_Widget_Hero_Widget';
$frame     = array(
	'content'    => '<p class="lead">Join [buttons] by Friday.</p>',
	'buttons'    => array(
		array(
			'button' => array(
				'text' => 'Save $10',
				'url'  => '#contact',
			),
		),
		array(
			'widget' => array(
				'text' => 'See details',
				'url'  => '[sop_inactive_destination]',
			),
		),
	),
	'background' => array(
		'image'          => '0',
		'image_fallback' => '/beach.jpg',
		'url'            => '/visit/',
		'alt'            => 'The bay',
	),
);
$readFrame = static function ( array $values ) use ( $heroClass ) {
	return Portable::safe( MissingWidget::body( $heroClass, array( 'frames' => array( $values ) ), 0 ) );
};
$action    = '<a href="#contact">Save $10</a> See details';
$hero      = $readFrame( $frame );
$expect( strpos( $hero, '<p class="lead">Join ' . $action . ' by Friday.</p>' ) !== false && substr_count( $hero, 'Save $10' ) === 1, 'Keep Hero links at the authored position, including a literal price.' );
$expect( strpos( $hero, 'src="/beach.jpg"' ) !== false && strpos( $hero, 'alt="The bay"' ) !== false && strpos( $hero, 'href="/visit/"' ) !== false, 'A public Hero image and its link disappeared with the widget provider.' );
$expect( false === strpos( $hero, 'sop_inactive_destination' ) && false === strpos( $hero, 'buttons' ), 'A Hero left its button token or an unresolved target in the copy.' );
$expect( false === strpos( $readFrame( array( 'content' => 'Coming soon' ) + $frame ), 'Save $10' ), 'Never append buttons from a previous design.' );
$example = '<code>[buttons]</code><a href="#here">[buttons]</a><span title="[buttons]">Example</span>';
$expect(
	$readFrame(
		array(
			'content' => $example,
			'buttons' => $frame['buttons'],
		)
	) === Portable::safe( $example ),
	'A sample, link or attribute was mistaken for a button position.'
);
$expect(
	substr_count(
		$readFrame(
			array(
				'content' => "[buttons]\n\n[buttons]",
				'autop'   => true,
			) + $frame
		),
		'<p>' . $action . '</p>'
	) === 2,
	'Keep separate plain-text button lines.'
);
$expect( $readFrame( array( 'content' => 'Before [buttons]after' ) ) === 'Before after', 'An empty button group still left a token.' );
$expect( strpos( $readFrame( array( 'background_image_fallback' => '/previous.jpg' ) ), '/previous.jpg' ) !== false, 'Read the first-generation flat background fields.' );
$expect(
	false === strpos(
		$readFrame(
			array(
				'background_image_fallback' => '/previous.jpg',
				'background'                => array(),
			)
		),
		'/previous.jpg'
	),
	'Do not restore a replaced background.'
);
if ( ! function_exists( 'siteorigin_widgets_render_fallback' ) ) {
	$expect( $hero === Portable::widget( $heroClass, array( 'frames' => array( $frame ) ) ), 'A missing Hero must share the same public representation throughout Page Builder.' );
}

$formClass   = 'SiteOrigin_Widgets_ContactForm_Widget';
$form        = array(
	'title'    => 'Guide inquiries',
	'settings' => array( 'to' => 'delivery-only@example.test' ),
	'fields'   => array(
		array(
			'type'  => 'hidden',
			'value' => 'private-default',
		),
	),
);
$unavailable = '<p>The contact form is currently unavailable.</p>';
$formTitle   = '<h3>Guide inquiries</h3>';
foreach ( array( array(), array( 'display_title' => false ), array( 'display_title' => 'false' ), array( 'display_title' => '1' ) ) as $visibility ) {
	$values   = $visibility + $form;
	$expected = ( '1' === ( $visibility['display_title'] ?? '' ) ? $formTitle : '' ) . $unavailable;
	$expect( MissingWidget::body( $formClass, $values, 0, $formTitle ) === $expected, 'Keep the unavailable message and only the opted-in contact title.' );
	if ( ! function_exists( 'siteorigin_widgets_render_fallback' ) ) {
		$expect( Portable::widget( $formClass, $values ) === $expected, 'Without the provider, display no inputs, defaults or delivery settings.' );
	}
}

$quoteClass = 'SiteOrigin_Widgets_Testimonials_Widget';
$person     = array(
	'name'           => 'Ren & Sam',
	'location'       => 'Cape Town',
	'image'          => 0,
	'image_fallback' => '/portrait.jpg',
	'url'            => '/visitors/',
	'link_image'     => '1',
	'link_name'      => 'false',
	'text'           => 'We saw <em>whales</em>.',
);
$quote      = static function ( array $entry ) use ( $quoteClass ) {
	return Portable::safe( MissingWidget::body( $quoteClass, array( 'testimonials' => array( $entry ) ), 0 ) );
};
$credit     = $quote( $person );
$expect( strpos( $credit, 'src="/portrait.jpg"' ) !== false && strpos( $credit, 'alt="Ren &amp; Sam"' ) !== false, 'Display the public testimonial portrait with an accessible name.' );
$expect( strpos( $credit, 'href="/visitors/"><img' ) !== false && strpos( $credit, 'href="/visitors/">Cape Town</a>' ) !== false && strpos( $credit, '>Ren &amp; Sam</a>' ) === false, 'Honor separate name and portrait settings and retain the location.' );
$expect( false !== strpos( $credit, 'We saw <em>whales</em>.' ), 'Keep the authored testimonial.' );
$reversed = $quote(
	array(
		'link_image' => false,
		'link_name'  => true,
		'new_window' => true,
	) + $person
);
$expect( strpos( $reversed, '>Ren &amp; Sam</a>' ) !== false && strpos( $reversed, '><img' ) === false && substr_count( $reversed, 'noopener' ) === 2, 'Only requested new-window links should be present.' );
$expect(
	false !== strpos(
		$quote(
			array(
				'name' => 'Mia',
				'link' => '#bay',
			)
		),
		'<a href="#bay">Mia</a>'
	),
	'Retain an older link field.'
);

$headlineClass = 'SiteOrigin_Widget_Headline_Widget';
$heading       = array(
	'headline'     => array(
		'text'            => '<b>OUR</b> services',
		'tag'             => 'h4',
		'destination_url' => '#services',
	),
	'sub_headline' => array(
		'text'            => 'Read <a href="#reviews">reviews</a>',
		'tag'             => 'p',
		'destination_url' => '#outer',
	),
	'order'        => array( 'sub_headline', 'divider', 'headline' ),
);
$headingCopy   = static function ( array $instance ) use ( $headlineClass ) {
	return Portable::safe( MissingWidget::body( $headlineClass, $instance, 0 ) );
};
$display       = $headingCopy( $heading );
$expect( $display === '<p>Read <a href="#reviews">reviews</a></p><h4><a href="#services"><b>OUR</b> services</a></h4>', 'Keep heading order, inline emphasis, links and semantic levels without nesting links.' );
$expect(
	'<h2>0</h2>' === $headingCopy(
		array(
			'headline' => array(
				'text' => '<div>0</div>',
				'tag'  => 'unknown',
			),
			'order'    => array( array(), 'headline', 'headline' ),
		)
	),
	'Bad heading settings cannot replace the surrounding block.'
);
if ( ! function_exists( 'siteorigin_widgets_render_fallback' ) ) {
	$expect( $display === Portable::widget( $headlineClass, $heading ), 'Use the inactive headline representation in public layouts.' );
	$expect( $credit === Portable::widget( $quoteClass, array( 'testimonials' => array( $person ) ) ), 'Use the inactive testimonial representation in public layouts.' );
}

$video = Portable::widget(
	'WP_Widget_Media_Video',
	array(
		'title'   => 'Hike & swim',
		'url'     => '/tour.HD.MP4?x=3&y=5',
		'content' => '<track kind="captions" srclang="en" src="/tour.vtt"><span></span>',
		'loop'    => true,
	)
);
$expect( false !== strpos( $video, '<h3>Hike &amp; swim</h3>' ) && false !== strpos( $video, '<video ' ) && false !== strpos( $video, '/tour.HD.MP4?' ) && false !== strpos( $video, 'controls' ) && false !== strpos( $video, 'loop=' ), 'Direct video must be playable.' );
$expect( false !== strpos( $video, '/tour.vtt' ) && false === strpos( $video, '<span' ) && false === strpos( $video, 'autoplay' ), 'Preserve video captions, without starting playback.' );
$link = Portable::widget( 'WP_Widget_Media_Video', array( 'url' => 'https://vimeo.com/123456' ) );
$expect( false !== strpos( $link, '<a href="https://vimeo.com/123456">' ) && false === strpos( $link, '<video' ), 'Use a real link for a hosted player.' );
$audio = Portable::widget(
	'WP_Widget_Media_Audio',
	array(
		'mp3'     => '/interview.mp3',
		'loop'    => 'false',
		'preload' => 'none',
	)
);
$expect( false !== strpos( $audio, '<audio ' ) && false !== strpos( $audio, '/interview.mp3' ) && false !== strpos( $audio, 'preload="none"' ) && false === strpos( $audio, 'loop' ), 'Alternative audio format and settings must survive.' );
$external = Portable::widget(
	'WP_Widget_Media_Image',
	array(
		'url'       => '/outside.jpg',
		'caption'   => 'Outside <em>town</em>',
		'width'     => 350,
		'link_type' => 'none',
		'link_url'  => '/old-link/',
	)
);
$expect( false !== strpos( $external, 'width="350"' ) && false !== strpos( $external, 'alt=""' ) && false !== strpos( $external, '<figcaption>Outside <em>town</em></figcaption>' ) && false === strpos( $external, '/old-link/' ), 'Respect custom image dimensions, caption and explicit no-link selection.' );

$attachments = array();
$parent      = 0;
$photo       = static function ( string $slug ) use ( &$attachments ): int {
	$file = wp_upload_bits( 'so-' . $slug . '.png', null, file_get_contents( ABSPATH . WPINC . '/images/media/default.png' ) );
	if ( $file['error'] ) {
		throw new RuntimeException( $file['error'] );
	}
	$id = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/png',
			'post_title'     => $slug,
			'post_excerpt'   => 'Caption ' . $slug . ' [coast]',
			'post_status'    => 'inherit',
		),
		$file['file']
	);
	if ( ! $id ) {
		wp_delete_file( $file['file'] );
		throw new RuntimeException( 'Could not add an image to the media library.' );
	}
	$attachments[] = $id;
	update_post_meta( $id, '_wp_attachment_image_alt', 'Alt ' . $slug );
	list( $width, $height ) = getimagesize( $file['file'] );
	wp_update_attachment_metadata(
		$id,
		array(
			'width'  => $width,
			'height' => $height,
			'file'   => get_post_meta( $id, '_wp_attached_file', true ),
		)
	);
	return $id;
};
try {
	$one             = $photo( 'beach' );
	$two             = $photo( 'lagoon' );
	$previous        = $GLOBALS['post'] ?? null;
	$GLOBALS['post'] = get_post( $one );
	set_error_handler(
		static function ( $severity, $message ) {
			throw new RuntimeException( $message );
		},
		E_WARNING
	);
	try {
		foreach ( array( '0', (string) PHP_INT_MAX . '0' ) as $value ) {
			$link   = 'post: ' . $value;
			$button = MissingWidget::body(
				'LSOW_Button_Widget',
				array(
					'href' => $link,
					'text' => 'More',
				),
				0
			);
			$expect( $button === 'More', 'An invalid reference linked to an unintended post.' );
			$view = PortableMedia::bundleImage(
				array(
					'image'          => $value,
					'image_fallback' => '/external.png',
					'url'            => $link,
				)
			);
			$expect( strpos( $view, '/external.png' ) !== false && strpos( $view, 'href=' ) === false, 'An invalid image link took the external fallback with it.' );
		}
		$valid = MissingWidget::body(
			'LSOW_Button_Widget',
			array(
				'href' => 'post: 00' . $two,
				'text' => 'Next',
			),
			0
		);
		$expect( strpos( $valid, esc_url( get_permalink( $two ) ) ) !== false, 'An imported padded selection should continue to link to the selected post.' );
	} finally {
		restore_error_handler();
		$GLOBALS['post'] = $previous;
	}
	$custom = array(
		'attachment_id'     => $one,
		'size'              => 'custom',
		'width'             => 12,
		'height'            => 12,
		'caption'           => 'Edited caption',
		'alt'               => 'Edited alt',
		'link_type'         => 'custom',
		'link_url'          => '/location/',
		'link_target_blank' => true,
		'link_rel'          => 'nofollow',
	);
	$image  = Portable::widget( 'WP_Widget_Media_Image', $custom );
	$expect( false !== strpos( $image, 'Edited alt' ) && false !== strpos( $image, 'Edited caption' ) && false === strpos( $image, 'Caption beach' ), 'An edited image must keep its own text.' );
	$expect( false !== strpos( $image, 'href="/location/"' ) && false !== strpos( $image, 'rel="nofollow noopener"' ) && false !== strpos( $image, 'target="_blank"' ), 'Keep the link, relationship and target.' );
	$custom['link_type'] = 'post';
	$image               = Portable::widget( 'WP_Widget_Media_Image', $custom );
	$expect( false !== strpos( $image, 'href="' . esc_url( get_attachment_link( $one ) ) . '"' ) && false === strpos( $image, '/location/' ), 'Switching to the attachment page left a stale link.' );
	$gallery = array(
		'ids'       => array( $two, '0', $one, $one, array( $one ), -$one ),
		'columns'   => 2,
		'link_type' => 'file',
	);
	$view    = Portable::widget( 'WP_Widget_Media_Gallery', $gallery );
	$expect( substr_count( $view, '<img ' ) === 2 && false !== strpos( $view, 'Alt lagoon' ) && strpos( $view, 'Alt lagoon' ) < strpos( $view, 'Alt beach' ) && false !== strpos( $view, 'Caption lagoon &#x5B;coast&#x5D;' ), 'Retain the authored order and captions once per image.' );
	$expect( false !== strpos( $view, 'href="' . esc_url( wp_get_attachment_url( $one ) ) . '"' ) && substr_count( $view, 'max-width:100%' ) === 2, 'Use linked, responsive gallery images.' );
	$gallery['ids'] = "$two, $one";
	$expect( false !== strpos( Portable::widget( 'WP_Widget_Media_Gallery', $gallery ), 'Alt lagoon' ), 'Read comma-separated gallery selections.' );
	$inlineGallery = '[gallery ids="' . $two . ', ' . $one . '" columns="2" link="file"]';
	$textGallery   = static function ( $body, $auto = true ) {
		return Portable::widget(
			'WP_Widget_Text',
			array(
				'text'   => $body,
				'filter' => $auto,
			)
		);
	};
	foreach ( array( $inlineGallery, '<p>Cliffs</p>' . $inlineGallery . '<p>Headland</p>', "Cliffs\n\n" . $inlineGallery . "\n\nHeadland" ) as $body ) {
		$copy = $textGallery( $body );
		$expect( 2 === substr_count( $copy, '<img ' ) && false === strpos( $copy, 'gallery ids=' ), 'An explicit gallery in text becomes accessible images.' );
		$expect( false !== strpos( $copy, 'Alt lagoon' ) && strpos( $copy, 'Alt lagoon' ) < strpos( $copy, 'Alt beach' ), 'Keep the original selection order.' );
		$expect( false === strpos( $copy, '<p><div' ) && false !== strpos( $copy, 'href="' . esc_url( wp_get_attachment_url( $one ) ) . '"' ), 'Keep file links and avoid block-level content inside a paragraph.' );
		if ( $body !== $inlineGallery ) {
			$expect( false !== strpos( $copy, 'Cliffs' ) && false !== strpos( $copy, 'Headland' ), 'Preserve text on both sides.' );
		}
	}
	$plainGallery = $textGallery( '[gallery ids=' . $one . ' link=none /]', false );
	$expect( 1 === substr_count( $plainGallery, '<img ' ) && false === strpos( $plainGallery, '<a ' ), 'Unquoted IDs and link=none also work.' );
	foreach ( array(
		'[' . $inlineGallery . ']',
		'<pre><code>' . $inlineGallery . '</code></pre>',
		'<a href="/example/">' . $inlineGallery . '</a>',
		'<p class="quote">' . $inlineGallery . '</p>',
		'<p>Example ' . $inlineGallery . '</p>',
		'[gallery id="' . $one . '"]',
		'[gallery ids="oops,' . $one . '"]',
		'[gallery ids=' . $one . ' type=slider]',
		'[gallery]',
	) as $literal ) {
		$expect( PortableMedia::textGalleries( $literal ) === $literal && false === strpos( $textGallery( $literal, false ), '<img ' ), 'Leave examples and query-driven galleries inert.' );
	}
	$external = static function () {
		throw new RuntimeException( 'A static copy must never invoke a gallery override.' );
	};
	add_filter( 'post_gallery', $external, 98 );
	try {
		$expect( PortableMedia::textGalleries( $inlineGallery ) === $inlineGallery, 'Leave provider-managed galleries to their plugin.' );
	} finally {
		remove_filter( 'post_gallery', $external, 98 );
	}
	$gallery_handler = $GLOBALS['shortcode_tags']['gallery'];
	try {
		add_shortcode( 'gallery', $external );
		$expect( PortableMedia::textGalleries( $inlineGallery ) === $inlineGallery, 'A custom gallery handler can choose its own images.' );
	} finally {
		add_shortcode( 'gallery', $gallery_handler );
	}
	$originalGallery = array( 'ids' => "$two,$one" );
	$originalClass   = 'SiteOrigin_Panels_Widgets_Gallery';
	$photoClass      = 'SiteOrigin_Widget_Image_Widget';
	$photoValues     = array(
		'image'          => (string) $one,
		'image_fallback' => 'https://example.org/old-beach-image.png',
		'title'          => 'In the bay',
		'url'            => '/shore/',
		'new_window'     => true,
		'rel'            => 'nofollow',
	);
	$view            = Portable::widget( $photoClass, $photoValues );
	$expect( false !== strpos( $view, 'Alt beach' ) && false === strpos( wp_strip_all_tags( $view ), 'In the bay' ), 'An Image title stays hidden by default and the library provides the alt text.' );
	$expect( false !== strpos( $view, '/shore/' ) && false !== strpos( $view, 'target="_blank"' ) && false !== strpos( $view, 'nofollow' ), 'Losing the provider changed the image destination.' );
	$expectedTitle = array(
		'below' => false,
		'above' => true,
	);
	foreach ( $expectedTitle as $position => $first ) {
		$view = Portable::widget(
			$photoClass,
			array(
				'title_position' => $position,
				'link_title'     => true,
			) + $photoValues
		);
		$expect( substr_count( $view, 'href="/shore/"' ) === 2 && strpos( wp_strip_all_tags( $view ), 'In the bay' ) !== false, 'The linked caption lost its destination.' );
		$expect( ( strpos( $view, '>In the bay<' ) < strpos( $view, '<img' ) ) === $first, 'The linked caption changed sides.' );
	}
	$externalImage = array(
		'image' => 'https://example.org/the-sea.jpg',
		'alt'   => 'Ocean',
	);
	$expect( false !== strpos( Portable::widget( $photoClass, $externalImage ), 'the-sea.jpg' ), 'A direct external source disappeared.' );
	$player    = static function ( $source, $host = 'self' ) {
		$data = array(
			'host_type' => $host,
			'video'     => $source,
		);
		return function_exists( 'siteorigin_widgets_render_fallback' ) ?
			Portable::safe( PortableMedia::bundleVideo( $data ) ) :
			Portable::widget( 'SiteOrigin_Widget_Video_Widget', $data );
	};
		$movie = array(
			'external_video'       => 'https://vimeo.com/125',
			'self_video'           => 0,
			'self_video_fallback'  => '/coast/shoreline.mp4',
			'self_poster_fallback' => '/coast/poster.jpg',
		);
		$local = $player( $movie );
		$expect( false !== strpos( $local, '<video' ) && false !== strpos( $local, 'controls' ) && false !== strpos( $local, '/coast/shoreline.mp4' ) && false === strpos( $local, 'vimeo' ), 'The historical single video lost its direct file or used an inactive host.' );
		$expect( false !== strpos( $local, 'poster="/coast/poster.jpg"' ), 'The saved poster disappeared.' );
		$hosted = $player( $movie, 'external' );
		$expect( false !== strpos( $hosted, 'href="https://vimeo.com/125"' ) && false === strpos( $hosted, 'shoreline.mp4' ) && false === strpos( $hosted, '<iframe' ), 'A hosted film needs its own link.' );
		$movie['external_video'] = '/films/tide.mp4?quality=high&season=winter';
		$stream                  = $player( $movie, 'external' );
		$expect( strpos( $stream, '<video' ) !== false && strpos( $stream, '/films/tide.mp4?' ) !== false && strpos( $stream, 'shoreline.mp4' ) === false, 'The external picker overrides the previous movie.' );
		$expect( strpos( $stream, 'poster="/coast/poster.jpg"' ) !== false, 'A direct external file keeps its selected cover.' );
		$expect( false !== strpos( $player( array( 'self_video_fallback' => 'https://vimeo.com/126' ) ), 'href="https://vimeo.com/126"' ), 'An old hosted URL in the local picker needs a link.' );
		$expect( false !== strpos( $player( array( 'self_video' => 'https://example.org/movies/dawn.mp4' ) ), 'dawn.mp4' ), 'A direct video address was lost.' );
		$expect(
			false !== strpos(
				$player(
					array(
						'self_video'          => 987654321,
						'self_video_fallback' => '/coast/trip.mp4',
					)
				),
				'trip.mp4'
			),
			'A missing imported file must keep its external fallback.'
		);
	$filmID = wp_insert_attachment(
		array(
			'post_mime_type' => 'video/mp4',
			'post_title'     => 'Ferry crossing',
			'post_status'    => 'inherit',
			'guid'           => home_url( '/film/crossing.mp4' ),
		)
	);
	$expect( $filmID && ! is_wp_error( $filmID ), 'A video attachment is required.' );
	$attachments[] = $filmID;
	$media         = array(
		'self_video'          => $filmID,
		'self_video_fallback' => '/previous.mp4',
		'self_poster'         => $one,
	);
	$file          = $player( $media );
	$expect( strpos( $file, 'crossing.mp4' ) !== false && strpos( $file, 'previous.mp4' ) === false && strpos( $file, 'poster=' ) !== false, 'Prefer the current public video and its selected poster.' );
	update_attached_file( $filmID, 'so-media-' . wp_generate_uuid4() . '/replacement.mp4' );
	$expect( strpos( $player( $media ), 'replacement.mp4' ) !== false && strpos( $player( $media ), 'crossing.mp4' ) === false, 'Follow the Media Library when a local file replaces an imported URL.' );
	$expect( '' === Portable::widget( 'WP_Widget_Media_Gallery', array( 'ids' => array() ) ), 'An empty gallery cannot include unrelated attachments.' );
	update_post_meta(
		$two,
		'siteorigin_premium_meta',
		array(
			'toggle_visibility' => array(
				'target' => 'content',
				'action' => 'disabled',
			),
		)
	);
	$view = Portable::widget( 'WP_Widget_Media_Gallery', $gallery );
	$expect( false === strpos( $view, 'lagoon' ) && false !== strpos( $view, 'Alt beach' ), 'Skip a restricted image without losing a public neighbor.' );
	$textView = $textGallery( $inlineGallery );
	$expect( false === strpos( $textView, 'lagoon' ) && false !== strpos( $textView, 'Alt beach' ) && 1 === substr_count( $textView, '<img ' ), 'Apply gallery visibility rules to a selection inside a Text widget.' );
	$stream = $player(
		array(
			'external_video'       => '/films/tide.mp4',
			'self_poster'          => $two,
			'self_poster_fallback' => '/coast/poster.jpg',
		),
		'external'
	);
	$expect( strpos( $stream, 'tide.mp4' ) !== false && strpos( $stream, 'poster=' ) === false, 'A restricted cover and its previous address must stay out of the player.' );
	$custom['attachment_id'] = $two;
	$custom['url']           = wp_get_attachment_url( $two );
	$expect( '' === Portable::widget( 'WP_Widget_Media_Image', $custom ), 'Do not fall back to a cached address for a restricted attachment.' );
	$historic = Portable::widget( $originalClass, $originalGallery );
	$expect( false === strpos( $historic, 'lagoon' ) && false !== strpos( $historic, 'Alt beach' ), 'The original Page Builder gallery must use the same attachment rules.' );
	$expect( PortableMedia::restricted( $two ) && ! PortableMedia::restricted( $one ) && ! PortableMedia::restricted( 0 ) && ! PortableMedia::restricted( 'https://example.org/the-sea.jpg' ), 'Only a known restricted media ID blocks an external fallback.' );
	$portrait = $quote( array( 'image' => $two ) + $person );
	$expect( strpos( $portrait, 'whales' ) !== false && false === strpos( $portrait, 'portrait.jpg' ) && false === strpos( $portrait, '<img' ), 'Keep the public testimonial when the portrait cannot be shown.' );
	$frame['background']['image'] = $two;
	$privateFrame                 = $readFrame( $frame );
	$expect( strpos( $privateFrame, 'Save $10' ) !== false && false === strpos( $privateFrame, 'beach.jpg' ) && false === strpos( $privateFrame, 'The bay' ), 'Keep the text and skip a restricted Hero image and its cached URL.' );
	$parent = wp_insert_post(
		array(
			'post_title'    => 'Staff itinerary',
			'post_status'   => 'publish',
			'post_password' => 'coast',
		)
	);
	$expect(
		$parent && wp_update_post(
			array(
				'ID'          => $one,
				'post_parent' => $parent,
			)
		) === $one,
		'Could not attach the image to its parent.'
	);
	$expect( '' === Portable::widget( 'WP_Widget_Media_Gallery', $gallery ), 'The gallery included a picture from a password-protected post.' );
	$expect( '' === Portable::widget( $photoClass, $photoValues ), 'A protected image or its stale fallback reached the static copy.' );
	$expect( PortableMedia::restricted( $parent ) && PortableMedia::restricted( (string) $one ), 'A page cannot be used as a media ID, and a protected parent must be checked.' );
	$expect( '' === Portable::widget( $originalClass, $originalGallery ), 'The original gallery displayed a protected picture.' );
	$expect( strpos( $player( $media ), 'poster=' ) === false, 'The poster parent became restricted.' );
	wp_update_post(
		array(
			'ID'          => $filmID,
			'post_parent' => $parent,
		)
	);
	$expect( $player( $media ) === '', 'The video parent became restricted.' );
		$playlist = array(
			'self_sources'         => array(
				array(
					'self_video'          => $one,
					'self_video_fallback' => '/skip.mp4',
				),
				array( 'self_video_fallback' => '/public.mp4' ),
			),
			'self_poster'          => $two,
			'self_poster_fallback' => '/cached.jpg',
		);
		$play     = $player( $playlist );
		$expect( false !== strpos( $play, 'public.mp4' ) && false === strpos( $play, 'skip.mp4' ) && false === strpos( $play, 'poster=' ), 'Skip restricted sources and posters when another file is available.' );
		unset( $playlist['self_sources'][1] );
		$expect( $player( $playlist + $movie ) === '', 'Inactive single-file fields must not replace a restricted playlist.' );
		wp_update_post(
			array(
				'ID'            => $parent,
				'post_status'   => 'private',
				'post_password' => '',
			)
		);
	$expect( '' === Portable::widget( 'WP_Widget_Media_Gallery', $gallery ), 'Do not save private attachments in a public gallery.' );
	$expect( '' === Portable::widget( $photoClass, $photoValues ), 'A private image reached the static copy.' );
	wp_update_post(
		array(
			'ID'          => $parent,
			'post_status' => 'publish',
		)
	);
	$expect( false !== strpos( Portable::widget( 'WP_Widget_Media_Gallery', $gallery ), 'Alt beach' ), 'Check the current publication status of an attachment parent.' );
	$expect( false !== strpos( Portable::widget( $photoClass, $photoValues ), 'Alt beach' ), 'The readable image did not return after its parent was published.' );
} finally {
	foreach ( $attachments as $attachment_id ) {
		wp_delete_attachment( $attachment_id, true );
	}
	if ( $parent ) {
		wp_delete_post( $parent, true );
	}
}

$sample = array(
	'grids'      => array( array( 'cells' => 2 ) ),
	'grid_cells' => array(),
	'widgets'    => array(),
);
foreach ( array( 0.2, 0.8 ) as $index => $weight ) {
	$sample['grid_cells'][] = array(
		'grid'   => 0,
		'weight' => $weight,
	);
	$sample['widgets'][]    = array(
		'panels_info' => array(
			'class'     => 'WP_Widget_Custom_HTML',
			'grid'      => 0,
			'cell'      => $index,
			'widget_id' => 'trail-' . $index,
		),
		'content'     => $input,
	);
}
$html = Portable::layout( $sample );
$expect( 2 === substr_count( $html, 'max-width:100%' ), 'An image was lost or styled twice.' );
$expect( false !== strpos( $html, 'data-weight="0.2"' ) && false !== strpos( $html, 'flex:80 1 15rem' ), 'Keep the original weight separate from CSS growth.' );
$linked                                       = $sample;
$linked['grids'][0]['style']                  = array(
	'id'    => 'harbour',
	'class' => 'theme-effect',
);
$linked['grid_cells'][1]['style']             = array( 'id' => 'café' );
$linked['widgets'][0]['panels_info']['style'] = array( 'id' => 'visiting-hours' );
$linked['widgets'][1]['panels_info']['style'] = array( 'id' => array( 'unselected' ) );
$jumps                                        = Portable::layout( $linked );
foreach ( array( 'harbour', 'café', 'visiting-hours' ) as $anchor ) {
	$expect( substr_count( $jumps, ' id="' . $anchor . '"' ) === 1, 'Preserve the named fragment ' . $anchor . ' even when no stylesheet will be loaded.' );
}
$expect( false === strpos( $jumps, 'theme-effect' ) && false === strpos( $jumps, 'unselected' ) && false === strpos( $jumps, 'trail-0' ), 'Only public anchor IDs belong in the fallback.' );
if ( class_exists( 'DOMDocument' ) ) {
	$restored = MirrorImport::read( $jumps )['panelsData'];
	$expect( ( $restored['grids'][0]['style']['id'] ?? '' ) === 'harbour' && ( $restored['grid_cells'][1]['style']['id'] ?? '' ) === 'café' && ( $restored['widgets'][0]['panels_info']['style']['id'] ?? '' ) === 'visiting-hours', 'Preserve fragment targets when recovering a portable layout.' );
	$recovered = MirrorImport::read( $html )['panelsData'];
	$expect( array( 0.2, 0.8 ) === array_column( $recovered['grid_cells'], 'weight' ), 'Recover real ratios after scaling flex values.' );
	$previous = str_replace( array( ' data-weight="0.2"', ' data-weight="0.8"', 'flex:20 ', 'flex:80 ' ), array( '', '', 'flex:0.2 ', 'flex:0.8 ' ), $html );
	$expect( array( 0.2, 0.8 ) === array_column( MirrorImport::read( $previous )['panelsData']['grid_cells'], 'weight' ), 'Continue reading unannotated portable columns.' );
}
WP_CLI::success( "$checks portable media and column checks passed." );
