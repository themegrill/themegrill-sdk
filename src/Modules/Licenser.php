<?php
/**
 * License management module for ThemeGrill SDK.
 *
 * Handles activate / deactivate / check against api.themegrill.com.
 * Requires the product file to declare:
 *   Requires License: yes
 *   TG Item ID: 123
 *
 * @package     ThemeGrillSDK
 * @subpackage  Modules
 * @copyright   Copyright (c) 2025, ThemeGrill
 * @license     http://opensource.org/licenses/gpl-3.0.php GNU Public License
 * @since       1.0.1
 */

namespace ThemeGrillSDK\Modules;

use ThemeGrillSDK\Common\AbstractModule;
use ThemeGrillSDK\Product;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Licenser module for ThemeGrill SDK.
 */
class Licenser extends AbstractModule {

	/**
	 * Licensing API base path.
	 */
	const LICENSES_PATH = 'licenses/';

	/**
	 * How long to cache a license check (seconds).
	 */
	const CACHE_TTL = 43200; // 12 hours

	/**
	 * Minimum time between automatic re-activations after the site address changes (seconds).
	 */
	const MOVE_RETRY_TTL = HOUR_IN_SECONDS;

	/**
	 * Check if the module should load for this product.
	 *
	 * @param Product $product Product to check.
	 *
	 * @return bool
	 */
	public function can_load( $product ) {
		return $product->requires_license() && $product->get_item_id() > 0;
	}

	/**
	 * Bootstrap the module.
	 *
	 * @param Product $product Product to load.
	 *
	 * @return Licenser
	 */
	public function load( $product ) {
		$this->product = $product;

		// Feed stored status into Logger's license_status filter.
		add_filter( $product->get_key() . '_license_status', array( $this, 'get_stored_status' ) );

		// Periodic background check.
		$cron_key = $product->get_key() . '_license_check';
		if ( ! wp_next_scheduled( $cron_key ) ) {
			wp_schedule_event( time(), 'daily', $cron_key );
		}
		add_action( $cron_key, array( $this, 'background_check' ) );

		// After a migration or staging push, re-activate on the new address on the first admin load.
		add_action( 'admin_init', array( $this, 'maybe_reactivate_after_move' ) );

		// Clean up cron on deactivation.
		if ( $product->is_plugin() ) {
			register_deactivation_hook( $product->get_basefile(), array( $this, 'clear_cron' ) );
		} elseif ( $product->is_theme() ) {
			add_action( 'switch_theme', array( $this, 'clear_cron' ) );
		}

		return $this;
	}

	// -------------------------------------------------------------------------
	// Public API
	// -------------------------------------------------------------------------

	/**
	 * Activate a license key for the current site.
	 *
	 * @param string $license_key The license key to activate.
	 * @param string $site_url    The site URL to activate against.
	 *
	 * @return array Response from the API.
	 */
	public function activate( $license_key, $site_url = '' ) {
		if ( '' === $site_url ) {
			$site_url = home_url();
		}

		$response = $this->request(
			'activate',
			array(
				'license_key' => $license_key,
				'item_id'     => $this->product->get_item_id(),
				'site_url'    => $site_url,
			)
		);

		if ( ! empty( $response['success'] ) ) {
			update_option( $this->product->get_key() . '_license', $license_key );
			update_option( $this->product->get_key() . '_license_site', self::normalize_site_url( $site_url ) );
			$this->store_status( $response['license'] ?? 'active', $response );
		}

		return $response;
	}

	/**
	 * Deactivate a license key for the current site.
	 *
	 * @param string $license_key The license key to deactivate.
	 * @param string $site_url    The site URL to deactivate.
	 *
	 * @return array Response from the API.
	 */
	public function deactivate( $license_key, $site_url = '' ) {
		if ( '' === $site_url ) {
			$site_url = home_url();
		}

		$response = $this->request(
			'deactivate',
			array(
				'license_key' => $license_key,
				'item_id'     => $this->product->get_item_id(),
				'site_url'    => $site_url,
			)
		);

		if ( ! empty( $response['success'] ) ) {
			delete_option( $this->product->get_key() . '_license_site' );
			$this->store_status( 'inactive', $response );
		}

		return $response;
	}

	/**
	 * Check license validity. Caches result for 12 hours.
	 *
	 * @param string $license_key The license key to check.
	 * @param string $site_url    Optional site URL for site-active check.
	 *
	 * @return array Response from the API.
	 */
	public function check( $license_key, $site_url = '' ) {
		$body = array(
			'license_key' => $license_key,
			'item_id'     => $this->product->get_item_id(),
		);

		if ( '' !== $site_url ) {
			$body['site_url'] = $site_url;
		}

		$response = $this->request( 'check', $body );

		// No answer about the license (timeout, server error): keep the last known status.
		if ( ! self::has_license_answer( $response ) ) {
			return $response;
		}

		$this->store_status( $response['license'], $response );

		// Sites activated before the address was stored: remember it once the server confirms it.
		if ( 'valid' === $response['license'] && '' !== $site_url && '' === $this->get_activated_site() ) {
			update_option( $this->product->get_key() . '_license_site', self::normalize_site_url( $site_url ) );
		}

		return $response;
	}

