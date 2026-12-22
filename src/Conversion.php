<?php
namespace SiteOrigin\Panels;

/**
 * Convert a single classic document or a single layout block. In a mixed
 * document only the HTML copies inside existing Layout blocks can be updated.
 */
final class Conversion {
	public static function draftOnly( string $target ): bool {
		return in_array( $target, array( 'recover', 'reconstruct', 'nested', 'unplaced', 'references', 'media' ), true );
	}

	public static function describe( int $id ) {
		$context = new EditContext();
		$plan    = self::plan( $id );
		return $context->current() ? $plan : ReviewedContent::conflict();
	}

	private static function plan( int $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || ! current_user_can( 'edit_post', $id ) || wp_is_post_revision( $id ) ||
			in_array( $post->post_status, array( 'auto-draft', 'trash' ), true ) ||
			! in_array( $post->post_type, Settings::single()->types(), true ) ) {
			return new \WP_Error( 'so_conversion_denied', __( 'Select an editable page or post.', 'siteorigin-panels' ) );
		}
		$state  = Documents::read( $id );
		$source = 'content';
		$layout = null;
		$attrs  = array();
		if ( $state['layout'] !== '' ) {
			$source = Sources::secondary( $post, $state['layout'] ) ? 'secondary' : 'builder';
			$layout = Layout::complete( Layout::decode( $state['layout'] ) );
		} elseif ( Sources::hasLayout( $post->post_content ) ) {
			$items = array_values(
				array_filter(
					parse_blocks( $post->post_content ),
					static function ( $block ) {
						return ! empty( $block['blockName'] ) || trim( (string) $block['innerHTML'] ) !== '';
					}
				)
			);
			if ( count( $items ) === 1 && $items[0]['blockName'] === Editor::BLOCK ) {
				$source = 'block';
				$attrs  = $items[0]['attrs'] ?? array();
				$layout = Layout::complete( Layout::decode( $attrs['panelsData'] ?? null ) );
			} else {
				$source = 'mixed';
			}
		} elseif ( $state['content'] !== '' ) {
			$layout = self::wrap( $state['content'] );
		} else {
			$layout = Layout::emptyLayout();
		}
		$choices = array();
		if ( $layout && $source === 'secondary' ) {
			$choices['recover'] = __( 'Recover the older layout as a new draft', 'siteorigin-panels' );
		} elseif ( $layout ) {
			if ( $source !== 'block' ) {
				$choices['block'] = __( 'SiteOrigin Layout block', 'siteorigin-panels' );
			}
			if ( $source !== 'builder' ) {
				$choices['builder'] = __( 'Classic Page Builder layout', 'siteorigin-panels' );
			}
			if ( $source !== 'content' ) {
				$choices['refresh']  = __( 'Refresh the portable copy', 'siteorigin-panels' );
				$choices['portable'] = __( 'Static HTML only', 'siteorigin-panels' );
			}
		}
		$warnings    = array();
		$conditional = Audience::document( $id );
		$copies      = null;
		$rows        = count( $layout['grids'] ?? array() );
		$widgets     = count( $layout['widgets'] ?? array() );
		if ( $source === 'mixed' || ( $source === 'block' && $layout ) ) {
			try {
				$copies = new BlockCopies( $state['content'], $conditional );
				if ( $source === 'mixed' ) {
					$choices['refresh'] = __( 'Refresh the portable copies', 'siteorigin-panels' );
					foreach ( $copies->layouts() as $part ) {
						$rows    += count( $part['grids'] );
						$widgets += count( $part['widgets'] );
						self::inspect( $part, $warnings );
					}
				}
			} catch ( \InvalidArgumentException $error ) {
				unset( $choices['refresh'], $choices['portable'] );
				$warnings['invalid_copy'] = $error->getMessage();
			}
		}
		$candidates = $copies ? $copies->layouts() : ( $source === 'builder' && $layout ? array( $layout ) : array() );
		foreach ( $candidates as $candidate ) {
			if ( NestedPlacement::available( $candidate ) ) {
				$choices['nested'] = __( 'Restore hidden widgets in a new draft', 'siteorigin-panels' );
				$warnings[]        = __( 'Older versions skipped some widgets inside Layout Builder. They stay hidden when you update or convert this page. You can restore them in a separate draft for review.', 'siteorigin-panels' );
				unset( $choices['portable'] );
				break;
			}
		}
		$media          = $copies && $copies->media();
		$backup         = get_post_meta( $id, Documents::BACKUP, true );
		$reconstruction = null;
		if ( $source === 'content' && $state['content'] !== '' ) {
			$found          = MirrorImport::read( $state['content'] );
			$warnings       = $found['warnings'];
			$reconstruction = $found['panelsData'];
			if ( $reconstruction ) {
				$choices['reconstruct'] = __( 'Rebuild rows and widgets in a separate draft', 'siteorigin-panels' );
				/* translators: 1: rows detected, 2: widgets detected. */
				$warnings[] = sprintf( __( 'The HTML copy contains %1$d rows and %2$d widgets. Choose Rebuild to review them in a new draft. Other conversions keep the HTML together.', 'siteorigin-panels' ), count( $reconstruction['grids'] ), count( $reconstruction['widgets'] ) );
				self::inspect( $reconstruction, $warnings );
			}
		}
		if ( $source === 'secondary' ) {
			$warnings[] = __( 'WordPress content is displayed on this page. Recovering its older Page Builder layout creates a separate draft and leaves the original untouched.', 'siteorigin-panels' );
		}
		if ( $source === 'mixed' && $copies ) {
			$warnings[] = __( 'A refresh changes only the saved copies inside Layout blocks. Use the block editor to convert individual layouts.', 'siteorigin-panels' );
		} elseif ( $layout ) {
			self::inspect( $layout, $warnings );
			if ( $source === 'builder' && Portable::recognizes( trim( $state['content'] ) ) ) {
				$media  = MediaReview::stale( $layout, $state['content'] );
				$notice = '';
				if ( $media && ! $conditional && MediaReview::stale( $layout, Portable::layout( $layout ) ) ) {
					$notice = MediaReview::manual();
				} elseif ( ! $media && ! $conditional && ! Audience::contains( $layout ) ) {
					$notice = Portable::refreshNotice( $state['content'], Portable::layout( $layout ) );
				}
				if ( $notice !== '' ) {
					unset( $choices['refresh'], $choices['portable'] );
					$warnings['invalid_copy'] = $notice;
				}
			}
		}
		if ( $media ) {
			if ( isset( $choices['refresh'] ) ) {
				$choices['media'] = __( 'Review the updated media copy in a new draft', 'siteorigin-panels' );
			}
			unset( $choices['refresh'], $choices['portable'] );
			$warnings['media'] = __( 'The saved HTML includes media that is now restricted. Check the copy before disabling plugins. The original page stays unchanged when you create a review draft.', 'siteorigin-panels' );
		}
		if ( $source !== 'builder' && strpos( $state['content'], 'wp:sowb/' ) !== false ) {
			$bundle = CopyReview::bundleBlocks( $items ?? parse_blocks( $state['content'] ) );
			if ( $bundle ) {
				$warnings['bundle_blocks'] = CopyReview::bundleNotice( $bundle );
			}
		}
		$placement = null;
		if ( ! $conditional && ( ( ! $layout && ! $copies ) || isset( $warnings['SiteOrigin_Panels_Widgets_Layout'] ) ) ) {
			$placement = PlacementRecovery::review( $source, $state );
			if ( $placement ) {
				unset( $warnings['invalid_copy'], $warnings['SiteOrigin_Panels_Widgets_Layout'], $choices['portable'] );
				list( $rows, $widgets ) = $placement->totals();
				if ( $placement->count() ) {
					$choices['unplaced'] = __( 'Review unplaced widgets in a new draft', 'siteorigin-panels' );
					/* translators: %d is the number of widgets with missing or invalid positions. */
					$warnings[] = sprintf( _n( '%d widget has lost its position. A recovery draft puts it in a row called “Review widget positions”. Check it before publishing.', '%d widgets have lost their positions. A recovery draft puts them in a row called “Review widget positions” in each affected layout. Check these rows before publishing.', $placement->count(), 'siteorigin-panels' ), $placement->count() );
				} else {
					$choices['references'] = __( 'Reconnect columns in a new draft', 'siteorigin-panels' );
				}
				if ( $placement->reconnected() ) {
					$warnings[] = __( 'Some columns have lost their row references. The row sizes and column numbers still agree. Check the reconnected columns in the draft before publishing.', 'siteorigin-panels' );
				}
				if ( $placement->hidden() ) {
					$warnings[] = __( 'Some nested widgets will stay hidden. To review those too, open the recovery draft in Tools → Page Builder and choose Restore hidden widgets in a new draft.', 'siteorigin-panels' );
				}
			}
		}
		if ( ! $layout && ! $copies && ! $placement && ! isset( $warnings['invalid_copy'] ) ) {
			$warnings[] = __( 'This layout is incomplete. Recover a previous version before converting.', 'siteorigin-panels' );
		}
		$meta = (array) get_post_meta( $id, 'siteorigin_premium_meta', true );
		$rule = $meta['toggle_visibility'] ?? null;
		if ( Audience::conditional( $attrs['siteoriginPremium'] ?? null ) ) {
			unset( $choices['builder'], $choices['portable'] );
			$warnings[] = __( 'Keep this Layout block to preserve its block visibility rules.', 'siteorigin-panels' );
		} elseif ( $conditional || ( $copies && $copies->conditional() ) || ( $layout && Audience::contains( $layout ) ) ) {
			unset( $choices['portable'] );
			$warnings[] = __( 'The static copy omits conditional content. Keep the layout to preserve all visibility settings.', 'siteorigin-panels' );
		}
		$incomplete = ! empty( $warnings );
		if ( $source !== 'secondary' && is_array( $backup ) && isset( $backup['content'] ) ) {
			if ( Documents::matches( $id, $backup, $state ) ) {
				$choices['restore'] = __( 'Restore the previous conversion', 'siteorigin-panels' );
			} else {
				$warnings['restore'] = Documents::changedMessage();
			}
		}
		if ( $post->post_status === 'private' ) {
			$warnings[] = __( 'This source is private. A conversion draft is unpublished. Choose Private in WordPress if you publish the copy.', 'siteorigin-panels' );
		}
		// Language and visibility can change without updating the post timestamp.
		$language   = DraftLanguage::read( $post );
		$visibility = wp_hash( serialize( array( $post->post_status, $post->post_password ) ) );
		$token      = hash( 'sha256', serialize( array( get_current_blog_id(), get_current_user_id(), $id, $state, $backup, $post->post_modified_gmt, $rule, $visibility, $language, $media ) ) );
		return compact( 'post', 'source', 'state', 'layout', 'attrs', 'choices', 'warnings', 'token', 'reconstruction', 'copies', 'rows', 'widgets', 'incomplete', 'language', 'placement' );
	}

	private static function draftMatches( int $id, \WP_Post $source ): bool {
		$copy = get_post( $id );
		return $copy && $copy->post_status === 'draft' && $copy->post_password === $source->post_password;
	}

	/** A widget provider can save the page while preparing the conversion. */
	private static function sourceVersion( int $id ): array {
		$post = $id > 0 ? get_post( $id ) : null;
		return $post ? array(
			Documents::reviewVersion( $id ),
			$post->post_title,
			$post->post_name,
			$post->post_status,
			$post->post_author,
			$post->post_parent,
			$post->post_excerpt,
			get_post_meta( $id, Sources::ARCHIVED, true ),
		) : array();
	}

	/** Own the draft until its identity, language and visibility have all been checked. */
	private static function createDraft( \WP_Post $post, array $language, bool $restricted, EditContext $context, callable $unchanged ) {
		$fields = wp_slash(
			array(
				'post_type'     => $post->post_type,
				/* translators: %s is the original post title. */
				'post_title'    => sprintf( __( '%s (conversion draft)', 'siteorigin-panels' ), $post->post_title ),
				'post_status'   => 'draft',
				'post_password' => $post->post_password,
				'post_author'   => get_current_user_id(),
				'post_parent'   => $post->post_parent,
				'post_excerpt'  => $post->post_excerpt,
			)
		);
		if ( ! $context->current() ) {
			return ReviewedContent::conflict();
		}
		$target = $context->insert(
			static function () use ( $fields ) {
				return wp_insert_post( $fields, true );
			}
		);
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		if ( ! $target ) {
			return ReviewedContent::conflict();
		}
		$ready = false;
		try {
			if ( ! $unchanged() ) {
				return ReviewedContent::conflict();
			}
			if ( ! self::draftMatches( $target, $post ) ) {
				return new \WP_Error( 'so_conversion_protection', __( 'WordPress could not keep the draft status and page protection. The copy was discarded.', 'siteorigin-panels' ) );
			}
			if ( ! DraftLanguage::assign( $target, $language ) ) {
				return new \WP_Error( 'so_conversion_language', __( 'The draft could not keep the original language in a separate translation group. The copy was discarded.', 'siteorigin-panels' ) );
			}
			$id        = $post->ID;
			$template  = get_page_template_slug( $id );
			$thumbnail = has_post_thumbnail( $id ) ? get_post_thumbnail_id( $id ) : 0;
			if ( ! $context->current() ) {
				return ReviewedContent::conflict();
			}
			$context->metadata(
				static function () use ( $context, $id, $target, $template, $thumbnail, $restricted ) {
					if ( $template && ! validate_file( $template ) ) {
						update_post_meta( $target, '_wp_page_template', $template );
					}
					if ( $thumbnail && $context->current() ) {
						set_post_thumbnail( $target, $thumbnail );
					}
					if ( $context->current() ) {
						update_post_meta( $target, '_so_converted_from', $id );
					}
					if ( $restricted && $context->current() ) {
						$source                    = (array) get_post_meta( $id, 'siteorigin_premium_meta', true );
						$meta                      = (array) get_post_meta( $target, 'siteorigin_premium_meta', true );
						$meta['toggle_visibility'] = Widgets::clean( $source['toggle_visibility'] ?? array() );
						update_post_meta( $target, 'siteorigin_premium_meta', wp_slash( $meta ) );
					}
				}
			);
			if ( ! $context->current() ) {
				return ReviewedContent::conflict();
			}
			if ( $restricted && ! Audience::document( $target ) ) {
				return new \WP_Error( 'so_conversion_visibility', __( 'The draft could not retain the original page visibility rules.', 'siteorigin-panels' ) );
			}
			$ready = true;
			return $target;
		} finally {
			if ( ! $ready && $context->onSite() ) {
				wp_delete_post( $target, true );
			}
		}
	}

	private static function wrap( string $body ): array {
		$widget = Sources::hasBlocks( $body ) ? 'WP_Widget_Block' : 'WP_Widget_Custom_HTML';
		return array(
			'grids'      => array( array( 'cells' => 1 ) ),
			'grid_cells' => array(
				array(
					'grid'   => 0,
					'weight' => 1,
				),
			),
			'widgets'    => array(
				array(
					'content'     => $body,
					'panels_info' => array(
						'class'     => $widget,
						'grid'      => 0,
						'cell'      => 0,
						'widget_id' => wp_generate_uuid4(),
					),
				),
			),
		);
	}

	private static function inspect( array $doc, array &$warnings, int $depth = 0 ) {
		foreach ( $doc['widgets'] as $widget ) {
			$class = Layout::widgetClass( Layout::info( $widget )['class'] );
			if ( Layout::isBuilderWidget( $class ) ) {
				$nested = Layout::validate( Layout::nested( $widget['panels_data'] ?? null ), true );
				if ( $nested && $depth < Layout::MAX_DEPTH ) {
					self::inspect( $nested, $warnings, $depth + 1 );
				} else {
					$warnings['SiteOrigin_Panels_Widgets_Layout'] = __( 'One of the nested layouts needs to be recovered.', 'siteorigin-panels' );
				}
			} elseif ( ! Widgets::resolve( $class, $widget ) ) {
				/* translators: %s is a WordPress widget class name. */
				$warnings[ $class ] = sprintf( __( 'The widget %s is unavailable. Its settings will be kept in layout formats.', 'siteorigin-panels' ), $class );
			} elseif ( WidgetShortcode::embedded( $widget ) ) {
				$warnings['legacy-shortcode'] = __( 'A SiteOrigin shortcode contains widget settings. The readable copy omits those settings. Keep the layout to preserve the live widget.', 'siteorigin-panels' );
			} elseif ( Widgets::displayClass( $class ) === 'WP_Widget_Block' && PortableBlocks::live( $widget['content'] ?? null ) ) {
				$warnings['live-block'] = PortableBlocks::notice();
			} elseif ( Portable::widget( $class, Widgets::values( $widget ) ) === '' ) {
				/* translators: %s is a WordPress widget class name. */
				$warnings[ $class ] = sprintf( __( 'The widget %s has no static content. Its live output requires the widget plugin.', 'siteorigin-panels' ), $class );
			}
		}
	}

	public static function run( int $id, string $to, bool $inPlace = false, string $expected = '' ) {
		$context = new EditContext();
		$version = $id > 0 && current_user_can( 'edit_post', $id ) ? self::sourceVersion( $id ) : array();
		$plan    = self::describe( $id );
		if ( ! $context->current() ) {
			return ReviewedContent::conflict();
		}
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$unchanged = static function () use ( $context, $version, $id ) {
			return $context->current() && current_user_can( 'edit_post', $id ) &&
				$version === self::sourceVersion( $id ) && $context->current();
		};
		if ( ! $unchanged() ) {
			return ReviewedContent::conflict();
		}
		if ( $expected !== '' && ! hash_equals( $plan['token'], $expected ) ) {
			return new \WP_Error( 'so_conversion_stale', __( 'The page has changed since you reviewed it. Review the latest version first.', 'siteorigin-panels' ) );
		}
		if ( ! isset( $plan['choices'][ $to ] ) ) {
			return new \WP_Error( 'so_conversion_unsupported', __( 'This conversion is unavailable for the selected page.', 'siteorigin-panels' ) );
		}
		if ( self::draftOnly( $to ) && $inPlace ) {
			return new \WP_Error( 'so_recover_draft', __( 'This action requires a separate draft for review.', 'siteorigin-panels' ) );
		}
		if ( $inPlace && function_exists( 'wp_check_post_lock' ) && wp_check_post_lock( $id ) ) {
			return new \WP_Error( 'so_conversion_locked', __( 'Another user is editing this page.', 'siteorigin-panels' ) );
		}
		if ( $to === 'restore' ) {
			return $inPlace ? Documents::restore( $id ) : new \WP_Error( 'so_conversion_restore', __( 'Restore must be applied to the original page.', 'siteorigin-panels' ) );
		}
		if ( $to === 'portable' && $plan['incomplete'] ) {
			return new \WP_Error( 'so_conversion_incomplete', __( 'This document has widgets without a static equivalent. Keep them in a layout instead.', 'siteorigin-panels' ) );
		}
		$post = $plan['post'];
		$type = get_post_type_object( $post->post_type );
		if ( ! $inPlace && ( ! $type || ! current_user_can( $type->cap->create_posts ) ) ) {
			return new \WP_Error( 'so_copy_forbidden', __( 'You cannot create a draft of this post type.', 'siteorigin-panels' ) );
		}
		$data   = $to === 'reconstruct' ? $plan['reconstruction'] : $plan['layout'];
		$copies = in_array( $to, array( 'refresh', 'media' ), true ) ? $plan['copies'] : null;
		if ( 'unplaced' === $to || 'references' === $to ) {
			$review = $plan['placement']->document();
			if ( $review instanceof BlockCopies ) {
				$copies = $review;
			} else {
				$data = $review;
			}
		}
		try {
			if ( $to === 'nested' ) {
				if ( $plan['copies'] ) {
					$copies = new BlockCopies( $plan['state']['content'], Audience::document( $id ), true );
				} else {
					$data = NestedPlacement::recover( $data );
				}
			}
			$original = $plan['source'] === 'content' ? null : $data;
			// Clones and A-to-B conversions must not grant new markup privileges.
			$prepared = $copies ? null : Widgets::prepare( $data, $original, $to === 'reconstruct' || ! current_user_can( 'unfiltered_html' ) );
			if ( $to === 'reconstruct' ) {
				$prepared = StyleFields::forSave( $prepared, true );
			}
		} catch ( \InvalidArgumentException $error ) {
			if ( ! $context->current() ) {
				return ReviewedContent::conflict();
			}
			return new \WP_Error( 'so_conversion_invalid', $error->getMessage() );
		}
		$format = in_array( $to, array( 'refresh', 'nested', 'media' ), true ) ? $plan['source'] : $to;
		if ( in_array( $to, array( 'recover', 'reconstruct', 'unplaced', 'references' ), true ) ) {
			$format = 'builder';
		}
		$restricted = Audience::document( $id );
		$portable   = $to === 'portable' && ! $restricted ? Portable::layout( $prepared ) : '';
		if ( ! $unchanged() ) {
			return ReviewedContent::conflict();
		}
		if ( $to === 'portable' && trim( $portable ) === '' ) {
			return new \WP_Error( 'so_conversion_empty', __( 'There is no readable static content to save.', 'siteorigin-panels' ) );
		}
		$target = $inPlace ? $id : self::createDraft( $post, $plan['language'], $restricted, $context, $unchanged );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$meta   = null;
		$source = null;
		if ( ! $copies && in_array( $format, array( 'builder', 'block' ), true ) ) {
			$source = $plan['source'] === 'block' ? BlockSpans::layoutSource( $plan['state']['content'] ) :
				ClassicMaps::source( $plan['state']['layout'], $plan['state']['maps'] ?? array() );
		}
		if ( $copies ) {
			$body = $copies;
		} elseif ( $format === 'builder' ) {
			$meta = $prepared;
			if ( siteorigin_panels_setting( 'sidebars-emulator' ) && ( $to !== 'refresh' || ! $inPlace ) ) {
				$meta['widgets'] = Sidebars::single()->generate_sidebar_widget_ids( $meta['widgets'], $target );
			}
			$body = new Mirror( $meta );
			if ( $inPlace && $to === 'refresh' ) {
				if ( ! $restricted && ! Audience::contains( $meta ) ) {
					$notice = Portable::refreshNotice( $plan['state']['content'], $body->html( $id ) );
					if ( $notice !== '' ) {
						return new \WP_Error( 'so_conversion_incomplete', $notice );
					}
				}
				// The readable copy can change independently of the source encoding.
				$meta = $plan['state']['layout'];
			}
		} elseif ( $format === 'block' ) {
			$block                        = Blocks::block( $prepared, $plan['attrs'], $restricted );
			$block['attrs']['panelsData'] = ClassicMaps::apply( $prepared, ClassicMaps::capture( $prepared, $source ) );
			$body                         = serialize_block( $block );
		} else {
			$body = $portable;
		}
		if ( ! $inPlace ) {
			$draftBody = $body instanceof Mirror ? $body->html( $target ) : ( $copies ? $copies->html() : $body );
		}
		$maps   = ClassicMaps::capture( $meta, $source );
		$result = $unchanged() ? Documents::write( $target, $meta, $body, $inPlace, $format === 'block', false, $maps ) : ReviewedContent::conflict();
		if ( ! $context->current() || ( ! $inPlace && ! $unchanged() ) ) {
			$result = ReviewedContent::conflict();
		}
		if ( ! $inPlace && ! is_wp_error( $result ) ) {
			$stored = Documents::read( $target );
			if ( $stored['content'] !== $draftBody || ! LayoutValues::sameStored( $stored['layout'], $meta ?? '' ) ) {
				$result = new \WP_Error( 'so_conversion_filtered', __( 'Another save operation changed the conversion draft. The draft was discarded and the source page was kept.', 'siteorigin-panels' ) );
			}
		}
		if ( ! $inPlace && ! is_wp_error( $result ) && ! self::draftMatches( $target, $post ) ) {
			$result = new \WP_Error( 'so_conversion_protection', __( 'WordPress could not keep the draft status and page protection. The copy was discarded.', 'siteorigin-panels' ) );
		}
		if ( ! $inPlace && ! is_wp_error( $result ) && ! DraftLanguage::matches( $target, $plan['language'] ) ) {
			$result = new \WP_Error( 'so_conversion_language', __( 'The draft could not keep the original language in a separate translation group. The copy was discarded.', 'siteorigin-panels' ) );
		}
		if ( is_wp_error( $result ) && ! $inPlace && $context->onSite() ) {
			try {
				wp_delete_post( $target, true );
			} finally {
				$context->onSite();
			}
		} elseif ( ! is_wp_error( $result ) && $context->current() ) {
			try {
				do_action( 'siteorigin_panels_converted', $target, $id, $to );
			} finally {
				$context->onSite();
			}
		}
		return $result;
	}
}
