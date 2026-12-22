<?php
namespace SiteOrigin\Panels;

/**
 * An SEO provider can build a shared preview from raw post_content, including
 * old mirrors and text inside a block that the visitor never sees. Intervene
 * only on a singular, conditional document. Never alter the authored metadata.
 */
final class SharedDescriptions {
	private $id;
	private $site;
	private $visible;
	private $excerpt;
	private $model  = array();
	private $photos = array();

	/** Keys are ordered as the main description, Facebook and Twitter. */
	const FIELDS = array(
		'yoast'    => array( '_yoast_wpseo_metadesc', '_yoast_wpseo_opengraph-description', '_yoast_wpseo_twitter-description' ),
		'rankMath' => array( 'rank_math_description', 'rank_math_facebook_description', 'rank_math_twitter_description' ),
		'seopress' => array( '_seopress_titles_desc', '_seopress_social_fb_desc', '_seopress_social_twitter_desc' ),
		'aioseo'   => array( '_aioseo_description', '_aioseo_og_description', '_aioseo_twitter_description' ),
	);

	public static function owns( $post ): bool {
		return $post instanceof \WP_Post && $post->ID > 0 &&
			( IndexPatterns::hasLayout( $post->post_content ) || Sources::classic( $post->ID ) );
	}

	/** Premium can ask about a nested Layout even if the host is another type of document. */
	public static function restricted( $restricted, $post, $body ) {
		if ( $restricted || ! $post instanceof \WP_Post || ! is_string( $body ) ) {
			return $restricted;
		}
		$classic = Sources::classic( $post->ID );
		if ( ! $classic && ! IndexPatterns::hasLayout( $body ) ) {
			return $restricted;
		}
		return self::conditional( $post, $body, $classic );
	}

	private static function conditional( \WP_Post $post, string $body, $classic ): bool {
		return ! DocumentAccess::visible( $post, true ) || Audience::contains( $post->post_excerpt ) ||
			( $classic && Audience::contains( $classic ) ) || IndexPatterns::conditional( $body );
	}

	public static function singular() {
		if ( ! is_singular() || is_feed() || is_admin() || false !== has_action( 'template_redirect', array( 'SiteOrigin\Premium\SearchMetadata', 'singular' ) ) ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || $post->ID <= 0 ) {
			return;
		}
		$post = get_post( $post->ID );
		if ( ! $post ) {
			return;
		}
		$classic = Sources::classic( $post->ID );
		if ( ! $classic && ! IndexPatterns::hasLayout( $post->post_content ) ) {
			return;
		}
		if ( ! self::conditional( $post, $post->post_content, $classic ) &&
			! apply_filters( 'siteorigin_widgets_shared_source_restricted', false, $post, $post->post_content ) ) {
			return;
		}
		$guard = new self( $post );
		$guard->register( Compatibility::seo() );
	}

	public function __construct( \WP_Post $post ) {
		$this->id      = (int) $post->ID;
		$this->site    = get_current_blog_id();
		$this->visible = DocumentAccess::visible( $post, true );
		$this->excerpt = $this->visible ? self::literal( $post->post_excerpt ) : '';
	}

	/** A substitution in a saved description can pull the hidden body back in. */
	private static function literal( $text ): string {
		if ( ! is_string( $text ) || trim( $text ) === '' ) {
			return '';
		}
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( preg_match( '~<!--|\[\s*/?[a-z]|%(?:%|[a-z_])|(?:^|\s)#[a-z_]|{{~i', $text ) ) {
			return '';
		}
		return trim( wp_strip_all_tags( $text, true ) );
	}

