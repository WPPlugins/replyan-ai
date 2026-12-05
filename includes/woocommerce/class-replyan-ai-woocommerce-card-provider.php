<?php
/**
 * WooCommerce In-Chat Product Cards Provider.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Replyan_AI_WooCommerce_Card_Provider {

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'replyan_ai_parse_response', array( $this, 'parse_product_cards_in_response' ), 20, 3 );
		// The chat's product cards post here (?wc-ajax=replyan_ai_add_to_cart). This used to be a
		// global woocommerce_add_to_cart_product_id filter, which changed every add-to-cart
		// request on the site.
		add_action( 'wc_ajax_replyan_ai_add_to_cart', array( $this, 'ajax_add_to_cart' ) );
	}

	/**
	 * Add-to-cart for the chat's product cards.
	 *
	 * Works like WooCommerce's own ?wc-ajax=add_to_cart, which the cards used before, but it
	 * also takes the attribute values the visitor picked. WooCommerce's endpoint ignores
	 * them, so a variation with an "Any ..." attribute could not be added from the chat.
	 * Like WooCommerce's endpoint it has no nonce: it only changes the visitor's own cart.
	 *
	 * Sends WooCommerce's cart fragments on success, or { error, message, product_url }.
	 */
	public function ajax_add_to_cart(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$product_id   = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
		$variation_id = isset( $_POST['variation_id'] ) ? absint( $_POST['variation_id'] ) : 0;
		$quantity     = empty( $_POST['quantity'] ) ? 1 : wc_stock_amount( wp_unslash( $_POST['quantity'] ) );
		$attributes   = array();
		foreach ( $_POST as $key => $value ) {
			if ( is_string( $key ) && 0 === strpos( $key, 'attribute_' ) && is_scalar( $value ) ) {
				$attributes[ sanitize_title( wp_unslash( $key ) ) ] = wc_clean( wp_unslash( (string) $value ) );
			}
		}
		// phpcs:enable

		$result = $this->add_to_cart( $product_id, $variation_id, $quantity, $attributes );

		if ( $result['added'] ) {
			do_action( 'woocommerce_ajax_added_to_cart', $result['product_id'] );
			if ( 'yes' === get_option( 'woocommerce_cart_redirect_after_add' ) ) {
				wc_add_to_cart_message( array( $result['product_id'] => $quantity ), true );
			}
			WC_AJAX::get_refreshed_fragments(); // Sends JSON and exits.
			return;
		}

		wp_send_json(
			array(
				'error'       => true,
				'message'     => $result['message'],
				'product_url' => apply_filters( 'woocommerce_cart_redirect_after_error', get_permalink( $result['product_id'] ), $result['product_id'] ),
			)
		);
	}

	/**
	 * Add a product or variation to the cart.
	 *
	 * @param int   $product_id   The product, or the variation's parent. The variation's own ID is accepted too.
	 * @param int   $variation_id The variation, or 0 for a simple product.
	 * @param float $quantity     Quantity.
	 * @param array $attributes   Posted values, keyed attribute_{name}. Used only for the
	 *                            variation's "Any ..." attributes; the others are fixed.
	 * @return array { added: bool, product_id: int, message: string }
	 */
	public function add_to_cart( int $product_id, int $variation_id, $quantity, array $attributes ): array {
		$variation = array();

		if ( $variation_id ) {
			$variation_product = wc_get_product( $variation_id );
			if ( ! $variation_product || ! $variation_product->is_type( 'variation' ) ) {
				return array( 'added' => false, 'product_id' => $product_id, 'message' => __( 'This product option is no longer available.', 'replyan-ai' ) );
			}
			$parent_id = $variation_product->get_parent_id();
			if ( $product_id && $product_id !== $parent_id && $product_id !== $variation_id ) {
				return array( 'added' => false, 'product_id' => $product_id, 'message' => __( 'This product option is no longer available.', 'replyan-ai' ) );
			}
			$product_id = $parent_id;

			foreach ( $variation_product->get_variation_attributes() as $key => $value ) {
				// An empty value is an "Any ..." attribute: the visitor's choice fills it.
				$variation[ $key ] = '' !== $value ? $value : ( $attributes[ $key ] ?? '' );
			}
		}

		$product = wc_get_product( $product_id );
		if ( ! $product || 'publish' !== get_post_status( $product_id ) ) {
			return array( 'added' => false, 'product_id' => $product_id, 'message' => __( 'This product is not available.', 'replyan-ai' ) );
		}

		$errors_before = count( wc_get_notices( 'error' ) );

		$passed = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, $quantity, $variation_id, $variation );
		$added  = $passed && false !== WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $variation );

		if ( $added ) {
			return array( 'added' => true, 'product_id' => $product_id, 'message' => '' );
		}

		// WooCommerce explains the failure in error notices. Return the ones this request added
		// to the chat, instead of leaving them to appear on the next page the visitor opens.
		$notices  = wc_get_notices();
		$errors   = isset( $notices['error'] ) ? (array) $notices['error'] : array();
		$messages = array();
		foreach ( array_slice( $errors, $errors_before ) as $notice ) {
			$messages[] = wp_strip_all_tags( is_array( $notice ) ? ( $notice['notice'] ?? '' ) : (string) $notice );
		}
		$notices['error'] = array_slice( $errors, 0, $errors_before );
		if ( empty( $notices['error'] ) ) {
			unset( $notices['error'] );
		}
		wc_set_notices( $notices );

		return array(
			'added'      => false,
			'product_id' => $product_id,
			'message'    => $messages ? implode( ' ', array_filter( $messages ) ) : __( 'Could not add this product to the cart.', 'replyan-ai' ),
		);
	}

	/**
	 * Detect <wc-products ids="..."> tag in AI response, fetch product details,
	 * and inject enriched JSON data block for the React frontend widget.
	 *
	 * @param string $reply      Raw response from AI.
	 * @param string $session_id Session identifier.
	 * @param array  $context    Request context.
	 * @return string
	 */
	public function parse_product_cards_in_response( string $reply, string $session_id = '', array $context = array() ): string {
		// 1. Explicit <wc-products ids="..."> tag from AI
		if ( false !== stripos( $reply, '<wc-products' ) ) {
			$pattern = '/<wc-products\s+ids=["\']([^"\']+)["\']\s*\/?>/i';

			$reply = preg_replace_callback( $pattern, function ( $matches ) {
				$raw_ids = $matches[1] ?? '';
				$clean   = trim( str_replace( array( '[', ']', ' ', '"', '\'' ), '', $raw_ids ) );
				if ( empty( $clean ) ) {
					return '';
				}

				$id_strings  = explode( ',', $clean );
				$product_ids = array_filter( array_map( 'absint', $id_strings ) );

				if ( empty( $product_ids ) ) {
					return '';
				}

				$products = $this->get_products_card_data( $product_ids );
				if ( empty( $products ) ) {
					return '';
				}

				return "\n\n:::wc_products_data:" . wp_json_encode( array( 'products' => $products ) ) . ":::\n\n";
			}, $reply );

			return $reply;
		}

		// Prevent duplicate injection if already formatted
		if ( false !== strpos( $reply, ':::wc_products_data:' ) ) {
			return $reply;
		}

		// 2. Intelligent Auto-Detection Fallback
		// If the AI didn't explicitly write the tag, but discussed or linked WooCommerce products:
		if ( ! class_exists( 'WooCommerce' ) ) {
			return $reply;
		}

		$detected_ids = array();

		// A. Check for product URLs in the reply (e.g. [here](http://localhost/zelo/product/belt/))
		if ( preg_match_all( '#https?://[^\s()"\'>]+/product/[^\s()"\'>]+/?#i', $reply, $url_matches ) ) {
			foreach ( $url_matches[0] as $raw_url ) {
				$pid = url_to_postid( $raw_url );
				if ( $pid && 'product' === get_post_type( $pid ) ) {
					$detected_ids[] = (int) $pid;
				}
			}
		}

		// B. If no direct URL, check if WooCommerce products were retrieved in the RAG context
		if ( empty( $detected_ids ) && class_exists( 'Replyan_AI_Context_Awareness' ) && ! empty( Replyan_AI_Context_Awareness::$last_retrieved_product_ids ) ) {
			$retrieved = Replyan_AI_Context_Awareness::$last_retrieved_product_ids;
			foreach ( $retrieved as $pid ) {
				$prod = wc_get_product( $pid );
				if ( $prod && false !== stripos( $reply, $prod->get_name() ) ) {
					$detected_ids[] = (int) $pid;
				}
			}
		}

		if ( ! empty( $detected_ids ) ) {
			$products = $this->get_products_card_data( $detected_ids );
			if ( ! empty( $products ) ) {
				$reply .= "\n\n:::wc_products_data:" . wp_json_encode( array( 'products' => $products ) ) . ":::\n\n";
			}
		}

		return $reply;
	}

	/**
	 * Extract product data, images, prices, and available in-stock variations.
	 *
	 * @param array $product_ids Array of numerical WooCommerce product IDs.
	 * @return array
	 */
	public function get_products_card_data( array $product_ids ): array {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return array();
		}

		$results = array();
		// Cap at 4 products per message to keep chat UI lightweight and responsive
		$product_ids = array_slice( array_unique( $product_ids ), 0, 4 );

		foreach ( $product_ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product || ! $product->exists() || 'publish' !== $product->get_status() ) {
				continue;
			}

			$post_id   = $product->get_id();
			$image_id  = $product->get_image_id();
			$image_url = $image_id ? wp_get_attachment_image_url( $image_id, 'medium' ) : '';
			if ( empty( $image_url ) && function_exists( 'wc_placeholder_img_src' ) ) {
				$image_url = wc_placeholder_img_src( 'medium' );
			}

			// Format clean price
			$price_html = $this->format_clean_price( $product );

			$item = array(
				'id'          => $post_id,
				'name'        => $product->get_name(),
				'permalink'   => $product->get_permalink(),
				'image'       => $image_url,
				'price_html'  => $price_html,
				'type'        => $product->get_type(),
				'is_variable' => $product->is_type( 'variable' ),
				'in_stock'    => $product->is_in_stock(),
				'attributes'  => array(),
				'variations'  => array(),
			);

			// Extract variations data for Variable Products
			if ( $product->is_type( 'variable' ) ) {
				$var_data = $this->extract_variable_product_data( $product );
				$item['attributes'] = $var_data['attributes'];
				$item['variations'] = $var_data['variations'];

				// If no variations are in stock, mark entire card out of stock
				if ( empty( $var_data['variations'] ) ) {
					$item['in_stock'] = false;
				}
			}

			$results[] = $item;
		}

		return $results;
	}

	/**
	 * Extract attribute taxonomies and in-stock variations for a variable product.
	 *
	 * @param WC_Product_Variable $product Variable product instance.
	 * @return array
	 */
	private function extract_variable_product_data( $product ): array {
		$attributes_out = array();
		$variations_out = array();

		// 1. Extract attribute options
		$var_attributes = $product->get_variation_attributes();
		foreach ( $var_attributes as $taxonomy => $options ) {
			$clean_tax = str_replace( 'attribute_', '', $taxonomy );
			$label     = wc_attribute_label( $clean_tax, $product );
			if ( strtolower( $label ) === $label ) {
				$label = ucfirst( $label );
			}

			$terms_data = array();
			foreach ( $options as $option_slug ) {
				$term_name = $option_slug;
				if ( taxonomy_exists( $clean_tax ) ) {
					$term = get_term_by( 'slug', $option_slug, $clean_tax );
					if ( $term && ! is_wp_error( $term ) ) {
						$term_name = $term->name;
					}
				}
				$terms_data[] = array(
					'slug' => (string) $option_slug,
					'name' => (string) $term_name,
				);
			}

			$attributes_out[] = array(
				'id'      => 'attribute_' . sanitize_title( $clean_tax ),
				'name'    => $label,
				'options' => $terms_data,
			);
		}

		// 2. Extract in-stock variations
		$children_ids = $product->get_children();
		foreach ( $children_ids as $var_id ) {
			$variation = wc_get_product( $var_id );
			if ( ! $variation || ! $variation->exists() || 'publish' !== $variation->get_status() ) {
				continue;
			}

			// Only in-stock variations
			if ( ! $variation->is_in_stock() || 'outofstock' === $variation->get_stock_status() ) {
				continue;
			}

			$var_img_id = $variation->get_image_id();
			$var_image  = $var_img_id ? wp_get_attachment_image_url( $var_img_id, 'medium' ) : '';

			// Build standardized attribute map (e.g. 'attribute_pa_color' => 'blue')
			$var_attrs = array();
			foreach ( $variation->get_attributes() as $k => $v ) {
				$attr_key = 0 === strpos( $k, 'attribute_' ) ? $k : 'attribute_' . $k;
				$var_attrs[ $attr_key ] = (string) $v;
			}

			$var_price_html = html_entity_decode( wp_strip_all_tags( wc_price( $variation->get_price() ) ), ENT_QUOTES, 'UTF-8' );

			$variations_out[] = array(
				'variation_id' => $variation->get_id(),
				'attributes'   => $var_attrs,
				'price_html'   => $var_price_html,
				'raw_price'    => (float) $variation->get_price(),
				'image'        => $var_image,
				'in_stock'     => true,
			);
		}

		return array(
			'attributes' => $attributes_out,
			'variations' => $variations_out,
		);
	}

	/**
	 * Cleanly format product price for card display without screen-reader duplicates.
	 *
	 * @param WC_Product $product Product instance.
	 * @return string
	 */
	private function format_clean_price( $product ): string {
		if ( $product->is_type( 'variable' ) ) {
			$min = $product->get_variation_price( 'min', true );
			$max = $product->get_variation_price( 'max', true );
			if ( '' !== $min && '' !== $max ) {
				if ( (float) $min === (float) $max ) {
					return html_entity_decode( wp_strip_all_tags( wc_price( $min ) ), ENT_QUOTES, 'UTF-8' );
				}
				return html_entity_decode( wp_strip_all_tags( wc_price( $min ) . ' – ' . wc_price( $max ) ), ENT_QUOTES, 'UTF-8' );
			}
		}

		$price = $product->get_price();
		if ( '' !== $price ) {
			return html_entity_decode( wp_strip_all_tags( wc_price( $price ) ), ENT_QUOTES, 'UTF-8' );
		}

		$raw_html   = $product->get_price_html();
		$clean_html = preg_replace( '/<span class=["\']screen-reader-text["\'][^>]*>.*?<\/span>/is', '', $raw_html );
		return html_entity_decode( wp_strip_all_tags( $clean_html ), ENT_QUOTES, 'UTF-8' );
	}
}

