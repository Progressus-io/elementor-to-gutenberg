<?php
/**
 * Widget handler for Elementor heading widget.
 *
 * @package Progressus\BlockShift
 */

namespace Progressus\BlockShift\Admin\Widget;

use Progressus\BlockShift\Admin\Helper\Alignment_Helper;
use Progressus\BlockShift\Admin\Helper\Block_Builder;
use Progressus\BlockShift\Admin\Helper\Block_Output_Builder;
use Progressus\BlockShift\Admin\Helper\Html_Attribute_Builder;
use Progressus\BlockShift\Admin\Helper\Style_Parser;
use Progressus\BlockShift\Admin\Widget_Handler_Interface;

use function esc_html;

use function wp_kses_post;

defined( 'ABSPATH' ) || exit;

/**
 * Widget handler for Elementor heading widget.
 */
class Heading_Widget_Handler implements Widget_Handler_Interface {

	/**
	 * Handle Elementor heading widget.
	 *
	 * @param array $element Elementor element data.
	 *
	 * @return string
	 */
	public function handle( array $element ): string {
		$settings = isset( $element['settings'] ) && is_array( $element['settings'] ) ? $element['settings'] : array();

		$title = isset( $settings['title'] ) ? (string) $settings['title'] : '';
		if ( '' === $title ) {
			return '';
		}

		$header_size = isset( $settings['header_size'] ) ? (string) $settings['header_size'] : 'h2';
		$is_heading  = 1 === preg_match( '/^h[1-6]$/', $header_size );
		$level       = $is_heading ? (int) substr( $header_size, 1 ) : 0;

		$align         = Alignment_Helper::detect_alignment( $settings, array( 'align' ) );
		$align_payload = Alignment_Helper::build_text_alignment_payload( $align );

		$attrs = array(
			'className' => $is_heading ? 'wp-block-heading' : 'wp-block-paragraph',
		);

		if ( $is_heading ) {
			$attrs['level'] = $level;
		}

		$unique_class       = Style_Parser::get_element_unique_class( $element );
		$widget_class_chain = Style_Parser::get_element_widget_class_string( $element );

		if ( '' !== $widget_class_chain ) {
			$attrs['className'] .= ' ' . $widget_class_chain;
		}

		if ( ! empty( $align_payload['attributes'] ) ) {
			$attrs = array_merge( $attrs, $align_payload['attributes'] );
		}

		$this->register_heading_external_styles( $unique_class, $settings, $is_heading ? 'wp-block-heading' : 'wp-block-paragraph' );

		$title_html = $this->wrap_in_link( wp_kses_post( $title ), $settings['link'] ?? null );

		if ( ! $is_heading ) {
			return Block_Builder::build_prepared(
				'paragraph',
				$attrs,
				static function ( array $prepared_attrs ) use ( $title_html ): string {
					$classes = array( 'wp-block-paragraph' );

					if ( isset( $prepared_attrs['textAlign'] ) && is_string( $prepared_attrs['textAlign'] ) && '' !== $prepared_attrs['textAlign'] ) {
						$classes[] = 'has-text-align-' . Style_Parser::clean_class( (string) $prepared_attrs['textAlign'] );
					}

					if ( isset( $prepared_attrs['className'] ) && is_string( $prepared_attrs['className'] ) && '' !== trim( $prepared_attrs['className'] ) ) {
						$parts = preg_split( '/\s+/', trim( $prepared_attrs['className'] ) );
						if ( is_array( $parts ) ) {
							foreach ( $parts as $part ) {
								$clean = Style_Parser::clean_class( (string) $part );
								if ( '' !== $clean ) {
									$classes[] = $clean;
								}
							}
						}
					}

					$inner_attrs = array(
						'class' => implode( ' ', array_values( array_unique( array_filter( $classes ) ) ) ),
					);

					if ( isset( $prepared_attrs['anchor'] ) && is_string( $prepared_attrs['anchor'] ) && '' !== $prepared_attrs['anchor'] ) {
						$inner_attrs['id'] = (string) $prepared_attrs['anchor'];
					}

					return sprintf(
						'<p %2$s>%1$s</p>',
						$title_html,
						Html_Attribute_Builder::build( $inner_attrs )
					);
				}
			);
		}

		return Block_Builder::build_prepared(
			'heading',
			$attrs,
			static function ( array $prepared_attrs ) use ( $header_size, $title_html ): string {
				$classes = array( 'wp-block-heading' );

				if ( isset( $prepared_attrs['textAlign'] ) && is_string( $prepared_attrs['textAlign'] ) && '' !== $prepared_attrs['textAlign'] ) {
					$classes[] = 'has-text-align-' . Style_Parser::clean_class( (string) $prepared_attrs['textAlign'] );
				}

				if ( isset( $prepared_attrs['className'] ) && is_string( $prepared_attrs['className'] ) && '' !== trim( $prepared_attrs['className'] ) ) {
					$parts = preg_split( '/\s+/', trim( $prepared_attrs['className'] ) );
					if ( is_array( $parts ) ) {
						foreach ( $parts as $part ) {
							$clean = Style_Parser::clean_class( (string) $part );
							if ( '' !== $clean ) {
								$classes[] = $clean;
							}
						}
					}
				}

				$inner_attrs = array(
					'class' => implode( ' ', array_values( array_unique( array_filter( $classes ) ) ) ),
				);

				if ( isset( $prepared_attrs['anchor'] ) && is_string( $prepared_attrs['anchor'] ) && '' !== $prepared_attrs['anchor'] ) {
					$inner_attrs['id'] = (string) $prepared_attrs['anchor'];
				}

				return sprintf(
					'<%1$s %3$s>%2$s</%1$s>',
					$header_size,
					$title_html,
					Html_Attribute_Builder::build( $inner_attrs )
				);
			}
		);
	}

