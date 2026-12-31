<?php
/**
 * Cross-promotion feature test.
 *
 * @package ThemeGrillSDK
 */

use ThemeGrillSDK\Loader;
use ThemeGrillSDK\Modules\CrossPromo;
use ThemeGrillSDK\Product;

/**
 * Test the cross-promotion rules.
 */
class Cross_Promo_Test extends WP_UnitTestCase {

	/**
	 * Date used by the tests, outside every sale.
	 *
	 * @var string
	 */
	private $now = '2027-02-10';

	/**
	 * Products registered before the test.
	 *
	 * @var array
	 */
	private $products;

	/**
	 * Plugin folders created by the test.
	 *
	 * @var string[]
	 */
	private $folders = array();

	public function set_up() {
		parent::set_up();

		$this->products = $this->products_property()->getValue();
		$this->products_property()->setValue( null, array() );

		add_filter(
			'themegrill_sdk_current_date',
			function () {
				return new DateTime( $this->now );
			}
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
	}

	public function tear_down() {
		$this->products_property()->setValue( null, $this->products );
		foreach ( $this->folders as $folder ) {
			$this->rmdir( $folder );
			rmdir( $folder );
		}
		wp_cache_delete( 'plugins', 'plugins' );
		set_current_screen( 'front' );

		parent::tear_down();
	}

	private function products_property() {
		$property = new ReflectionProperty( Loader::class, 'products' );
		$property->setAccessible( true );

		return $property;
	}

	/**
	 * Write a plugin file and return its path. The temp folder keeps real plugins of the test site safe.
	 */
	private function create_plugin( $file, $folder = '' ) {
		$path = ( $folder ? $folder : get_temp_dir() . 'cross-promo-test' ) . '/' . $file;
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0777, true );
			$this->folders[] = dirname( $path );
		}
		file_put_contents( $path, "<?php\n/**\n * Plugin Name: Test\n * Version: 1.0\n * Author URI: https://themegrill.com\n */\n" );
		wp_cache_delete( 'plugins', 'plugins' );