	private function register( array $providers ) {
		if ( $providers['yoast'] ) {
			$this->channels( 'yoast', array( 'wpseo_metadesc', 'wpseo_opengraph_desc', 'wpseo_twitter_description' ) );
			add_filter( 'wpseo_schema_graph', '__return_empty_array', PHP_INT_MAX );
			add_filter( 'wpseo_frontend_presentation', array( $this, 'presentation' ), PHP_INT_MAX );
		}
		if ( $providers['rankMath'] ) {
			$this->channels(
				'rankMath',
				array( 'rank_math/frontend/description', 'rank_math/opengraph/facebook/og_description', 'rank_math/opengraph/twitter/twitter_description' )
			);
			add_filter( 'rank_math/json_ld', '__return_empty_array', PHP_INT_MAX );
			add_filter( 'rank_math/opengraph/pre_set_content_image', '__return_true', PHP_INT_MAX );
			foreach ( array( 'facebook', 'twitter' ) as $network ) {
				$hook = 'rank_math/opengraph/' . $network;
				add_filter( $hook . '/image', array( $this, 'rankPhoto' ), PHP_INT_MAX );
				// Rank Math ignores empty replacements on the earlier URL filter.
				add_filter( $hook . '/image_array', array( $this, 'rankAttachment' ), PHP_INT_MAX );
			}
		}
		if ( $providers['seopress'] ) {
			$this->channels( 'seopress', array( 'seopress_titles_desc', 'seopress_social_og_desc', 'seopress_social_twitter_card_desc' ) );
			add_filter( 'seopress_social_og_thumb', array( $this, 'socialImage' ), PHP_INT_MAX );
			add_filter( 'seopress_social_twitter_card_thumb', array( $this, 'socialImage' ), PHP_INT_MAX );
		}
		if ( $providers['aioseo'] ) {
			$this->channels( 'aioseo', array( 'aioseo_description' ) );
			add_filter( 'aioseo_get_post', array( $this, 'remember' ), PHP_INT_MAX );
			add_filter( 'aioseo_facebook_tags', array( $this, 'tags' ), PHP_INT_MAX );
			add_filter( 'aioseo_twitter_tags', array( $this, 'tags' ), PHP_INT_MAX );
			add_filter( 'aioseo_schema_output', '__return_empty_array', PHP_INT_MAX );
		}
	}

	private function channels( string $provider, array $hooks ) {
		foreach ( $hooks as $channel => $hook ) {
			add_filter(
				$hook,
				function ( $value ) use ( $provider, $channel ) {
					$text = $this->description( $provider, $channel, $value );
					// Some SEOPress releases pass an entire tag and echo it as-is.
					if ( $channel && 'seopress' === $provider && is_string( $value ) && preg_match( '/^\s*<meta\b/i', $value ) ) {
						$attribute = 1 === $channel ? 'property="og:description"' : 'name="twitter:description"';
						return $text !== '' ? '<meta ' . $attribute . ' content="' . esc_attr( $text ) . '">' : '';
					}
					return $text;
				},
				PHP_INT_MAX
			);
		}
	}

	/** Preserve separate author choices, including the providers' "reuse Facebook" setting. */
	public function description( string $provider, int $channel, $current ): string {
		if ( ! $this->visible || $this->site !== get_current_blog_id() || ! isset( self::FIELDS[ $provider ][ $channel ] ) ) {
			return '';
		}
		$choices = array();
		foreach ( self::FIELDS[ $provider ] as $position => $key ) {
			$value                = 'aioseo' === $provider && $this->model ? $this->model[ $position ] : get_post_meta( $this->id, $key, true );
			$choices[ $position ] = self::literal( $value );
		}
		if ( 'rankMath' === $provider && 2 === $channel && $this->reuseFacebook() ) {
			$channel = 1;
		}
		if ( 2 === $channel && '' === $choices[2] && '' !== $choices[1] && self::literal( $current ) === $choices[1] ) {
			return $choices[1];
		}
		foreach ( array( $choices[ $channel ], $choices[0], $this->excerpt ) as $summary ) {
			if ( '' !== $summary ) {
				return $summary;
			}
		}
		return '';
	}

