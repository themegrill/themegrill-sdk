<?php
/**
 * File responsible for the AllFeedback invite notice.
 *
 * Invites sites running UserFeedback (Lite or Pro) to try AllFeedback Pro for free.
 *
 * @package     ThemeGrillSDK
 * @subpackage  Modules
 * @copyright   Copyright (c) 2026, ThemeGrill
 * @license     http://opensource.org/licenses/gpl-3.0.php GNU Public License
 * @since       1.0.8
 */

namespace ThemeGrillSDK\Modules;

use ThemeGrillSDK\Common\AbstractModule;
use ThemeGrillSDK\Loader;
use ThemeGrillSDK\Product;

/**
 * AllFeedback invite module for the ThemeGrill SDK.
 */
class AllfeedbackInvite extends AbstractModule {

	/**
	 * User meta key set when the notice is dismissed.
	 */
	const DISMISS_META = 'themegrill_sdk_dismissed_allfeedback_invite';

	/**
	 * Site option holding when the notice was first shown, clicked and dismissed.
	 */
	const STATS_OPTION = 'themegrill_sdk_allfeedback_invite_stats';

	/**
	 * Store checkout for AllFeedback Pro. The coupon is added on top.
	 */
	const CHECKOUT_URL = 'https://store.themegrill.com/buy/allfeedback-pro-1?return=https://allfeedback.net/pricing/';

	/**
	 * Coupon that makes AllFeedback Pro free.
	 */
	const COUPON = 'EARLY100';

	/**
	 * Products that show the notice.
	 */
	const PRODUCTS = array( 'colormag', 'colormag-pro', 'zakra', 'zakra-pro' );

	/**
	 * Mark if the notice was already loaded.
	 *
	 * @var boolean
	 */
	private static $notice_loaded = false;

	/**
	 * Check if the module can be loaded.
	 *
	 * @param Product $product Product data.
	 *
	 * @return bool
	 */
	public function can_load( $product ) {
		if ( $this->is_from_partner( $product ) ) {
			return false;
		}

		/**
		 * Filters the product slugs that show the AllFeedback invite notice.
		 *
		 * @since 1.0.8
		 *
		 * @param array $products Product slugs.
		 */
		return in_array( $product->get_slug(), apply_filters( 'themegrill_sdk_allfeedback_invite_products', self::PRODUCTS ), true );
	}

	/**
	 * Load the module for the selected product.
	 *
	 * @param Product $product Product data.
	 *
	 * @return void
	 */
	public function load( $product ) {
		$this->product = $product;

		add_action( 'admin_init', array( $this, 'setup' ) );

		// Opted-in sites report the stats with their weekly tracking log.
		add_filter( $product->get_key() . '_logger_data', array( $this, 'add_logger_data' ), 20 );
	}

	/**
	 * Add the notice stats to the tracking log.
	 *
	 * @param array $data Logger data.
	 *
	 * @return array
	 */
	public function add_logger_data( $data ) {
		$stats = get_option( self::STATS_OPTION, array() );
		if ( empty( $stats ) ) {
			return $data;
		}

		$data                       = is_array( $data ) ? $data : array();
		$data['allfeedback_invite'] = $stats;

		return $data;
	}

	/**
	 * Record the first time an event happened on this site.
	 *
	 * @param string $event shown, clicked or dismissed.
	 *
	 * @return void
	 */
	private function record( $event ) {
		$stats = get_option( self::STATS_OPTION, array() );
		$stats = is_array( $stats ) ? $stats : array();

		if ( isset( $stats[ $event ] ) ) {
			return;
		}

		$stats[ $event ] = time();
		update_option( self::STATS_OPTION, $stats, false );
	}

