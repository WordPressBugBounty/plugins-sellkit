<?php

namespace Sellkit\Funnel\Steps;

use Sellkit\Funnel\Analytics\Data_Updater;
use Sellkit\Funnel\Contacts\Base_Contacts;
use Sellkit\Database;
use Sellkit_Funnel;
use Sellkit\Global_Checkout\Checkout as Global_Checkout;

defined( 'ABSPATH' ) || die();

/**
 * Class Sellkit_Checkout.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @since 1.1.0
 */
class Checkout {

	/**
	 * Funnel instance.
	 *
	 * @var Sellkit_Funnel Funnel object.
	 * @since 1.1.0
	 */
	public $funnel;

	/**
	 * Checkout constructor.
	 *
	 * @since 1.1.0
	 */
	public function __construct() {
		$this->update_funnel_data();

		if ( empty( $this->funnel->funnel_id ) ) {
			return;
		}

		add_action( 'woocommerce_checkout_create_order', [ $this, 'save_order_custom_meta_data' ], 10 );
		add_action( 'woocommerce_checkout_order_created', [ $this, 'remember_funnel_order' ], 10 );
		add_action( 'woocommerce_after_order_notes', [ $this, 'custom_checkout_hidden_fields' ], 10 );
		add_action( 'wc_ajax_update_order_review', [ $this, 'do_actions' ] );

		// Persist the current checkout step id in the WC session so express-checkout
		// AJAX requests (which do not submit the sellkit_current_page_id hidden field)
		// can still resolve the funnel context and save sellkit_funnel_next_step_data
		// on the created order.
		if ( ! wp_doing_ajax() && ! is_admin() ) {
			add_action( 'wp', [ $this, 'store_checkout_step_in_session' ], 20 );
		}
	}

	/**
	 * Store the current checkout step id in the WC session when rendering an actual
	 * SellKit funnel checkout step page. The value is later consumed by
	 * Sellkit_Funnel::get_page_id() during AJAX requests (e.g. Stripe express
	 * checkout) that lack the sellkit_current_page_id POST field.
	 *
	 * A timestamp is stored alongside the id so the fallback can be ignored if it
	 * is stale, avoiding cross-contamination between unrelated checkouts.
	 *
	 * @since 2.3.3
	 * @return void
	 */
	public function store_checkout_step_in_session() {
		if ( ! function_exists( 'WC' ) || ! is_object( WC()->session ) ) {
			return;
		}

		$post_id = get_the_ID();

		if ( empty( $post_id ) || 'sellkit_step' !== get_post_type( $post_id ) ) {
			return;
		}

		$step_data = get_post_meta( $post_id, 'step_data', true );

		if ( empty( $step_data['type']['key'] ) || 'checkout' !== $step_data['type']['key'] ) {
			return;
		}

		WC()->session->set( 'sellkit_current_page_id', (int) $post_id );
		WC()->session->set( 'sellkit_current_page_id_time', time() );
	}

