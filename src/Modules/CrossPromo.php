<?php
/**
 * File responsible for the cross-promotion notice.
 *
 * Shows an offer for one ThemeGrill product to people who use another. The module only holds the rules and the
 * display: each product registers its own promotion, see docs/CROSS-PROMO.md.
 *
 * @package     ThemeGrillSDK
 * @subpackage  Modules
 * @copyright   Copyright (c) 2026, ThemeGrill
 * @license     http://opensource.org/licenses/gpl-3.0.php GNU Public License
 * @since       1.1.0
 */

namespace ThemeGrillSDK\Modules;

use ThemeGrillSDK\Common\AbstractModule;
use ThemeGrillSDK\Loader;
use ThemeGrillSDK\Product;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cross-promotion module for the ThemeGrill SDK.
 */
class CrossPromo extends AbstractModule {

	/**
	 * Name of the AJAX action, also used as the nonce prefix.
	 */
	const ACTION = 'themegrill_sdk_cross_promo';

	/**
	 * User meta prefix, followed by the promotion ID. Set when the notice is closed.
	 */
	const DISMISS_META = 'themegrill_sdk_dismissed_cross_promo_';

	/**
	 * Site option holding when each promotion was first shown, clicked, dismissed and activated.
	 */
	const STATS_OPTION = 'themegrill_sdk_cross_promo_stats';

	/**
	 * Days to wait after the source product is installed.
	 */
	const MIN_INSTALL_DAYS = 7;

	/**
	 * Mark if the site-wide hooks were already added by another product.
	 *
	 * @var boolean
	 */
	private static $hooked = false;

	/**
	 * Check if the module can be loaded.
	 *
	 * @param Product $product Product data.
	 *
	 * @return bool
	 */
	public function can_load( $product ) {
		return ! $this->is_from_partner( $product );
	}

	/**
	 * Load the module for the selected product.
	 *
	 * @param Product $product Product data.
	 *
	 * @return CrossPromo Module object.
	 */
	public function load( $product ) {
		$this->product = $product;

		// Opted-in sites report the stats with their weekly tracking log.
		add_filter( $product->get_key() . '_logger_data', array( $this, 'add_logger_data' ), 20 );

		if ( ! self::$hooked ) {
			self::$hooked = true;

			// Products remove other notices from their own screens during in_admin_header, so add ours after that.
			add_action( 'in_admin_header', array( $this, 'setup_notice' ), PHP_INT_MAX );
			add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle_action' ) );
			add_action( 'activated_plugin', array( $this, 'record_activation' ) );
		}

		return $this;
	}

	/**
	 * Get the registered promotions that have every required setting.
	 *
	 * @return array Promotions, keyed by ID.
	 */
	public function get_promotions() {
		/**
		 * Filters the cross-promotions. Empty by default, so no notice shows until a product registers one.
		 *
		 * @since 1.1.0
		 *
		 * @param array $promotions Promotions, keyed by ID. See docs/CROSS-PROMO.md for the settings.
		 */
		$promotions = apply_filters( 'themegrill_sdk_cross_promotions', array() );

		return is_array( $promotions ) ? array_filter( $promotions, array( $this, 'is_valid' ), ARRAY_FILTER_USE_BOTH ) : array();
	}

	/**
	 * Check if a promotion has every required setting.
	 *
	 * @param mixed      $promo Promotion.
	 * @param int|string $id    Promotion ID.
	 *
	 * @return bool
	 */
	private function is_valid( $promo, $id ) {
		return is_string( $id )
			&& sanitize_key( $id ) === $id
			&& ! empty( $promo['source'] ) && is_array( $promo['source'] )
			&& ! empty( $promo['target']['name'] )
			&& ! empty( $promo['target']['free'] )
			&& ! empty( $promo['target']['pro'] )
			&& ! empty( $promo['target']['logo'] )
			&& ! empty( $promo['pro_url'] )
			&& ! empty( $promo['texts']['new']['title'] )
			&& ! empty( $promo['texts']['new']['message'] )
			&& ! empty( $promo['texts']['upgrade']['title'] )
			&& ! empty( $promo['texts']['upgrade']['message'] );
	}