	/** Read the provider's persisted model without creating or migrating any rows. */
	public function remember( $model ) {
		if ( $this->visible && get_current_blog_id() === $this->site &&
			$model instanceof \AIOSEO\Plugin\Common\Models\Post && is_callable( array( $model, 'exists' ) ) &&
			$model->exists() && (int) $model->post_id === $this->id ) {
			$reuse        = ! empty( $model->twitter_use_og );
			$this->model  = array( $model->description, $model->og_description, $reuse ? $model->og_description : $model->twitter_description );
			$facebook     = 'custom_image' === $model->og_image_type ? $model->og_image_custom_url : '';
			$twitter      = 'custom_image' === $model->twitter_image_type ? $model->twitter_image_custom_url : '';
			$this->photos = array(
				1 => $facebook,
				2 => $reuse ? $facebook : $twitter,
			);
		}
		return $model;
	}

	private function selectedImage( string $key, string $suffix ): string {
		if ( ! $this->visible || $this->site !== get_current_blog_id() ) {
			return '';
		}
		return SharedPhotos::selected( $this->id, $key, $suffix );
	}

	private function reuseFacebook(): bool {
		return ! metadata_exists( 'post', $this->id, 'rank_math_twitter_use_facebook' ) ||
			in_array( get_post_meta( $this->id, 'rank_math_twitter_use_facebook', true ), array( true, 1, '1', 'on', 'yes', 'true' ), true );
	}

	public function rankPhoto(): string {
		if ( ! $this->visible || $this->site !== get_current_blog_id() ) {
			return '';
		}
		$twitter = false !== strpos( current_filter(), '/twitter/' ) && ! $this->reuseFacebook();
		return $this->selectedImage( $twitter ? 'rank_math_twitter_image' : 'rank_math_facebook_image', '_id' );
	}

	public function rankAttachment(): array {
		$url = $this->rankPhoto();
		return '' === $url ? array() : array( 'url' => $url );
	}

	/** An empty wpseo_opengraph_image filter value leaves the original image intact. */
	public function presentation( $item ) {
		if ( ! $item instanceof \Yoast\WP\SEO\Presentations\Abstract_Presentation && ! $item instanceof \stdClass ) {
			return $item;
		}
		$copy                    = clone $item;
		$url                     = $this->selectedImage( '_yoast_wpseo_opengraph-image', '-id' );
		$copy->open_graph_images = $url === '' ? array() : array( array( 'url' => $url ) );
		$copy->twitter_image     = $this->selectedImage( '_yoast_wpseo_twitter-image', '-id' );
		return $copy;
	}

	public function socialImage( $value ) {
		$network = current_filter() === 'seopress_social_og_thumb';
		$image   = $this->selectedImage( $network ? '_seopress_social_fb_img' : '_seopress_social_twitter_img', '_attachment_id' );
		if ( ! $image || ! is_string( $value ) ) {
			return '';
		}
		if ( ! preg_match( '/^\s*<meta\b/i', $value ) ) {
			return $image;
		}
		$attribute = $network ? 'property="og:image"' : 'name="twitter:image"';
		return '<meta ' . $attribute . ' content="' . esc_url( $image ) . '">';
	}

	public function tags( $tags ) {
		if ( ! is_array( $tags ) ) {
			return $tags;
		}
		$facebook = current_filter() === 'aioseo_facebook_tags';
		$prefix   = $facebook ? 'og:' : 'twitter:';
		$channel  = $facebook ? 1 : 2;
		$key      = $prefix . 'description';
		$summary  = $this->description( 'aioseo', $channel, $tags[ $key ] ?? '' );
		foreach ( array_keys( $tags ) as $name ) {
			if ( 0 === strpos( $name, $prefix . 'image' ) || 0 === strpos( $name, $prefix . 'video' ) ) {
				unset( $tags[ $name ] );
			}
		}
		if ( '' === $summary ) {
			unset( $tags[ $key ] );
		} else {
			$tags[ $key ] = esc_attr( $summary );
		}
		$image = '';
		if ( $this->visible && get_current_blog_id() === $this->site ) {
			$image = $this->photos ? SharedPhotos::custom( $this->id, $this->photos[ $channel ] ) :
				$this->selectedImage( $facebook ? '_aioseo_og_image' : '_aioseo_twitter_image', '_id' );
		}
		if ( $image !== '' ) {
			$tags[ $prefix . 'image' ] = $image;
		}
		return $tags;
	}
}