	/**
	 * Hook the notice when the site should see it.
	 *
	 * @return void
	 */
	public function setup() {
		add_action( 'wp_ajax_themegrill_sdk_dismiss_allfeedback_invite', array( $this, 'dismiss' ) );
		add_action( 'wp_ajax_themegrill_sdk_click_allfeedback_invite', array( $this, 'click' ) );

		if ( ! $this->should_show() ) {
			return;
		}

		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Check if the notice should show to the current user.
	 *
	 * @return bool
	 */
	public function should_show() {
		$show = current_user_can( 'manage_options' )
			&& $this->is_userfeedback_active()
			&& ! $this->is_allfeedback_pro_active()
			&& ! get_user_meta( get_current_user_id(), self::DISMISS_META, true );

		/**
		 * Filters whether the AllFeedback invite notice shows.
		 *
		 * @since 1.0.8
		 *
		 * @param bool $show Whether the notice shows.
		 */
		return (bool) apply_filters( 'themegrill_sdk_allfeedback_invite_should_show', $show );
	}

	/**
	 * Check if UserFeedback Lite or Pro is active.
	 *
	 * Both versions share UserFeedback_Base, which defines USERFEEDBACK_VERSION.
	 *
	 * @return bool
	 */
	public function is_userfeedback_active() {
		return defined( 'USERFEEDBACK_VERSION' ) || class_exists( 'UserFeedback_Base' );
	}

	/**
	 * Check if AllFeedback Pro is already active.
	 *
	 * @return bool
	 */
	public function is_allfeedback_pro_active() {
		return $this->is_plugin_active( 'allfeedback-pro' );
	}

	/**
	 * Get the notice data.
	 *
	 * @return array
	 */
	public function get_notice_data() {
		$labels = Loader::$labels['allfeedback_invite'];

		/**
		 * Filters the AllFeedback invite notice data.
		 *
		 * @since 1.0.8
		 *
		 * @param array $data Notice data: title, badge, message, coupon, url, link_label.
		 */
		return apply_filters(
			'themegrill_sdk_allfeedback_invite_data',
			array(
				'title'      => $labels['title'],
				'badge'      => $labels['badge'],
				'message'    => $labels['message'],
				'coupon'     => self::COUPON,
				'url'        => tgsdk_utmify( add_query_arg( 'coupon', self::COUPON, self::CHECKOUT_URL ), 'userfeedback-invite', $this->product->get_friendly_name() ),
				'link_label' => $labels['link_label'],
			)
		);
	}

	/**
	 * Render the notice.
	 *
	 * @return void
	 */
	public function render() {
		// ColorMag and Zakra can both load the module, show the notice once.
		if ( self::$notice_loaded ) {
			return;
		}
		self::$notice_loaded = true;

		$data = $this->get_notice_data();
		if ( empty( $data['url'] ) ) {
			return;
		}

		$this->record( 'shown' );

		$click_url   = wp_nonce_url(
			add_query_arg( 'action', 'themegrill_sdk_click_allfeedback_invite', admin_url( 'admin-ajax.php' ) ),
			'themegrill_sdk_click_allfeedback_invite'
		);
		$labels      = Loader::$labels['allfeedback_invite'];
		$dismiss_url = wp_nonce_url(
			add_query_arg( 'action', 'themegrill_sdk_dismiss_allfeedback_invite', admin_url( 'admin-ajax.php' ) ),
			'themegrill_sdk_dismiss_allfeedback_invite'
		);
		?>
		<style>
			.themegrill-af-invite.notice {
				padding: 0;
				border-left-color: #0466CB;
			}
			.themegrill-af-invite :is(h4, p) {
				margin: 0;
			}
			.themegrill-af-invite-container {
				display: flex;
				align-items: flex-start;
				gap: 12px;
				padding: 12px 10px 12px 0;
			}
			.themegrill-af-invite-logo {
				display: flex;
				flex-shrink: 0;
				margin-left: 10px;
			}
			.themegrill-af-invite-content {
				display: flex;
				flex-direction: column;
				flex-grow: 1;
				gap: 4px;
			}
			.themegrill-af-invite-content h4 {
				display: flex;
				align-items: center;
				font-size: 14px;
			}
			.themegrill-af-invite-badge {
				margin-left: 6px;
				padding: 3px 6px;
				border-radius: 4px;
				background: #fcf0e3;
				color: #b45309;
				font-size: x-small;
				font-weight: 600;
				line-height: 1;
			}
			.themegrill-af-invite-coupon {
				display: flex;
				align-items: center;
				gap: 6px;
			}
			.themegrill-af-invite-coupon code {
				padding: 2px 6px;
				border: 1px dashed #0466CB;
				border-radius: 4px;
				background: #f0f6fc;
				font-weight: 600;
			}
			.themegrill-af-invite-action {
				display: flex;
				align-items: center;
				gap: 12px;
				margin-top: 6px;
			}
			.themegrill-af-invite a {
				text-decoration: none;
			}
			.themegrill-af-invite-dismiss {
				margin-left: auto;
			}
			.themegrill-af-invite-dismiss span {
				color: #787c82;
				font-size: 16px;
			}
		</style>
		<div class="themegrill-af-invite notice notice-info">
			<div class="themegrill-af-invite-container">
				<div class="themegrill-af-invite-logo">
					<img
						width="45"
						height="45"
						src="<?php echo esc_url( $this->get_sdk_uri() . 'assets/images/themegrill-logo.png' ); ?>"
						alt="ThemeGrill"
					/>
				</div>
				<div class="themegrill-af-invite-content">
					<h4>
						<?php echo esc_html( $data['title'] ); ?>
						<?php if ( ! empty( $data['badge'] ) ) : ?>
						<span class="themegrill-af-invite-badge"><?php echo esc_html( $data['badge'] ); ?></span>
						<?php endif; ?>
					</h4>
					<p><?php echo wp_kses_post( $data['message'] ); ?></p>
					<div class="themegrill-af-invite-action">
						<a href="<?php echo esc_url( $click_url ); ?>" target="_blank" class="button button-primary">
							<?php echo esc_html( $data['link_label'] ); ?>
						</a>
						<?php if ( ! empty( $data['coupon'] ) ) : ?>
						<span class="themegrill-af-invite-coupon">
							<?php echo esc_html( $labels['coupon_label'] ); ?>
							<code><?php echo esc_html( $data['coupon'] ); ?></code>
							<button type="button" class="button-link themegrill-af-invite-copy" data-coupon="<?php echo esc_attr( $data['coupon'] ); ?>" data-copied="<?php echo esc_attr( $labels['copied'] ); ?>">
								<?php echo esc_html( $labels['copy'] ); ?>
							</button>
						</span>
						<?php endif; ?>
					</div>
				</div>
				<a href="<?php echo esc_url( $dismiss_url ); ?>" class="themegrill-af-invite-dismiss" aria-label="<?php echo esc_attr( $labels['dismiss'] ); ?>">
					<span class="dashicons dashicons-dismiss"></span>
				</a>
			</div>
		</div>
		<script>
			document.addEventListener( 'click', function( e ) {
				var button = e.target.closest( '.themegrill-af-invite-copy' );
				if ( ! button ) {
					return;
				}
				var done = function() {
					button.textContent = button.dataset.copied;
				};
				// The Clipboard API needs HTTPS, so fall back to execCommand on HTTP sites.
				if ( navigator.clipboard && window.isSecureContext ) {
					navigator.clipboard.writeText( button.dataset.coupon ).then( done );
					return;
				}
				var field = document.createElement( 'textarea' );
				field.value = button.dataset.coupon;
				document.body.appendChild( field );
				field.select();
				document.execCommand( 'copy' );
				field.remove();
				done();
			} );
		</script>
		<?php
	}

	/**
	 * Record the click, then send the user to checkout.
	 *
	 * @return void
	 */
	public function click() {
		check_ajax_referer( 'themegrill_sdk_click_allfeedback_invite' );

		$this->record( 'clicked' );

		$data = $this->get_notice_data();
		// The store is off-site, so wp_safe_redirect() would refuse it.
		wp_redirect( $data['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Dismiss the notice for the current user.
	 *
	 * @return void
	 */
	public function dismiss() {
		check_ajax_referer( 'themegrill_sdk_dismiss_allfeedback_invite' );

		update_user_meta( get_current_user_id(), self::DISMISS_META, time() );
		$this->record( 'dismissed' );

		$return_page_url = wp_get_referer();
		if ( empty( $return_page_url ) ) {
			$return_page_url = admin_url();
		}

		wp_safe_redirect( $return_page_url );
		exit;
	}
}
