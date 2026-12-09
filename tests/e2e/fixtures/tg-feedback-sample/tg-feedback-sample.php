<?php
/**
 * Plugin Name:         TG Feedback Sample
 * Description:         Fixture plugin used by the e2e tests of the deactivation feedback popup.
 * Version:             1.0.0
 * Author:              ThemeGrill
 * Text Domain:         tg-feedback-sample
 * WordPress Available: no
 * Requires License:    no
 *
 * @package TGFeedbackSample
 */

// The SDK folder name depends on how the repository was checked out.
$tg_feedback_sample_sdk = glob( WP_PLUGIN_DIR . '/themegrill-sdk*/load.php' );

if ( ! empty( $tg_feedback_sample_sdk ) ) {
	require_once $tg_feedback_sample_sdk[0];
}

add_filter(
	'themegrill_sdk_products',
	function ( $products ) {
		$products[] = __FILE__;

		return $products;
	}
);