	/**
	 * Get the notice to show to the current user on the current screen.
	 *
	 * @return array Notice data, empty when there is nothing to show.
	 */
	public function get_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return array();
		}

		if ( '' !== ( new Announcements() )->get_active_event( $this->get_current_date() ) ) {
			return array();
		}

		$promotions = $this->get_promotions();
		foreach ( $promotions as $id => $promo ) {
			if ( $this->is_dismissed( $id, $promotions ) || ! $this->is_allowed_screen( $promo ) ) {
				continue;
			}

			$variant = $this->get_case( $promo );
			if ( '' !== $variant ) {
				return $this->get_notice_data( $id, $promo, $variant );
			}
		}

		return array();
	}

	/**
	 * Check if the current user closed this promotion, or the reverse one between the same two products.
	 *
	 * @param string $id         Promotion ID.
	 * @param array  $promotions All promotions, keyed by ID.
	 *
	 * @return bool
	 */
	private function is_dismissed( $id, $promotions ) {
		$promo = $promotions[ $id ];

		foreach ( $promotions as $other_id => $other ) {
			$is_reverse = in_array( $promo['target']['free'], $other['source'], true ) && in_array( $other['target']['free'], $promo['source'], true );

			if ( ( $id === $other_id || $is_reverse ) && get_user_meta( get_current_user_id(), self::DISMISS_META . $other_id, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Pick what the promotion has to say on this site. The first matching rule wins.
	 *
	 * @param array $promo Promotion.
	 *
	 * @return string gift, bundle, new or upgrade. Empty when the promotion does not apply.
	 */
	public function get_case( $promo ) {
		$sources = array_intersect_key( Loader::get_products(), array_flip( $promo['source'] ) );
		$active  = $this->get_active_folders();

		if ( empty( $sources ) || in_array( $promo['target']['pro'], $active, true ) || ! $this->is_running( $promo, $sources ) ) {
			return '';
		}

		$has_trigger = ! empty( $promo['triggers'] ) && array_intersect( $promo['triggers'], $active );
		$has_target  = in_array( $promo['target']['free'], $active, true );
		if ( ! $has_trigger && ! $has_target ) {
			return '';
		}

		$pro = isset( $promo['source']['pro'] ) ? $promo['source']['pro'] : '';
		if ( isset( $sources[ $pro ] ) ) {
			// Activating the license comes first, so offer nothing until then.
			if ( ! ( new Announcements() )->is_sdk_license_active( $sources[ $pro ] ) ) {
				return '';
			}

			if ( ! empty( $promo['claim_url'] ) && ! empty( $promo['texts']['gift']['title'] ) && ! empty( $promo['texts']['gift']['message'] ) ) {
				return 'gift';
			}
		} elseif ( $has_target ) {
			// Sites with both free versions only ever get the bundle. Pro users do not, it would charge them again for what they own.
			return ! empty( $promo['bundle_url'] ) && ! empty( $promo['texts']['bundle']['title'] ) && ! empty( $promo['texts']['bundle']['message'] ) ? 'bundle' : '';
		}

		return $has_target ? 'upgrade' : 'new';
	}

	/**
	 * Check if the promotion is inside its dates and the source product is not brand new.
	 *
	 * @param array     $promo   Promotion.
	 * @param Product[] $sources Active editions of the source product.
	 *
	 * @return bool
	 */
	private function is_running( $promo, $sources ) {
		$now = $this->get_current_date()->getTimestamp();

		if ( ! empty( $promo['start'] ) && $now < strtotime( $promo['start'] . ' 00:00:00 UTC' ) ) {
			return false;
		}

		// A date we cannot read counts as ended.
		if ( ! empty( $promo['end'] ) && $now > strtotime( $promo['end'] . ' 23:59:59 UTC' ) ) {
			return false;
		}

		$installed = array();
		foreach ( $sources as $product ) {
			$installed[] = (int) $product->get_install_time();
		}

		// The oldest edition counts, so adding Pro does not restart the wait.
		return $now - min( $installed ) >= self::MIN_INSTALL_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Check if the notice may show on the current screen: Dashboard, Plugins and the product's own screens.
	 *
	 * @param array $promo Promotion.
	 *
	 * @return bool
	 */
	private function is_allowed_screen( $promo ) {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return false;
		}

		if ( in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) {
			return true;
		}

		return isset( $promo['own_screens'] ) && is_callable( $promo['own_screens'] ) && call_user_func( $promo['own_screens'], $screen );
	}

	/**
	 * Get the folders of the active plugins, including network-active ones.
	 *
	 * Folders are compared rather than files, as Pro editions often use another main file.
	 *
	 * @return string[]
	 */
	private function get_active_folders() {
		$plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		return array_map( 'dirname', $plugins );
	}

	/**
	 * Build the notice for a promotion.
	 *
	 * @param string $id      Promotion ID.
	 * @param array  $promo   Promotion.
	 * @param string $variant gift, bundle, new or upgrade.
	 *
	 * @return array Notice data.
	 */
	private function get_notice_data( $id, $promo, $variant ) {
		$text   = $promo['texts'][ $variant ];
		$coupon = in_array( $variant, array( 'new', 'upgrade' ), true ) && ! empty( $promo['coupon']['code'] ) ? $promo['coupon']['code'] : '';

		if ( '' !== $coupon && ! empty( $promo['coupon']['texts'][ $variant ] ) ) {
			$text = array_merge( $text, $promo['coupon']['texts'][ $variant ] );
		}

		$keys = array(
			'gift'    => array( 'claim', 'free' ),
			'bundle'  => array( 'bundle' ),
			'new'     => array( 'free', 'pro' ),
			'upgrade' => array( 'pro' ),
		);

		$buttons = array();
		foreach ( $keys[ $variant ] as $key ) {
			$buttons[ $key ] = $this->get_button( $promo, $key, $variant );
		}

		return array(
			'id'      => $id,
			'case'    => $variant,
			'name'    => $promo['target']['name'],
			'logo'    => $promo['target']['logo'],
			'title'   => $text['title'],
			'message' => $text['message'],
			'coupon'  => $coupon,
			'buttons' => array_filter( $buttons ),
			'labels'  => $this->get_labels( $promo ),
		);
	}

	/**
	 * Get the button and small print labels, with the promotion's own translations on top.
	 *
	 * @param array $promo Promotion.
	 *
	 * @return array
	 */
	private function get_labels( $promo ) {
		return array_merge( Loader::$labels['cross_promo'], isset( $promo['labels'] ) ? (array) $promo['labels'] : array() );
	}

	/**
	 * Get a button's label and destination.
	 *
	 * @param array  $promo   Promotion.
	 * @param string $key     free, pro, claim or bundle.
	 * @param string $variant gift, bundle, new or upgrade.
	 *
	 * @return array Empty when the button does not apply or the user may not use it.
	 */
	private function get_button( $promo, $key, $variant = '' ) {
		$labels = $this->get_labels( $promo );

		if ( 'free' !== $key ) {
			if ( empty( $promo[ $key . '_url' ] ) ) {
				return array();
			}

			return array(
				'label'    => $labels[ $key ],
				'url'      => $this->get_tagged_url( $promo[ $key . '_url' ], $promo ),
				'external' => true,
			);
		}

		$folder = $promo['target']['free'];
		if ( in_array( $folder, $this->get_active_folders(), true ) ) {
			return array();
		}

		include_once ABSPATH . 'wp-admin/includes/plugin.php';
		$files = array_keys( get_plugins( '/' . $folder ) );

		if ( ! empty( $files ) ) {
			$file = $folder . '/' . $files[0];

			return ! current_user_can( 'activate_plugin', $file ) ? array() : array(
				'label'    => $labels['activate'],
				'url'      => add_query_arg(
					array(
						'action'   => 'activate',
						'plugin'   => rawurlencode( $file ),
						'_wpnonce' => wp_create_nonce( 'activate-plugin_' . $file ),
					),
					admin_url( 'plugins.php' )
				),
				'external' => false,
			);
		}

		return ! current_user_can( 'install_plugins' ) ? array() : array(
			'label'    => $labels[ 'gift' === $variant ? 'try' : 'install' ],
			'url'      => add_query_arg(
				array(
					'action'   => 'install-plugin',
					'plugin'   => $folder,
					'_wpnonce' => wp_create_nonce( 'install-plugin_' . $folder ),
				),
				network_admin_url( 'update.php' )
			),
			'external' => false,
		);
	}

	/**
	 * Add the campaign tags to an outgoing link. A promotion without utm settings gets plain links.
	 *
	 * @param string $url   Link.
	 * @param array  $promo Promotion.
	 *
	 * @return string
	 */
	private function get_tagged_url( $url, $promo ) {
		if ( empty( $promo['utm']['campaign'] ) || empty( $promo['utm']['medium'] ) ) {
			return $url;
		}

		return tgsdk_utmify( $url, $promo['utm']['campaign'], $promo['utm']['medium'] );
	}

	/**
	 * Get the link that records a click or closes the notice.
	 *
	 * @param string $id   Promotion ID.
	 * @param string $task free, pro, claim, bundle or dismiss.
	 *
	 * @return string
	 */
	private function get_action_url( $id, $task ) {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'promo'    => $id,
				'do'       => $task,
				'_wpnonce' => wp_create_nonce( self::ACTION . "_{$task}_{$id}" ),
			),
			admin_url( 'admin-ajax.php' )
		);
	}

	/**
	 * Hook the notice when there is one to show.
	 *
	 * @return void
	 */
	public function setup_notice() {
		try {
			$notice = $this->get_notice();
		} catch ( \Throwable $e ) {
			// Promotions come from other products, a broken one must not take the admin page down.
			return;
		}

		if ( empty( $notice ) ) {
			return;
		}

		add_action(
			'admin_notices',
			function () use ( $notice ) {
				$this->render( $notice );
			}
		);
	}

	/**
	 * Render the notice.
	 *
	 * @param array $notice Notice data.
	 *
	 * @return void
	 */
	public function render( $notice ) {
		$this->record( $notice['id'], 'shown' );

		$button_class = 'button button-primary';
		?>
		<style>
			.themegrill-cross-promo.notice {
				display: flex;
				align-items: flex-start;
				gap: 12px;
				padding: 14px 12px;
				border-inline-start-color: var(--wp-admin-theme-color, #2271b1);
			}
			.themegrill-cross-promo-logo {
				flex-shrink: 0;
				border-radius: 8px;
			}
			.themegrill-cross-promo-content {
				flex-grow: 1;
			}
			.themegrill-cross-promo .themegrill-cross-promo-title {
				margin: 0;
				font-size: 14px;
				line-height: 1.4;
			}
			.themegrill-cross-promo .themegrill-cross-promo-message {
				margin: 4px 0 12px;
				padding: 0;
			}
			.themegrill-cross-promo-actions {
				display: flex;
				flex-wrap: wrap;
				align-items: center;
				gap: 10px;
			}
			.themegrill-cross-promo-coupon {
				display: inline-flex;
				align-items: center;
				gap: 12px;
				padding: 4px 10px 4px 12px;
				border: 1px dashed #8c8f94;
				border-radius: 4px;
			}
			.themegrill-cross-promo-coupon code {
				padding: 0;
				background: none;
			}
			.themegrill-cross-promo.notice .themegrill-cross-promo-dismiss {
				flex-shrink: 0;
				color: #787c82;
				text-decoration: none;
			}
			.themegrill-cross-promo-dismiss .dashicons {
				font-size: 16px;
			}
		</style>
		<div class="themegrill-cross-promo notice" data-promo="<?php echo esc_attr( $notice['id'] ); ?>">
			<img class="themegrill-cross-promo-logo" width="40" height="40" src="<?php echo esc_url( $notice['logo'] ); ?>" alt="<?php echo esc_attr( $notice['name'] ); ?>" />
			<div class="themegrill-cross-promo-content">
				<h3 class="themegrill-cross-promo-title"><?php echo esc_html( $notice['title'] ); ?></h3>
				<p class="themegrill-cross-promo-message"><?php echo wp_kses_post( $notice['message'] ); ?></p>
				<div class="themegrill-cross-promo-actions">
					<?php foreach ( $notice['buttons'] as $key => $button ) : ?>
						<a class="<?php echo esc_attr( $button_class ); ?>" href="<?php echo esc_url( $this->get_action_url( $notice['id'], $key ) ); ?>"<?php echo $button['external'] ? ' target="_blank" rel="noopener"' : ''; ?>><?php echo esc_html( $button['label'] ); ?></a>
						<?php $button_class = 'button'; ?>
					<?php endforeach; ?>
					<?php if ( '' !== $notice['coupon'] ) : ?>
						<span class="themegrill-cross-promo-coupon">
							<code><?php echo esc_html( $notice['coupon'] ); ?></code>
							<button type="button" class="button-link themegrill-cross-promo-copy" aria-live="polite" data-coupon="<?php echo esc_attr( $notice['coupon'] ); ?>" data-copied="<?php echo esc_attr( $notice['labels']['copied'] ); ?>"><?php echo esc_html( $notice['labels']['copy'] ); ?></button>
						</span>
					<?php endif; ?>
				</div>
			</div>
			<a class="themegrill-cross-promo-dismiss" href="<?php echo esc_url( $this->get_action_url( $notice['id'], 'dismiss' ) ); ?>" aria-label="<?php echo esc_attr( $notice['labels']['dismiss'] ); ?>">
				<span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
			</a>
		</div>
		<?php if ( '' !== $notice['coupon'] ) : ?>
		<script>
			document.querySelector( '.themegrill-cross-promo-copy' ).addEventListener( 'click', function() {
				var button = this;
				var done = function() {
					button.textContent = button.dataset.copied;
				};
				var fallback = function() {
					var field = document.createElement( 'textarea' );
					field.value = button.dataset.coupon;
					button.parentNode.appendChild( field );
					field.select();
					document.execCommand( 'copy' );
					field.remove();
					button.focus();
					done();
				};
				// The Clipboard API needs HTTPS and permission.
				if ( navigator.clipboard && window.isSecureContext ) {
					navigator.clipboard.writeText( button.dataset.coupon ).then( done, fallback );
				} else {
					fallback();
				}
			} );
		</script>
		<?php endif; ?>
		<?php
	}

	/**
	 * Record a click and send the user on, or close the notice for good.
	 *
	 * @return void
	 */
	public function handle_action() {
		// The nonce is checked right after, its action depends on both values.
		$id   = isset( $_GET['promo'] ) ? sanitize_key( wp_unslash( $_GET['promo'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$task = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		check_ajax_referer( self::ACTION . "_{$task}_{$id}" );

		$promotions = $this->get_promotions();
		if ( ! current_user_can( 'manage_options' ) || ! isset( $promotions[ $id ] ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}

		if ( 'dismiss' === $task ) {
			update_user_meta( get_current_user_id(), self::DISMISS_META . $id, time() );
			$this->record( $id, 'dismissed' );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
			exit;
		}

		$button = $this->get_button( $promotions[ $id ], $task );
		if ( empty( $button ) ) {
			// For example, the plugin was activated in another tab.
			wp_safe_redirect( admin_url( 'plugins.php' ) );
			exit;
		}

		$this->record( $id, 'clicked' );
		// The address comes from the registered promotion, and wp_safe_redirect() would refuse an outside site.
		wp_redirect( $button['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Record that the promoted product was activated after its notice was shown.
	 *
	 * @param string $plugin Plugin file, relative to the plugins folder.
	 *
	 * @return void
	 */
	public function record_activation( $plugin ) {
		$stats = $this->get_stats();

		foreach ( $this->get_promotions() as $id => $promo ) {
			if ( isset( $stats[ $id ]['shown'] ) && in_array( dirname( $plugin ), array( $promo['target']['free'], $promo['target']['pro'] ), true ) ) {
				$this->record( $id, 'activated' );
			}
		}
	}

	/**
	 * Get the recorded events.
	 *
	 * @return array Timestamps keyed by promotion ID and event.
	 */
	private function get_stats() {
		$stats = get_option( self::STATS_OPTION, array() );

		return is_array( $stats ) ? $stats : array();
	}

	/**
	 * Record the first time an event happened on this site.
	 *
	 * @param string $id    Promotion ID.
	 * @param string $event shown, clicked, dismissed or activated.
	 *
	 * @return void
	 */
	private function record( $id, $event ) {
		$stats = $this->get_stats();

		if ( isset( $stats[ $id ][ $event ] ) ) {
			return;
		}

		$stats[ $id ][ $event ] = time();
		update_option( self::STATS_OPTION, $stats, false );
	}

	/**
	 * Add the stats of this product's promotions to its tracking log.
	 *
	 * @param array $data Logger data.
	 *
	 * @return array
	 */
	public function add_logger_data( $data ) {
		$stats = $this->get_stats();

		foreach ( $this->get_promotions() as $id => $promo ) {
			if ( isset( $stats[ $id ] ) && in_array( $this->product->get_slug(), $promo['source'], true ) ) {
				$data                       = is_array( $data ) ? $data : array();
				$data['cross_promo'][ $id ] = $stats[ $id ];
			}
		}

		return $data;
	}
}
