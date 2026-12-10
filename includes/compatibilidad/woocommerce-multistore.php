<?php
/**
 * Compatibility with WooCommerce Multistore.
 *
 * WooCommerce Multistore synchronises product images itself, so product media is left out.
 *
 * @package APG_Multisite_Suite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ignores media uploaded from the product edit screen or attached to a product.
 *
 * @param bool                     $ignored    Whether the item is already ignored.
 * @param APG_Multisite_Media_Item $media_item Media item.
 * @return bool
 */
function apg_multisite_media_ignore_product_images( $ignored, $media_item ) {
	if ( $ignored || ! $media_item instanceof APG_Multisite_Media_Item ) {
		return $ignored;
	}

	if ( apg_multisite_media_is_product_edit_request() ) {
		return true;
	}

	$parent = wp_get_post_parent_id( $media_item->get_post() );

	return $parent && in_array( get_post_type( $parent ), array( 'product', 'product_variation' ), true );
}

/**
 * Whether the current request is a verified save of the product edit screen.
 *
 * The request is only trusted with the nonce core issues for that form ("update-post_{ID}"),
 * so a forged POST cannot switch replication off for an upload.
 *
 * @return bool
 */
function apg_multisite_media_is_product_edit_request() {
	if ( ! isset( $_POST['_wpnonce'], $_POST['post_ID'] ) ) {
		return false;
	}

	$post_id = absint( wp_unslash( $_POST['post_ID'] ) );
	$nonce   = sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) );

	if ( ! $post_id || ! wp_verify_nonce( $nonce, 'update-post_' . $post_id ) ) {
		return false;
	}

	$action    = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
	$post_type = isset( $_POST['post_type'] ) ? sanitize_key( wp_unslash( $_POST['post_type'] ) ) : '';

	return 'editpost' === $action && 'product' === $post_type;
}

/**
 * Registers the compatibility filter when WooCommerce Multistore is active.
 */
function apg_multisite_media_compat_wc_multistore() {
	if ( ! function_exists( 'is_plugin_active' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	if ( is_plugin_active( 'woocommerce-multistore/woocommerce-multistore.php' ) ) {
		add_filter( 'apg_multisite_media_item_is_ignored', 'apg_multisite_media_ignore_product_images', 10, 2 );
	}
}
apg_multisite_media_compat_wc_multistore();
