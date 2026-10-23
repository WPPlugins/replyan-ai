<?php
/**
 * Provider for WooCommerce Products.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Replyan_AI_Product_Source_Provider implements Replyan_AI_Source_Provider_Interface {
	public function getDocuments(): array {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return array();
		}

		$settings         = Replyan_AI_Settings::get();
		$index_permalinks = ! isset( $settings['index_permalinks'] ) || '0' !== (string) $settings['index_permalinks'];

		$products = wc_get_products( array(
			'status' => 'publish',
			'limit'  => -1,
		) );

		$documents = array();
		foreach ( $products as $product ) {
			$post_id = $product->get_id();
			$url     = $product->get_permalink();
			
			$content_blocks = array();
			
			// Basic Info & Link
			$content_blocks[] = 'Product ID: ' . $post_id;
			$content_blocks[] = 'Product: ' . $product->get_name();
			$content_blocks[] = 'Type: ' . $this->get_product_type_label( $product );

			if ( $index_permalinks && $url ) {
				$content_blocks[] = 'Product URL: ' . $url;
			}
			
			// Price (with range support for Variable Products)
			if ( $product->is_type( 'variable' ) ) {
				$min_price = $product->get_variation_price( 'min', true );
				$max_price = $product->get_variation_price( 'max', true );
				if ( '' !== $min_price && '' !== $max_price ) {
					if ( (float) $min_price !== (float) $max_price ) {
						$price_string = 'Price Range: ' . $this->format_price( $min_price ) . ' – ' . $this->format_price( $max_price );
					} else {
						$price_string = 'Price: ' . $this->format_price( $min_price );
					}

					if ( $product->is_on_sale() ) {
						$min_reg = $product->get_variation_regular_price( 'min', true );
						$max_reg = $product->get_variation_regular_price( 'max', true );
						if ( (float) $min_reg !== (float) $max_reg ) {
							$price_string .= ' (Regular Price Range: ' . $this->format_price( $min_reg ) . ' – ' . $this->format_price( $max_reg ) . ')';
						} else {
							$price_string .= ' (Regular: ' . $this->format_price( $min_reg ) . ')';
						}
					}
					$content_blocks[] = $price_string;
				}
			} else {
				$price_string = 'Price: ' . $this->format_price( $product->get_price() );
				if ( $product->is_on_sale() ) {
					$price_string .= ' (Regular: ' . $this->format_price( $product->get_regular_price() ) . ', Sale: ' . $this->format_price( $product->get_sale_price() ) . ')';
				}
				$content_blocks[] = $price_string;
			}
			
			// SKU
			if ( $product->get_sku() ) {
				$content_blocks[] = 'SKU: ' . $product->get_sku();
			}
			
			// Stock
			$stock_status = $product->get_stock_status();
			$stock_label  = 'In Stock';
			if ( 'outofstock' === $stock_status || ! $product->is_in_stock() ) {
				$stock_label = 'Out of Stock (Currently Unavailable)';
			} elseif ( 'onbackorder' === $stock_status ) {
				$stock_label = 'On Backorder';
			}
			$stock_string = 'Stock: ' . $stock_label;
			if ( $product->managing_stock() && null !== $product->get_stock_quantity() ) {
				$stock_string .= ' (' . $product->get_stock_quantity() . ' available)';
			}
			$content_blocks[] = $stock_string;

			// External / Affiliate Details
			if ( $product->is_type( 'external' ) ) {
				if ( method_exists( $product, 'get_product_url' ) && $product->get_product_url() ) {
					$content_blocks[] = 'External Buy URL: ' . $product->get_product_url();
				}
				if ( method_exists( $product, 'get_button_text' ) && $product->get_button_text() ) {
					$content_blocks[] = 'Button Text: ' . $product->get_button_text();
				}
			}

			// Grouped Product Details
			if ( $product->is_type( 'grouped' ) ) {
				$children_ids = $product->get_children();
				if ( ! empty( $children_ids ) ) {
					$child_titles = array();
					foreach ( $children_ids as $child_id ) {
						$child = wc_get_product( $child_id );
						if ( $child ) {
							$child_price    = $this->format_price( $child->get_price() );
							$child_titles[] = $child->get_name() . ' (' . $child_price . ')';
						}
					}
					if ( ! empty( $child_titles ) ) {
						$content_blocks[] = 'Included Products: ' . implode( ', ', $child_titles );
					}
				}
			}

			// Virtual / Downloadable
			if ( $product->is_virtual() ) {
				$content_blocks[] = 'Virtual / Digital: Yes';
			}
			if ( $product->is_downloadable() ) {
				$content_blocks[] = 'Downloadable: Yes';
			}
			
			// Weight & Dimensions
			if ( $product->has_weight() && '' !== trim( (string) $product->get_weight() ) ) {
				$content_blocks[] = 'Weight: ' . $product->get_weight() . ' ' . get_option( 'woocommerce_weight_unit' );
			}
			if ( $product->has_dimensions() && '' !== trim( (string) $product->get_dimensions() ) ) {
				$content_blocks[] = 'Dimensions: ' . $product->get_dimensions();
			}
			
			// Categories
			$categories = wc_get_product_category_list( $post_id, ', ' );
			if ( $categories ) {
				$content_blocks[] = 'Categories: ' . wp_strip_all_tags( $categories );
			}
			
			// Tags
			$tags = wc_get_product_tag_list( $post_id, ', ' );
			if ( $tags ) {
				$content_blocks[] = 'Tags: ' . wp_strip_all_tags( $tags );
			}
			
			// Attributes (Exclude attributes used for variations on variable products to avoid phantom options)
			$attributes = $product->get_attributes();
			if ( ! empty( $attributes ) ) {
				$attr_strings = array();
				foreach ( $attributes as $attribute ) {
					// If this is a variable product and the attribute is used for variations,
					// skip it here to avoid phantom attribute values that have no real variations.
					if ( $product->is_type( 'variable' ) && method_exists( $attribute, 'get_variation' ) && $attribute->get_variation() ) {
						continue;
					}

					$name = wc_attribute_label( $attribute->get_name(), $product );
					if ( $attribute->is_taxonomy() ) {
						$terms = wc_get_product_terms( $post_id, $attribute->get_name(), array( 'fields' => 'names' ) );
						if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
							$attr_strings[] = $name . ': ' . implode( ', ', $terms );
						}
					} else {
						$options = $attribute->get_options();
						if ( ! empty( $options ) ) {
							$attr_strings[] = $name . ': ' . implode( ', ', $options );
						}
					}
				}
				if ( ! empty( $attr_strings ) ) {
					$content_blocks[] = 'Attributes: ' . implode( ' | ', $attr_strings );
				}
			}

			// Variations Block for Variable Products
			if ( $product->is_type( 'variable' ) ) {
				$variation_lines = $this->get_variations_summary( $product );
				if ( ! empty( $variation_lines ) ) {
					$content_blocks[] = "\n[Variations]\n" . implode( "\n", $variation_lines );
				} else {
					$content_blocks[] = "\n[Variations]\nNo variations currently in stock.";
				}
			}

			// Linked Products (Upsells)
			$upsell_ids = $product->get_upsell_ids();
			if ( ! empty( $upsell_ids ) ) {
				$upsell_names = array();
				foreach ( array_slice( $upsell_ids, 0, 5 ) as $uid ) {
					$up = wc_get_product( $uid );
					if ( $up ) {
						$upsell_names[] = $up->get_name();
					}
				}
				if ( ! empty( $upsell_names ) ) {
					$content_blocks[] = 'Recommended Add-ons: ' . implode( ', ', $upsell_names );
				}
			}

			// Short Description
			$short_desc = $product->get_short_description();
			if ( $short_desc ) {
				$content_blocks[] = "\n[Short Description]\n" . wp_strip_all_tags( strip_shortcodes( $short_desc ) );
			}

			// Full Description
			$full_desc = $product->get_description();
			if ( $full_desc ) {
				$content_blocks[] = "\n[Full Description]\n" . wp_strip_all_tags( strip_shortcodes( $full_desc ) );
			}

			$final_content = implode( "\n", $content_blocks );

			$documents[] = array(
				'source_type' => 'product',
				'source_id'   => $post_id,
				'title'       => $product->get_name(),
				'url'         => $product->get_permalink(),
				'content'     => trim( $final_content ),
				'modified_at' => $product->get_date_modified() ? $product->get_date_modified()->date( 'Y-m-d H:i:s' ) : current_time( 'mysql' ),
			);
		}

		return $documents;
	}

	/**
	 * Get readable label for product type.
	 *
	 * @param WC_Product $product Product instance.
	 * @return string
	 */
	private function get_product_type_label( $product ): string {
		switch ( $product->get_type() ) {
			case 'variable':
				return 'Variable Product';
			case 'simple':
				return 'Simple Product';
			case 'grouped':
				return 'Grouped Product';
			case 'external':
				return 'External/Affiliate Product';
			default:
				return ucfirst( (string) $product->get_type() ) . ' Product';
		}
	}

	/**
	 * Generate a compact summary of variations for a variable product.
	 *
	 * @param WC_Product_Variable $product Variable product instance.
	 * @param int                 $max     Maximum variations to list before truncating.
	 * @return array
	 */
	private function get_variations_summary( $product, int $max = 25 ): array {
		$variation_ids = $product->get_children();
		if ( empty( $variation_ids ) ) {
			return array();
		}

		$lines = array();
		$count = 0;

		foreach ( $variation_ids as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation || ! $variation->exists() || 'publish' !== $variation->get_status() ) {
				continue;
			}

			// Only include in-stock variations
			if ( ! $variation->is_in_stock() || 'outofstock' === $variation->get_stock_status() ) {
				continue;
			}

			if ( $count >= $max ) {
				$remaining = count( $variation_ids ) - $count;
				$lines[]   = '• ... and ' . $remaining . ' more variations available on the store.';
				break;
			}

			// Format variation attributes
			$var_attributes = $variation->get_attributes();
			$attr_parts     = array();
			if ( ! empty( $var_attributes ) ) {
				foreach ( $var_attributes as $taxonomy => $term_slug ) {
					if ( empty( $term_slug ) ) {
						continue;
					}
					$clean_taxonomy = str_replace( 'attribute_', '', $taxonomy );
					$attr_label     = wc_attribute_label( $clean_taxonomy, $product );
					if ( strtolower( $attr_label ) === $attr_label ) {
						$attr_label = ucfirst( $attr_label );
					}

					if ( taxonomy_exists( $clean_taxonomy ) ) {
						$term      = get_term_by( 'slug', $term_slug, $clean_taxonomy );
						$term_name = $term && ! is_wp_error( $term ) ? $term->name : $term_slug;
					} else {
						$term_name = $term_slug;
					}

					$attr_parts[] = $attr_label . ': ' . $term_name;
				}
			}
			$attr_string = ! empty( $attr_parts ) ? implode( ', ', $attr_parts ) : 'Variation #' . $variation_id;

			// Price
			$var_price = $this->format_price( $variation->get_price() );
			if ( $variation->is_on_sale() ) {
				$var_price .= ' (Regular: ' . $this->format_price( $variation->get_regular_price() ) . ')';
			}

			$lines[] = '• ' . $attr_string . ' | Price: ' . $var_price;
			$count++;
		}

		return $lines;
	}

	/**
	 * Cleanly format price string without raw HTML entities.
	 *
	 * @param float|string $price Raw price.
	 * @return string
	 */
	private function format_price( $price ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $price ) ), ENT_QUOTES, 'UTF-8' );
	}
}