	/**
	 * Return the stored license status string.
	 *
	 * @param string $default Fallback value (used as filter default).
	 *
	 * @return string
	 */
	public function get_stored_status( $default = '' ) {
		$status = get_option( $this->product->get_key() . '_license_status', $default );
		return (string) $status;
	}

	/**
	 * True when the locally cached status is 'active'.
	 *
	 * @return bool
	 */
	public function is_valid() {
		return $this->get_stored_status() === 'valid';
	}

	// -------------------------------------------------------------------------
	// Internal
	// -------------------------------------------------------------------------

	/**
	 * Remove the scheduled license check cron event.
	 */
	public function clear_cron() {
		$cron_key  = $this->product->get_key() . '_license_check';
		$timestamp = wp_next_scheduled( $cron_key );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, $cron_key );
		}
	}

	/**
	 * Background cron: re-check the stored license key.
	 */
	public function background_check() {
		$key = $this->product->get_license();
		if ( empty( $key ) || 'free' === $key ) {
			return;
		}

		if ( $this->site_moved() ) {
			$this->reactivate( $key );
			return;
		}

		$response = $this->check( $key, home_url() );

		// Copied from another site before the activated address was stored: activate this one.
		if ( self::is_site_inactive( $response ) && '' === $this->get_activated_site() ) {
			$this->reactivate( $key );
		}
	}

	/**
	 * Re-activate the license on this site when its address no longer matches the
	 * one it was activated on, e.g. after a staging-to-live push. Pro features keep
	 * their current status until the server answers.
	 */
	public function maybe_reactivate_after_move() {
		$key = $this->product->get_license();
		if ( empty( $key ) || 'free' === $key || ! $this->site_moved() ) {
			return;
		}

		$this->reactivate( $key );
	}

	/**
	 * Activate the stored key on the current address, at most once per MOVE_RETRY_TTL.
	 *
	 * @param string $license_key Stored license key.
	 *
	 * @return array|null API response, or null when an attempt ran recently.
	 */
	private function reactivate( $license_key ) {
		$lock = $this->product->get_key() . '_license_move_attempt';
		if ( false !== get_transient( $lock ) ) {
			return null;
		}
		set_transient( $lock, 1, self::MOVE_RETRY_TTL );

		$response = $this->activate( $license_key, home_url() );

		// Refused (e.g. no activations left): store the real status. No answer: keep the current one.
		if ( empty( $response['success'] ) && self::has_license_answer( $response ) ) {
			$this->store_status( $response['license'], $response );
		}

		return $response;
	}

	/**
	 * Whether the site address differs from the one the license was activated on.
	 *
	 * @return bool False when no address was stored yet.
	 */
	public function site_moved() {
		$activated = $this->get_activated_site();

		return '' !== $activated && self::normalize_site_url( home_url() ) !== $activated;
	}

	/**
	 * Address the license was last activated on, normalized.
	 *
	 * @return string Empty when unknown.
	 */
	public function get_activated_site() {
		return (string) get_option( $this->product->get_key() . '_license_site', '' );
	}

	/**
	 * Normalize a site URL for comparison: no scheme, no www., no trailing slash, lower case.
	 *
	 * @param string $url Site URL.
	 *
	 * @return string
	 */
	public static function normalize_site_url( $url ) {
		$url = strtolower( untrailingslashit( trim( (string) $url ) ) );

		return (string) preg_replace( '#^(https?:)?//(www\.)?#', '', $url );
	}

	/**
	 * Whether the server says the key is fine but not active on this site.
	 *
	 * @param array $response API response.
	 *
	 * @return bool
	 */
	private static function is_site_inactive( $response ) {
		return 'site_inactive' === ( $response['error'] ?? '' ) || 'site_inactive' === ( $response['license'] ?? '' );
	}

	/**
	 * Whether an API response says something about the license itself.
	 *
	 * @param array $response API response.
	 *
	 * @return bool
	 */
	private static function has_license_answer( $response ) {
		return is_array( $response ) && isset( $response['license'] ) && is_string( $response['license'] ) && '' !== $response['license'];
	}

	/**
	 * POST to a licensing endpoint.
	 *
	 * @param  string  $action  'activate' | 'deactivate' | 'check'
	 * @param  array   $body
	 *
	 * @return array
	 */
	private function request( $action, array $body ) {
		$url = Product::API_URL . self::LICENSES_PATH . $action;

		$result = wp_remote_post(
			$url,
			array(
				'timeout'     => 15,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode( $body ),
				'data_format' => 'body',
			)
		);

		if ( is_wp_error( $result ) ) {
			return array(
				'success' => false,
				'error'   => $result->get_error_message(),
			);
		}

		$data = json_decode( wp_remote_retrieve_body( $result ), true );

		if ( ! is_array( $data ) ) {
			return array(
				'success' => false,
				'error'   => 'invalid_response',
			);
		}

		// activate/deactivate wrap payload in a `data` key; check returns flat.
		if ( isset( $data['data'] ) && is_array( $data['data'] ) ) {
			return $data['data'];
		}

		return $data;
	}

	/**
	 * Persist license status and full response data.
	 *
	 * @param string $status
	 * @param array  $data
	 */
	private function store_status( $status, array $data ) {
		update_option( $this->product->get_key() . '_license_status', $status );
		update_option( $this->product->get_key() . '_license_data', (object) $data );
	}
}