		return $path;
	}

	/**
	 * Register a product with the SDK, installed a month before the test date.
	 */
	private function add_source( $file, $installed = '2027-01-10' ) {
		update_option( Product::key_ready_name( dirname( $file ) ) . '_install', strtotime( $installed ) );
		Loader::add_product( $this->create_plugin( $file ) );
	}

	/**
	 * Mark plugin folders as active.
	 */
	private function activate( $folders ) {
		update_option(
			'active_plugins',
			array_map(
				function ( $folder ) {
					return $folder . '/any-file-name.php';
				},
				$folders
			)
		);
	}

	/**
	 * Register promotions, replacing earlier ones.
	 */
	private function register( $promotions ) {
		remove_all_filters( 'themegrill_sdk_cross_promotions' );
		add_filter(
			'themegrill_sdk_cross_promotions',
			function () use ( $promotions ) {
				return $promotions;
			}
		);
	}

	/**
	 * A complete promotion.
	 */
	private function promo( $overrides = array() ) {
		return array_merge(
			array(
				'source'    => array(
					'free' => 'everest-forms',
					'pro'  => 'everest-forms-pro',
				),
				'target'    => array(
					'name' => 'User Registration',
					'free' => 'user-registration',
					'pro'  => 'user-registration-pro',
					'logo' => 'https://example.org/logo.png',
				),
				'triggers'  => array( 'ultimate-member', 'memberpress' ),
				'texts'     => array(
					'new'     => array(
						'title'   => 'New',
						'message' => 'New message',
					),
					'upgrade' => array(
						'title'   => 'Upgrade',
						'message' => 'Upgrade message',
					),
					'gift'    => array(
						'title'   => 'Gift',
						'message' => 'Gift message',
					),
				),
				'pro_url'   => 'https://example.org/pricing/',
				'claim_url' => 'https://example.org/claim/',
			),
			$overrides
		);
	}

	private function urm_promo() {
		return $this->promo(
			array(
				'source'   => array(
					'free' => 'user-registration',
					'pro'  => 'user-registration-pro',
				),
				'target'   => array(
					'name' => 'Everest Forms',
					'free' => 'everest-forms',
					'pro'  => 'everest-forms-pro',
					'logo' => 'https://example.org/logo.png',
				),
				'triggers' => array( 'contact-form-7', 'wpforms-lite' ),
			)
		);
	}

	/**
	 * The "who sees what" tables. Each row: source files, licensed, active folders, expected case and buttons.
	 *
	 * The third side is a made-up product pair, to prove the module is not tied to our two plugins.
	 */
	public function rows() {
		$sides = array(
			// The Pro edition of Everest Forms runs next to the free one, User Registration Pro replaces it.
			'evf'  => array( 'promo', array( 'everest-forms/everest-forms.php' ), array( 'everest-forms/everest-forms.php', 'everest-forms-pro/everest-forms-pro.php' ), 'everest-forms-pro_license_active', 'ultimate-member', 'user-registration' ),
			'urm'  => array( 'urm_promo', array( 'user-registration/user-registration.php' ), array( 'user-registration-pro/user-registration.php' ), 'user-registration_license_active', 'contact-form-7', 'everest-forms' ),
			'fake' => array( 'fake_promo', array( 'acme-tables/acme-tables.php' ), array( 'acme-tables-pro/acme-tables-pro.php' ), 'acme-tables-pro_license_active', 'rival-charts', 'acme-charts' ),
		);

		$rows = array();
		foreach ( $sides as $side => $data ) {
			list( $promo, $free, $pro, $license, $rival, $target ) = $data;

			$rows[ "$side: free, target Pro active" ]                      = array( $promo, $free, '', array( $rival, "$target-pro" ), '', array() );
			$rows[ "$side: Pro with license, target Pro active" ]          = array( $promo, $pro, $license, array( $rival, $target, "$target-pro" ), '', array() );
			$rows[ "$side: Pro with license, competitor" ]                 = array( $promo, $pro, $license, array( $rival ), 'gift', array( 'claim', 'free' ) );
			$rows[ "$side: Pro with license, target free" ]                = array( $promo, $pro, $license, array( $target ), 'gift', array( 'claim' ) );
			$rows[ "$side: Pro without license, competitor" ]              = array( $promo, $pro, '', array( $rival ), '', array() );
			$rows[ "$side: Pro without license, target free" ]             = array( $promo, $pro, '', array( $target ), '', array() );
			$rows[ "$side: free, competitor" ]                             = array( $promo, $free, '', array( $rival ), 'new', array( 'free', 'pro' ) );
			$rows[ "$side: free, competitor and target free" ]             = array( $promo, $free, '', array( $rival, $target ), '', array() );
			$rows[ "$side: free, target free" ]                            = array( $promo, $free, '', array( $target ), '', array() );
			$rows[ "$side: free with a leftover license, competitor" ]     = array( $promo, $free, $license, array( $rival ), 'new', array( 'free', 'pro' ) );
			$rows[ "$side: free, nothing relevant" ]                       = array( $promo, $free, '', array( 'akismet' ), '', array() );
			$rows[ "$side: source not on the site" ]                       = array( $promo, array(), '', array( $rival ), '', array() );
		}

		return $rows;
	}

	private function fake_promo() {
		return $this->promo(
			array(
				'source'   => array(
					'free' => 'acme-tables',
					'pro'  => 'acme-tables-pro',
				),
				'target'   => array(
					'name' => 'Acme Charts',
					'free' => 'acme-charts',
					'pro'  => 'acme-charts-pro',
					'logo' => 'https://example.org/logo.png',
				),
				'triggers' => array( 'rival-charts' ),
			)
		);
	}

	/**
	 * @dataProvider rows
	 */
	public function test_who_sees_what( $promo, $sources, $license, $active, $case, $buttons ) {
		foreach ( $sources as $source ) {
			$this->add_source( $source );
		}
		if ( $license ) {
			update_option( $license, (object) array( 'license' => 'valid', 'expires' => 'lifetime' ) );
		}
		$this->activate( array_merge( array_map( 'dirname', $sources ), $active ) );
		$this->register( array( 'a-to-b' => $this->$promo() ) );

		$notice = ( new CrossPromo() )->get_notice();

		$this->assertSame( $case, isset( $notice['case'] ) ? $notice['case'] : '' );
		$this->assertSame( $buttons, isset( $notice['buttons'] ) ? array_keys( $notice['buttons'] ) : array() );
	}

	/**
	 * Free source with a competitor: the notice shows unless a test changes something.
	 */
	private function free_with_competitor( $overrides = array() ) {
		$this->add_source( 'everest-forms/everest-forms.php' );
		$this->activate( array( 'everest-forms', 'memberpress' ) );
		$this->register( array( 'evf-to-urm' => $this->promo( $overrides ) ) );
	}

	/**
	 * Settings that put a bundle on sale.
	 */
	private function with_bundle( $promo ) {
		$promo['bundle_url']      = 'https://example.org/bundle/';
		$promo['texts']['bundle'] = array(
			'title'   => 'Bundle',
			'message' => 'Bundle message',
		);

		return $promo;
	}

	private function shown() {
		return array() !== ( new CrossPromo() )->get_notice();
	}

	public function test_nothing_shows_without_a_promotion() {
		$this->free_with_competitor();
		remove_all_filters( 'themegrill_sdk_cross_promotions' );
		remove_all_actions( 'admin_notices' );

		$module = new CrossPromo();
		$module->setup_notice();

		$this->assertSame( array(), $module->get_notice() );
		$this->assertFalse( has_action( 'admin_notices' ) );
	}

	public function test_module_is_attached_to_products() {
		$this->add_source( 'everest-forms/everest-forms.php' );

		$this->assertInstanceOf( CrossPromo::class, \ThemeGrillSDK\Common\ModuleFactory::get_module( 'everest-forms', 'cross_promo' ) );
	}

	public function test_broken_promotions_are_ignored() {
		$this->free_with_competitor();
		$incomplete = $this->promo();
		unset( $incomplete['target']['logo'] );
		$this->register(
			array(
				'text'       => 'not an array',
				'null'       => null,
				0            => $this->promo(),
				'Bad ID'     => $this->promo(),
				'incomplete' => $incomplete,
				'good'       => $this->promo(),
			)
		);
		$this->assertSame( array( 'good' ), array_keys( ( new CrossPromo() )->get_promotions() ) );

		$this->register( 'nonsense' );
		$this->assertFalse( $this->shown() );
	}

	public function test_an_error_in_a_promotion_does_not_break_the_page() {
		$this->free_with_competitor(
			array(
				'own_screens' => function () {
					throw new Error( 'Broken' );
				},
			)
		);
		remove_all_actions( 'admin_notices' );
		set_current_screen( 'edit-post' );

		( new CrossPromo() )->setup_notice();
		$this->assertFalse( has_action( 'admin_notices' ) );
	}

	public function test_no_claim_page_means_the_free_notice() {
		$this->add_source( 'everest-forms-pro/everest-forms-pro.php' );
		update_option( 'everest-forms-pro_license_active', (object) array( 'license' => 'valid', 'expires' => 'lifetime' ) );
		$this->activate( array( 'everest-forms-pro', 'memberpress' ) );
		$this->register( array( 'evf-to-urm' => $this->promo( array( 'claim_url' => '' ) ) ) );

		$this->assertSame( 'new', ( new CrossPromo() )->get_notice()['case'] );
	}

	public function test_expired_license_shows_nothing() {
		$this->add_source( 'everest-forms-pro/everest-forms-pro.php' );
		update_option( 'everest-forms-pro_license_active', (object) array( 'license' => 'valid', 'expires' => '2027-02-01 00:00:00' ) );
		$this->activate( array( 'everest-forms-pro', 'memberpress' ) );
		$this->register( array( 'evf-to-urm' => $this->promo() ) );

		$this->assertFalse( $this->shown() );
	}

	/**
	 * Each row: source files, licensed, other active folders and the expected case, with a bundle on sale.
	 */
	public function bundle_rows() {
		$free = array( 'everest-forms/everest-forms.php' );
		$pro  = array( 'everest-forms/everest-forms.php', 'everest-forms-pro/everest-forms-pro.php' );

		return array(
			'both free'                      => array( $free, false, array( 'user-registration' ), 'bundle' ),
			'both free, and a competitor'    => array( $free, false, array( 'user-registration', 'memberpress' ), 'bundle' ),
			'only a competitor'              => array( $free, false, array( 'memberpress' ), 'new' ),
			'free, target Pro'               => array( $free, false, array( 'user-registration-pro' ), '' ),
			'Pro with license, target free'  => array( $pro, true, array( 'user-registration' ), 'upgrade' ),
			'Pro without license'            => array( $pro, false, array( 'user-registration' ), '' ),
		);
	}

	/**
	 * @dataProvider bundle_rows
	 */
	public function test_bundle_is_for_sites_with_both_free_versions( $sources, $licensed, $active, $case ) {
		foreach ( $sources as $source ) {
			$this->add_source( $source );
		}
		if ( $licensed ) {
			update_option( 'everest-forms-pro_license_active', (object) array( 'license' => 'valid', 'expires' => 'lifetime' ) );
		}
		$this->activate( array_merge( array_map( 'dirname', $sources ), $active ) );

		$promo = $this->promo( array( 'claim_url' => '', 'coupon' => array( 'code' => 'TEST' ) ) );
		$this->register( array( 'evf-to-urm' => $this->with_bundle( $promo ) ) );

		$notice = ( new CrossPromo() )->get_notice();
		$this->assertSame( $case, isset( $notice['case'] ) ? $notice['case'] : '' );

		if ( 'bundle' === $case ) {
			$this->assertSame( array( 'bundle' ), array_keys( $notice['buttons'] ) );
			$this->assertSame( '', $notice['coupon'] );
			$this->assertSame( 'https://example.org/bundle/', $this->act( 'bundle' ) );
		}
	}

	public function test_bundle_without_texts_shows_nothing() {
		$this->add_source( 'everest-forms/everest-forms.php' );
		$this->activate( array( 'everest-forms', 'user-registration' ) );
		$this->register( array( 'evf-to-urm' => $this->promo( array( 'bundle_url' => 'https://example.org/bundle/' ) ) ) );

		$this->assertFalse( $this->shown() );
	}

	public function test_coupon_and_its_texts_only_show_when_set() {
		$this->free_with_competitor();
		$notice = ( new CrossPromo() )->get_notice();
		$this->assertSame( '', $notice['coupon'] );
		$this->assertSame( 'New message', $notice['message'] );

		$this->free_with_competitor(
			array(
				'coupon' => array(
					'code'  => 'TEST',
					'texts' => array( 'new' => array( 'message' => 'With a discount' ) ),
				),
			)
		);
		$notice = ( new CrossPromo() )->get_notice();
		$this->assertSame( 'TEST', $notice['coupon'] );
		$this->assertSame( 'New', $notice['title'] );
		$this->assertSame( 'With a discount', $notice['message'] );
	}

	public function test_only_administrators() {
		$this->free_with_competitor();
		$this->assertTrue( $this->shown() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( $this->shown() );
	}

	public function test_waits_seven_days_after_install() {
		$this->add_source( 'everest-forms/everest-forms.php', '2027-02-04' );
		$this->activate( array( 'memberpress' ) );
		$this->register( array( 'evf-to-urm' => $this->promo() ) );
		$this->assertFalse( $this->shown() );

		$this->now = '2027-02-11';
		$this->assertTrue( $this->shown() );
	}

	public function test_adding_pro_does_not_restart_the_wait() {
		$this->free_with_competitor();
		$this->add_source( 'everest-forms-pro/everest-forms-pro.php', '2027-02-09' );
		update_option( 'everest-forms-pro_license_active', (object) array( 'license' => 'valid', 'expires' => 'lifetime' ) );

		$this->assertTrue( $this->shown() );
	}

	public function test_hidden_during_a_sale() {
		$this->free_with_competitor();
		$this->now = '2027-12-20';

		$this->assertFalse( $this->shown() );
	}

	public function test_start_and_end_dates() {
		$this->free_with_competitor(
			array(
				'start' => '2027-02-10',
				'end'   => '2027-02-12',
			)
		);

		foreach ( array(
			'2027-02-09 23:59:59' => false,
			'2027-02-10 00:00:00' => true,
			'2027-02-12 23:59:59' => true,
			'2027-02-13 00:00:00' => false,
		) as $now => $expected ) {
			$this->now = $now;
			$this->assertSame( $expected, $this->shown(), $now );
		}
	}

	public function test_screens() {
		$this->free_with_competitor(
			array(
				'own_screens' => function ( $screen ) {
					return 'toplevel_page_everest-forms' === $screen->id;
				},
			)
		);

		foreach ( array(
			'dashboard'                   => true,
			'plugins'                     => true,
			'toplevel_page_everest-forms' => true,
			'edit-post'                   => false,
		) as $screen => $expected ) {
			set_current_screen( $screen );
			$this->assertSame( $expected, $this->shown(), $screen );
		}
	}

	public function test_dismissal_is_per_user_and_per_promotion() {
		$this->free_with_competitor();
		$this->register(
			array(
				'first'  => $this->promo(),
				'second' => $this->promo(),
			)
		);
		$this->assertSame( 'first', ( new CrossPromo() )->get_notice()['id'] );

		update_user_meta( get_current_user_id(), CrossPromo::DISMISS_META . 'first', time() );
		$this->assertSame( 'second', ( new CrossPromo() )->get_notice()['id'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 'first', ( new CrossPromo() )->get_notice()['id'] );
	}

	public function test_closing_one_notice_also_closes_the_reverse_one() {
		$this->add_source( 'everest-forms/everest-forms.php' );
		$this->add_source( 'user-registration/user-registration.php' );
		$this->activate( array( 'everest-forms', 'user-registration', 'memberpress', 'contact-form-7' ) );
		$this->register(
			array(
				'evf-to-urm' => $this->with_bundle( $this->promo() ),
				'urm-to-evf' => $this->with_bundle( $this->urm_promo() ),
			)
		);

		foreach ( array( 'evf-to-urm', 'urm-to-evf' ) as $closed ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			$this->assertTrue( $this->shown() );

			update_user_meta( get_current_user_id(), CrossPromo::DISMISS_META . $closed, time() );
			$this->assertFalse( $this->shown(), $closed );
		}
	}

	public function test_both_products_active_shows_one_notice() {
		$this->add_source( 'everest-forms/everest-forms.php' );
		$this->add_source( 'user-registration/user-registration.php' );
		$this->activate( array( 'everest-forms', 'user-registration' ) );
		$this->register(
			array(
				'evf-to-urm' => $this->with_bundle( $this->promo() ),
				'urm-to-evf' => $this->with_bundle( $this->urm_promo() ),
			)
		);
		remove_all_actions( 'admin_notices' );
		( new CrossPromo() )->setup_notice();

		$html = get_echo( 'do_action', array( 'admin_notices' ) );
		$this->assertSame( 1, substr_count( $html, 'data-promo=' ) );
		$this->assertStringContainsString( 'data-promo="evf-to-urm"', $html );
	}

	public function test_free_button_installs_or_activates() {
		$this->add_source( 'acme-tables/acme-tables.php' );
		$this->activate( array( 'rival-charts' ) );
		$this->register( array( 'tables-to-charts' => $this->fake_promo() ) );

		$button = ( new CrossPromo() )->get_notice()['buttons']['free'];
		$this->assertSame( 'Install Free Version', $button['label'] );
		$this->assertStringContainsString( 'action=install-plugin&plugin=acme-charts&', $button['url'] );

		$this->create_plugin( 'acme-charts/charts-main.php', WP_PLUGIN_DIR );
		$button = ( new CrossPromo() )->get_notice()['buttons']['free'];
		$this->assertSame( 'Activate', $button['label'] );
		$this->assertStringContainsString( 'plugin=acme-charts%2Fcharts-main.php', $button['url'] );
	}

	public function test_links_are_tagged_only_when_asked() {
		$this->free_with_competitor();
		$this->assertSame( 'https://example.org/pricing/', ( new CrossPromo() )->get_notice()['buttons']['pro']['url'] );

		$this->free_with_competitor(
			array(
				'utm' => array(
					'campaign' => 'cross-promo-urm',
					'medium'   => 'evf-free-notice',
				),
			)
		);
		$url = ( new CrossPromo() )->get_notice()['buttons']['pro']['url'];
		$this->assertStringContainsString( 'utm_campaign=cross-promo-urm', $url );
		$this->assertStringContainsString( 'utm_medium=evf-free-notice', $url );
		$this->assertStringNotContainsString( wp_parse_url( home_url(), PHP_URL_HOST ), str_replace( 'https://example.org', '', $url ) );
	}

	public function test_events_are_recorded_once_and_reported_by_the_source_product() {
		$this->free_with_competitor();
		$this->add_source( 'other-product/other-product.php' );
		$module = \ThemeGrillSDK\Common\ModuleFactory::get_module( 'everest-forms', 'cross_promo' );

		// Activated before the notice was shown: not our doing.
		$module->record_activation( 'user-registration/user-registration.php' );
		$this->assertSame( array(), $module->add_logger_data( array() ) );

		get_echo( array( $module, 'render' ), array( $module->get_notice() ) );
		$module->record_activation( 'akismet/akismet.php' );
		$this->assertSame( array( 'shown' ), array_keys( $module->add_logger_data( array() )['cross_promo']['evf-to-urm'] ) );

		$module->record_activation( 'user-registration/user-registration.php' );
		$stats = $module->add_logger_data( array( 'kept' => 1 ) );
		$this->assertSame( 1, $stats['kept'] );
		$this->assertSame( array( 'shown', 'activated' ), array_keys( $stats['cross_promo']['evf-to-urm'] ) );

		$stats['cross_promo']['evf-to-urm']['shown'] = 5;
		update_option( CrossPromo::STATS_OPTION, $stats['cross_promo'] );
		get_echo( array( $module, 'render' ), array( $module->get_notice() ) );
		$this->assertSame( 5, get_option( CrossPromo::STATS_OPTION )['evf-to-urm']['shown'] );

		$other = \ThemeGrillSDK\Common\ModuleFactory::get_module( 'other-product', 'cross_promo' );
		$this->assertSame( array(), $other->add_logger_data( array() ) );
	}

	/**
	 * Call the AJAX handler and return the address it redirects to.
	 */
	private function act( $do, $nonce_for = null ) {
		$_GET = array(
			'promo' => 'evf-to-urm',
			'do'    => $do,
		);

		$_REQUEST['_wpnonce'] = wp_create_nonce( CrossPromo::ACTION . '_' . ( $nonce_for ? $nonce_for : $do ) . '_evf-to-urm' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new RuntimeException( $location );
			}
		);

		try {
			( new CrossPromo() )->handle_action();
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			$_GET = array();
			unset( $_REQUEST['_wpnonce'] );
		}
	}

	public function test_click_and_dismiss() {
		$this->free_with_competitor();

		$this->assertSame( 'https://example.org/pricing/', $this->act( 'pro' ) );
		$this->assertSame( array( 'clicked' ), array_keys( get_option( CrossPromo::STATS_OPTION )['evf-to-urm'] ) );
		$this->assertTrue( $this->shown() );

		$this->act( 'dismiss' );
		$this->assertSame( array( 'clicked', 'dismissed' ), array_keys( get_option( CrossPromo::STATS_OPTION )['evf-to-urm'] ) );
		$this->assertFalse( $this->shown() );
	}

	public function test_actions_need_the_right_nonce() {
		$this->free_with_competitor();

		$this->expectException( WPDieException::class );
		$this->act( 'dismiss', 'pro' );
	}

	public function test_actions_need_an_administrator() {
		$this->free_with_competitor();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->expectException( WPDieException::class );
		$this->act( 'dismiss' );
	}
}