	/**
	 * Adding items to the checkout page.
	 *
	 * @since 1.1.0
	 * @SuppressWarnings(PHPMD.NPathComplexity)
	 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
	 */
	public function do_actions() {
		// Only apply products/coupons of a published (or admin-previewed) checkout step.
		if (
			empty( $this->funnel ) ||
			! $this->funnel->is_accessible() ||
			empty( $this->funnel->current_step_data['type']['key'] ) ||
			'checkout' !== $this->funnel->current_step_data['type']['key']
		) {
			return;
		}

		// These variables should be used in checkout builder widget.
		$funnel_data       = $this->funnel->current_step_data;
		$optimization_data = ! empty( $funnel_data['data']['optimization'] ) ? $funnel_data['data']['optimization'] : '';
		$redirect_url      = ! empty( $optimization_data['closed_checkout_redirect_url'] ) ? $optimization_data['closed_checkout_redirect_url'] : site_url();
		$reset_cart        = isset( $funnel_data['data']['products']['reset_cart'] ) ? $funnel_data['data']['products']['reset_cart'] : 'true';

		$auto_apply_coupon_cookie_value = null;

		if ( function_exists( 'sellkit_pro' ) && ! sellkit_pro()->is_active_sellkit_pro ) {
			$optimization_data = null;
		}

		if ( isset( $_COOKIE['sellkit_rejected_coupon'] ) ) {
			// Get the value of the cookie.
			$auto_apply_coupon_cookie_value = sanitize_text_field( wp_unslash( $_COOKIE['sellkit_rejected_coupon'] ) );
			$auto_apply_coupon_cookie_value = explode( ',', $auto_apply_coupon_cookie_value );
		}

		add_action( 'template_redirect', function () use ( $funnel_data, $reset_cart ) {
			$product_settings = ! empty( $funnel_data['data']['products']['settings'] ) ? $funnel_data['data']['products']['settings'] : '';
			$bump_data        = ! empty( $funnel_data['bump'] ) ? $funnel_data['bump'] : '';

			if ( ! empty( $product_settings ) ) {
				set_query_var( 'funnel_product_settings', $product_settings );
				set_query_var( 'funnel_reset_cart', $reset_cart );
			}

			if ( ! empty( $bump_data ) ) {
				$bump_data = $this->get_valid_bumps( $bump_data );

				set_query_var( 'bump_data', $bump_data );
			} else {
				set_query_var( 'bump_data', [] );
			}

			set_query_var( 'funnel_reset_cart', $reset_cart );
		} );

		if (
			! empty( $optimization_data['expiration_date'] ) &&
			! empty( $optimization_data['expire_checkout_coupons_switch'] ) &&
			time() > $optimization_data['expiration_date'] &&
			'on' === $optimization_data['expire_checkout_coupons_switch']
		) {
			wp_redirect( $this->add_http_to_url( $redirect_url ) ); // phpcs:ignore
			exit;
		}

		if ( empty( $funnel_data ) ) {
			return;
		}

		if (
			empty( $funnel_data['data']['products']['list'] ) ||
			! is_array( $funnel_data['data']['products']['list'] )
		) {
			return;
		}

		$funnel_products = $funnel_data['data']['products']['list'];

		if ( ! sellkit()->has_valid_dependencies() ) {
			return;
		}

		$action = sellkit_htmlspecialchars( INPUT_GET, 'wc-ajax' );

		if ( 'update_order_review' !== $action && 'checkout' !== $action ) {
			if ( 'true' === $reset_cart || true === $reset_cart ) {
				wc()->cart->empty_cart();
			}

			foreach ( $funnel_products as $product_id => $product ) {
				if ( empty( $product ) ) {
					continue;
				}

				$quantity        = ! empty( $product['quantity'] ) ? $product['quantity'] : 1;
				$product_cart_id = WC()->cart->generate_cart_id( $product_id );

				if ( ! WC()->cart->find_product_in_cart( $product_cart_id ) ) {
					WC()->cart->add_to_cart( $product_id, $quantity );
				}
			}
		}

		if ( empty( $optimization_data ) ) {
			return;
		}

		if ( self::apply_coupon_validation( $optimization_data ) ) {
			// Keep the notices already queued (Smart Alerts among them); drop only the messages of the coupons applied below.
			$queued_notices = wc_get_notices();

			foreach ( $optimization_data['auto_apply_coupons'] as $auto_apply_coupon ) {

				if ( ! empty( $auto_apply_coupon_cookie_value ) && in_array( $auto_apply_coupon['label'], $auto_apply_coupon_cookie_value, true ) ) {
					continue;
				}
				wc()->cart->add_discount( get_the_title( $auto_apply_coupon['value'] ) );
			}

			wc_set_notices( $queued_notices );
		}
	}

	/**
	 * Adds http if it is needed.
	 *
	 * @since 1.5.0
	 * @param string $url Entered url.
	 * @return string|boolean
	 */
	private function add_http_to_url( $url ) {
		if ( ! preg_match( '~^(?:f|ht)tps?://~i', $url ) ) {
			return 'http://' . $url;
		}

		return $url;
	}

	/**
	 * Saving the funnel data to the order.
	 *
	 * @since 1.1.0
	 * @param object $order Order object.
	 */
	public function save_order_custom_meta_data( $order ) {
		if ( empty( $this->funnel->next_step_data ) || ! $this->funnel->is_accessible() ) {
			return;
		}

		Base_Contacts::step_is_passed();
		$this->check_bump_acceptance( $order );

		$analytics_updater = new Data_Updater();

		$analytics_updater->set_funnel_id( $this->funnel->funnel_id );
		$analytics_updater->add_new_order_log( $order );

		$order->update_meta_data( 'sellkit_funnel_next_step_data', $this->funnel->next_step_data );
		$order->update_meta_data( 'sellkit_funnel_id', $this->funnel->funnel_id );
	}

