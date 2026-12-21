<?php
namespace SiteOrigin\Panels;

/**
 * Own one save attempt. Keep a snapshot after each completed widget, so a
 * later failure still reports removals that have already occurred. Reentrant
 * saves receive their own object and cannot change the current ordinal.
 */
final class BlockReport {
	private $initial  = array();
	private $last     = array();
	private $position = -1;
	private $external = array();
	private $active;

	public function __construct() {
		$this->active = has_action( Markup::ACTION ) || has_action( 'all' );
	}

	public function next() {
		++$this->position;
	}

	public function start( $data ) {
		if ( $this->active && is_array( $data['widgets'] ?? null ) ) {
			$this->initial[ $this->position ] = $data['widgets'];
			$this->last[ $this->position ]    = $data['widgets'];
		}
	}

	public function widget( $key, array $widget ) {
		if ( $this->active ) {
			$this->last[ $this->position ][ $key ] = $widget;
		}
	}

	public function snapshot( $doc ) {
		if ( $this->active && is_array( $doc['widgets'] ?? null ) ) {
			$this->last[ $this->position ] = $doc['widgets'];
		}
	}

	private static function collect( array $nodes, array &$lists ) {
		foreach ( $nodes as $node ) {
			if ( ( $node['blockName'] ?? '' ) === Editor::BLOCK ) {
				$data    = Layout::decode( $node['attrs']['panelsData'] ?? null );
				$lists[] = $data['widgets'] ?? array();
			} elseif ( ! empty( $node['innerBlocks'] ) ) {
				self::collect( $node['innerBlocks'], $lists );
			}
		}
	}

	public function filtered( string $submitted, string $result ) {
		if ( ! $this->active || $submitted === $result || ! has_block( Editor::BLOCK, $submitted ) ) {
			return;
		}
		$before = array();
		$after  = array();
		self::collect( parse_blocks( $submitted ), $before );
		self::collect( parse_blocks( $result ), $after );
		$this->external = Markup::attribute( $before, $after, 'post_save_filters' );
	}

	public function finish( int $post, string $context, $index = null ) {
		if ( ! $this->active ) {
			return;
		}
		$ordinals = $context === 'ability' ? array( 0 => null ) : array();
		$found    = Markup::attribute( $this->initial, $this->last, 'page_builder', $ordinals, $index );
		Markup::fire( $post, $context, array_merge( $this->external, $found ) );
	}
}