	/**
	 * Wrap the heading text in the link the widget sets, if any.
	 *
	 * @param string $title_html The sanitized heading text.
	 * @param mixed  $link       The Elementor link setting.
	 *
	 * @return string The heading text, linked when the widget has a URL.
	 */
	private function wrap_in_link( string $title_html, $link ): string {
		$url = is_array( $link ) ? esc_url_raw( trim( (string) ( $link['url'] ?? '' ) ) ) : '';
		if ( '' === $url ) {
			return $title_html;
		}

		$link_attrs = array( 'href' => $url );
		$rel        = array();

		if ( ! empty( $link['is_external'] ) ) {
			$link_attrs['target'] = '_blank';
			$rel[]                = 'noopener';
		}

		if ( ! empty( $link['nofollow'] ) ) {
			$rel[] = 'nofollow';
		}

		if ( ! empty( $rel ) ) {
			$link_attrs['rel'] = implode( ' ', $rel );
		}

		return sprintf( '<a %1$s>%2$s</a>', Html_Attribute_Builder::build( $link_attrs ), $title_html );
	}

	/**
	 * Register per-element heading typography and color rules.
	 *
	 * @param string $element_class Element CSS class.
	 * @param array $settings Widget settings.
	 *
	 * @return void
	 */
	private function register_heading_external_styles( string $element_class, array $settings, string $block_class ): void {
		if ( '' === $element_class ) {
			return;
		}

		$collector = Block_Output_Builder::get_collector();
		if ( null === $collector ) {
			return;
		}

		$selector   = '.' . $element_class . '.' . $block_class . ', .' . $element_class . ' .' . $block_class;
		$typography = Style_Parser::extract_typography_css_rules( $settings );
		$base_rules = isset( $typography['base'] ) && is_array( $typography['base'] ) ? $typography['base'] : array();

		$collector->add_font_usage(
			(string) ( $typography['font_family'] ?? '' ),
			(string) ( $base_rules['font-weight'] ?? '' ),
			(string) ( $base_rules['font-style'] ?? '' )
		);

		$color_data = Style_Parser::extract_text_color_css_value( $settings, 'title_color' );
		if ( '' !== $color_data['color'] ) {
			$base_rules['color'] = $color_data['color'];
		} elseif ( false === $color_data['safe'] ) {
			$collector->record_conversion( 'heading', 'unsafe-color-omitted', array( 'value' => (string) ( $settings['title_color'] ?? '' ) ) );
		}

		$base_rules = array_merge( $base_rules, Style_Parser::get_widget_box_spacing_rules( $settings ) );

		if ( ! empty( $base_rules ) ) {
			$collector->register_rule( $selector, $base_rules, 'widget-heading-base' );
		}

		$tablet = isset( $typography['tablet'] ) && is_array( $typography['tablet'] ) ? $typography['tablet'] : array();
		$mobile = isset( $typography['mobile'] ) && is_array( $typography['mobile'] ) ? $typography['mobile'] : array();
		$tablet = array_merge( $tablet, Style_Parser::get_widget_box_spacing_rules( $settings, '_tablet' ) );
		$mobile = array_merge( $mobile, Style_Parser::get_widget_box_spacing_rules( $settings, '_mobile' ) );

		if ( ! empty( $tablet ) ) {
			$collector->register_media_rule( '(max-width: ' . (string) Style_Parser::BREAKPOINT_TABLET_MAX . 'px)', $selector, $tablet, 'widget-heading-tablet' );
		}

		if ( ! empty( $mobile ) ) {
			$collector->register_media_rule( '(max-width: ' . (string) Style_Parser::BREAKPOINT_MOBILE_MAX . 'px)', $selector, $mobile, 'widget-heading-mobile' );
		}

		$devices = array(
			''        => '',
			'_tablet' => '(max-width: ' . (string) Style_Parser::BREAKPOINT_TABLET_MAX . 'px)',
			'_mobile' => '(max-width: ' . (string) Style_Parser::BREAKPOINT_MOBILE_MAX . 'px)',
		);

		foreach ( $devices as $suffix => $media ) {
			$negative = Style_Parser::get_widget_box_spacing_rules( $settings, $suffix, true );
			if ( empty( $negative ) ) {
				continue;
			}

			if ( '' === $media ) {
				$collector->register_rule( '.is-layout-flex > .' . $element_class, $negative, 'widget-heading-flex-margin' );
			} else {
				$collector->register_media_rule( $media, '.is-layout-flex > .' . $element_class, $negative, 'widget-heading-flex-margin' . $suffix );
			}
		}
	}
}
