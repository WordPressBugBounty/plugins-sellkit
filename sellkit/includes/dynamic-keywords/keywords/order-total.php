<?php

class Order_Total extends Tag_Base {
	/**
	 * The value is a formatted price (wc_price) markup; it is passed through wp_kses_post.
	 *
	 * @since 2.9.1
	 * @var bool
	 */
	public $allows_html = true;

	/**
	 * Get class id.
	 *
	 * @return string
	 */
	public function get_id() {
		return '_order_total';
	}

	/**
	 * Get class title.
	 *
	 * @param array $atts array of shortcode arguments.
	 * @return string
	 */
	public function get_title() {
		return esc_html__( 'Order Total', 'sellkit' );
	}

	/**
	 * Render true content.
	 *
	 * Prints the total in the order's currency, e.g. "$50.00". Use format="number"
	 * for the bare amount ("50.00"), e.g. inside a URL or a tracking snippet.
	 *
	 * @param array $atts array of shortcode arguments.
	 * @return string
	 */
	public function render_content( $atts ) {
		$this->get_data();

		if ( empty( self::$order ) ) {
			return $this->shortcode_content( $atts );
		}

		$order_data = self::$order->get_data();

		if ( is_array( $atts ) && isset( $atts['format'] ) && 'number' === $atts['format'] ) {
			return $order_data['total'];
		}

		return wc_price( $order_data['total'], [ 'currency' => self::$order->get_currency() ] );
	}
}