	/**
	 * Remembers a funnel order in the visitor's WC session so the following upsell/downsell
	 * steps can verify that the order belongs to this visitor.
	 *
	 * @since 2.8.1
	 * @param \WC_Order $order Created order.
	 */
	public function remember_funnel_order( $order ) {
		if ( ! $order instanceof \WC_Order || empty( $order->get_meta( 'sellkit_funnel_id' ) ) ) {
			return;
		}

		Upsell::remember_order( $order->get_id() );
	}

	/**
	 * Adding page id field to the inputs.
	 *
	 * @since 1.1.0
	 */
	public function custom_checkout_hidden_fields() {
		$id                  = get_the_ID();
		$global_checkout_id  = get_option( Global_Checkout::SELLKIT_GLOBAL_CHECKOUT_OPTION, 0 );
		$default_checkout_id = wc_get_page_id( 'checkout' );

		if ( ! empty( $default_checkout_id ) ) {
			$default_checkout_id = apply_filters( 'wpml_object_id', $default_checkout_id, 'page', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
		}

		if (
			(int) $global_checkout_id > 0 &&
			'publish' === get_post_status( $global_checkout_id ) &&
			$id === $default_checkout_id
		) {
			$steps       = get_post_meta( $global_checkout_id, 'nodes', true );
			$checkout_id = 0;

			foreach ( $steps as $step ) {
				$step['type'] = (array) $step['type'];

				if ( 'checkout' === $step['type']['key'] ) {
					$checkout_id = apply_filters( 'wpml_object_id', $step['page_id'], 'sellkit_step', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
				}
			}

			if ( (int) $checkout_id > 0 ) {
				$id = $checkout_id;
			}
		}

		woocommerce_form_field( 'sellkit_current_page_id', [
			'type'  => 'hidden',
			'class' => [ 'hidden form-row-wide' ],
		], $id );

		// This field added for passing upsell discount price to backend.
		woocommerce_form_field( 'sellkit_upsell_ids', [
			'type'  => 'hidden',
			'class' => [ 'hidden form-row-wide' ],
			'autocomplete' => 'off',
			'autocorrect' => 'off',
			'autocapitalize' => 'off',
		], '0' );
	}

	/**
	 * Check If a coupon should be applied.
	 *
	 * @since 1.1.0
	 * @param array $optimization_data Optimization data.
	 */
	public static function apply_coupon_validation( $optimization_data ) {
		if (
			empty( $optimization_data['auto_apply_coupons_switch'] ) ||
			'on' !== $optimization_data['auto_apply_coupons_switch']
		) {
			return false;
		}

		if (
			empty( $optimization_data['auto_apply_coupons'] ) ||
			! is_array( $optimization_data['auto_apply_coupons'] )
		) {
			return false;
		}

		return true;
	}

	/**
	 * Calculate total discount.
	 *
	 * @since 1.1.0
	 * @param string $total Total.
	 * @param string $value Value.
	 * @param string $type  Type.
	 * @return false|float|int|mixed
	 */
	public function calculate_discount( $total, $value, $type ) {
		if ( empty( $value ) || 1 > $value ) {
			return 0;
		}

		if ( strpos( $type, 'fixed' ) !== false ) {
			return $value;
		}

		if ( strpos( $type, 'percentage' ) !== false ) {
			return ( floatval( $total ) * floatval( $value ) ) / 100;
		}

		return 0;
	}

	/**
	 * Gets extracted post data.
	 *
	 * @since 1.1.0
	 * @param string $post_data Post data.
	 */
	private function get_current_page_id_by_post_data( $post_data ) {
		$vars           = explode( '&', $post_data );
		$extracted_data = [];

		foreach ( $vars as $value ) {
			$result                       = explode( '=', urldecode( $value ) );
			$extracted_data[ $result[0] ] = $result[1];
		}

		if ( empty( $extracted_data['sellkit_current_page_id'] ) ) {
			return null;
		}

		return $extracted_data['sellkit_current_page_id'];
	}

	/**
	 * Checks all bumps and return data.
	 *
	 * @since 1.1.0
	 * @param array $bump_data Bump data.
	 */
	public function get_valid_bumps( $bump_data ) {
		$valid_bumps = [];

		foreach ( $bump_data as $bump ) {
			$conditions = ! empty( $bump['data']['conditions'] ) ? $bump['data']['conditions'] : '';

			if ( ! empty( $conditions ) && empty( sellkit_conditions_validation( $conditions ) ) ) {
				continue;
			}

			$valid_bumps[] = $bump;
		}

		return $valid_bumps;
	}

	/**
	 * Checks if bump is accepted during checkout or not and updates table accordingly.
	 *
	 * @param object $order WooCommerce order object.
	 * @return void
	 *
	 * @since 1.5.0
	 * @access private
	 *
	 * @SuppressWarnings(PHPMD.NPathComplexity)
	 */
	private function check_bump_acceptance( $order ) {
		if (
			empty( $this->funnel->funnel_id ) ||
			empty( $this->funnel->current_step_data['bump'] )
		) {
			return;
		}

		$bump_product_ids = [];
		foreach ( $this->funnel->current_step_data['bump'] as $bump ) {
			if ( empty( $bump['data']['products'] ) ) {
				continue;
			}

			$product_list = ! empty( $bump['data']['products']['list'] ) ? $bump['data']['products']['list'] : [];

			$bump_product_ids = array_merge( $bump_product_ids, array_keys( $product_list ) );
		}

		$bump_exists_in_order = false;

		foreach ( $order->get_items() as $item ) {
			$product_id = $item->get_changes()['product_id'];

			if ( in_array( $product_id, $bump_product_ids, true ) ) {
				$bump_exists_in_order = true;
				break;
			}
		}

		if ( ! $bump_exists_in_order ) {
			return;
		}

		$database   = new Database();
		$old_values = [];

		// Getting old data.
		$contact_id = isset( $_SESSION['entered_funnel_id'] ) ? absint( $_SESSION['entered_funnel_id'] ) : 0;

		$result = $database->get( 'funnel_contact', [ 'id' => $contact_id ] );

		if ( ! empty( $result[0]['order_bump'] ) && is_serialized( $result[0]['order_bump'] ) ) {
			$old_values = unserialize( $result[0]['order_bump'], [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- No objects allowed.
			$old_values = is_array( $old_values ) ? $old_values : [];
		}

		$new_values = array_merge( $old_values, [ $this->funnel->current_step_data['page_id'] ] );

		$database->update(
			'funnel_contact',
			[ 'order_bump' => $new_values ],
			[ 'id' => $contact_id ]
		);
	}

	/**
	 * Updates funnel data.
	 *
	 * @since 1.1.0
	 */
	public function update_funnel_data() {
		if ( is_admin() ) {
			return;
		}

		$action = sellkit_htmlspecialchars( INPUT_GET, 'wc-ajax' );

		if ( 'update_order_review' === $action ) {
			$post_data = sellkit_htmlspecialchars( INPUT_POST, 'post_data' );

			$this->funnel = new Sellkit_Funnel( $this->get_current_page_id_by_post_data( $post_data ) );

			if ( empty( $this->funnel->funnel_id ) ) {
				$this->global_checkout_funnel_integration();
			}

			return;
		}

		$this->funnel = Sellkit_Funnel::get_instance();

		if ( empty( $this->funnel->funnel_id ) ) {
			$this->global_checkout_funnel_integration();
		}
	}

	/**
	 * Setup global checkout as a native sellkit funnel, so every functions works with no issue.
	 * detect funnel id in the global checkout.
	 *
	 * @since 1.7.4
	 */
	public function global_checkout_funnel_integration() {
		$global_checkout_id = get_option( Global_Checkout::SELLKIT_GLOBAL_CHECKOUT_OPTION, 0 );

		if ( $global_checkout_id > 0 && 'publish' === get_post_status( $global_checkout_id ) ) {
			$steps       = get_post_meta( $global_checkout_id, 'nodes', true );
			$checkout_id = 0;

			if ( ! is_array( $steps ) ) {
				return;
			}

			foreach ( $steps as $step ) {
				$step['type'] = (array) $step['type'];

				if ( 'checkout' === $step['type']['key'] ) {
					$checkout_id = $step['page_id'];
				}
			}

			if ( (int) $checkout_id > 0 ) {
				$this->funnel = new Sellkit_Funnel( $checkout_id );

				add_filter( 'sellkit_global_checkout_activated', function() {
					return true;
				} );
			}
		}
	}
}
