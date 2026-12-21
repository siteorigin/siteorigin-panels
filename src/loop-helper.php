<?php
defined( 'ABSPATH' ) || exit;

use SiteOrigin\Panels\LoopQuery;
use SiteOrigin\Panels\LoopTemplates;

/** Provide the original Widgets Bundle field contract for third-party forms. */
class SiteOrigin_Panels_Widgets_PostLoop_Helper extends SiteOrigin_Widget {
	public function __construct( $templates = null ) {
		$labels = LoopTemplates::labels();
		if ( is_array( $templates ) ) {
			$labels = array_intersect_key( $labels, array_flip( array_filter( $templates, 'is_string' ) ) );
		}
		$schema = array(
			'title'    => array(
				'type'  => 'text',
				'label' => __( 'Title', 'siteorigin-panels' ),
			),
			'template' => array(
				'type'    => 'select',
				'label'   => __( 'Template', 'siteorigin-panels' ),
				'options' => array( '' => __( 'Title and excerpt', 'siteorigin-panels' ) ) + $labels,
				'default' => isset( $labels['loop.php'] ) ? 'loop.php' : '',
			),
			'posts'    => array(
				'type'  => 'posts',
				'label' => __( 'Posts query', 'siteorigin-panels' ),
			),
			'more'     => array(
				'type'  => 'checkbox',
				'label' => __( 'Follow the more tag', 'siteorigin-panels' ),
			),
		);
		parent::__construct( 'siteorigin-panels-postloop-helper', __( 'Post Loop', 'siteorigin-panels' ), array( 'has_preview' => false ), array(), $schema );
	}

	public function modify_instance( $instance ) {
		if ( is_array( $instance ) && ! empty( $instance['post_type'] ) ) {
			$keys              = array_flip( LoopQuery::SELECTOR );
			$selector          = array_intersect_key( $instance, $keys );
			$instance          = array_diff_key( $instance, $keys );
			$instance['posts'] = LoopQuery::settings( $instance['posts'] ?? array() ) + $selector;
		}
		return $instance;
	}

	/** The helper also supports direct rendering through the configured widget. */
	public function widget( $args, $instance ) {
		$loop = new SiteOrigin_Panels_Widgets_PostLoop();
		return $loop->widget( $args, $this->modify_instance( $instance ) );
	}
}
