<?php
/**
* Taxes
*
* @package    EDD Quaderno
* @copyright  Copyright (c) 2015-2023, Carlos Hernandez
* @license    http://opensource.org/licenses/gpl-2.0.php GNU Public License
* @since      1.0
*/

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

/**
* Calculate tax code
*
* @since  2.0
* @return void
*/
function edd_quaderno_tax_code()
{
	$cart_items = edd_get_cart_contents();

	if ( ! $cart_items ) {
		$tax_code = 'eservice';
	}
	else {
		foreach ( $cart_items as $item ) {
			$tax_code = edd_quaderno_read_tax_code_field( $item['id'] );
  	}
	}

	return $tax_code;
}

/**
* Calculate tax
*
* @since  1.0
* @param  string $country
* @param  string $postal_code
* @param  string $tax_id
* @param  string $tax_code Optional. Defaults to the tax code of the cart (see edd_quaderno_tax_code()).
*                          Pass it explicitly when there is no cart, e.g. renewals, webhooks or refunds.
* @return float
*/
function edd_quaderno_tax( $country, $postal_code, $city, $tax_id, $tax_code = '' )
{
	global $edd_options;

	$params = array(
		'to_country' => $country,
		'to_postal_code' => $postal_code,
		'to_city' => $city,
		'tax_id' => $tax_id,
		'tax_code' => $tax_code ?: edd_quaderno_tax_code()
	);

	$slug = 'quaderno_tax_' . md5( implode( $params ) );
	if ( false === ( $tax = get_transient( $slug ) ) ) {
		$tax = QuadernoTaxRate::calculate( $params );
		set_transient( $slug, $tax, WEEK_IN_SECONDS );
	}

	return apply_filters( 'quaderno_tax_calculation', $tax, $country, $postal_code, $city, $tax_id );
}

/**
* Calculate tax for an order item, using the tax code of its product
*
* The cart is empty when an order is processed outside of the checkout
* (renewals, gateway webhooks, refunds), so the tax code must come from the product.
*
* @since  1.38.3
* @param  int    $product_id
* @param  string $country
* @param  string $postal_code
* @param  string $city
* @param  string $tax_id
* @return object
*/
function edd_quaderno_tax_for_product( $product_id, $country, $postal_code, $city, $tax_id )
{
	return edd_quaderno_tax( $country, $postal_code, $city, $tax_id, edd_quaderno_read_tax_code_field( $product_id ) );
}

/**
* Calculate tax rate
*
* @since  1.0
* @param  float $rate
* @param  string $customer_country
* @param  string $customer_state
* @return mixed|void
*/
function edd_quaderno_tax_rate( $rate, $customer_country, $customer_state )
{
	global $edd_options;

	$postal_code = isset($_POST['card_zip']) ? $_POST['card_zip'] : '';
	$city = isset($_POST['card_city']) ? $_POST['card_city'] : '';
	$tax_id = isset($_POST['edd_tax_id']) ? $_POST['edd_tax_id'] : '';

	// No address is posted when loading the checkout (or when another plugin re-renders the cart without it),
	// so a returning customer would see the cart without tax and be charged with it at purchase.
	// Use the customer's saved address in that case, but only if it is in the same country.
	if ( ! isset( $_POST['card_zip'] ) && is_user_logged_in() && function_exists( 'edd_get_customer_address' ) ) {
		$saved_address = edd_get_customer_address();

		if ( ! empty( $saved_address['zip'] ) && ( empty( $saved_address['country'] ) || $saved_address['country'] === $customer_country ) ) {
			$postal_code = $saved_address['zip'];

			if ( ! isset( $_POST['card_city'] ) ) {
				$city = $saved_address['city'];
			}
		}
	}

	// No tax id is set when loading the checkout
	if ( ! $tax_id && is_user_logged_in() && function_exists('edd_get_customer_by') ) {
		$customer = edd_get_customer_by( 'user_id', get_current_user_id() );
		if ( $customer ) {
			$tax_id = $customer->get_meta('tax_id');
		}
	}

	$tax = edd_quaderno_tax($customer_country, $postal_code, $city, $tax_id);

	if ( empty( $tax->name ) && empty( $tax->notes ) ) {
		return $rate;
	} else {
		return $tax->rate / 100;
	}
}
add_filter('edd_tax_rate', 'edd_quaderno_tax_rate', 100, 3);

?>
