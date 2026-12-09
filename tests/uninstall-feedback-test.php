<?php
/**
 * Uninstall feature test.
 *
 * @package ThemeGrillSDK
 */

/**
 * Test Uninstall feedback feature.
 */
class UninstallFeedback_Test extends WP_UnitTestCase {


	/**
	 * Test product from partner loading.
	 */
	public function test_product_partner_module_loading() {

		$file = __DIR__ . '/sample_products/sample_theme_external/style.css';

		\ThemeGrillSDK\Loader::add_product( $file );

		$modules = \ThemeGrillSDK\Common\ModuleFactory::get_modules_map();

		$this->assertArrayHasKey( 'sample_theme_external', $modules );
		$modules['sample_theme_external'] = array_filter(
			$modules['sample_theme_external'],
			[ $this, 'filter_value' ]
		);
		$this->assertCount( 0, $modules['sample_theme_external'] );
	}

	private function filter_value( $value ) {
		if ( ! is_object( $value ) ) {
			return false;
		}

		return ( get_class( $value ) === 'ThemeGrillSDK\\Modules\\UninstallFeedback' );
	}
	/**
	 * Test product from partner loading.
	 */
	public function test_un_feedback_product_loading() {

		$file = __DIR__ . '/sample_products/sample_theme/style.css';
		global $pagenow;
		$pagenow = 'theme-install.php';
		\ThemeGrillSDK\Loader::add_product( $file );

		$modules = \ThemeGrillSDK\Common\ModuleFactory::get_modules_map();

		$this->assertArrayHasKey( 'sample_theme', $modules );
		$modules['sample_theme'] = array_filter(
			$modules['sample_theme'],
			[ $this, 'filter_value' ]
		);
		$this->assertCount( 1, $modules['sample_theme'] );
	}

	/**
	 * Test if uninstall feedback is disabled on partners.
	 */
	public function test_un_feedback_can_load_partner() {

		$file    = __DIR__ . '/sample_products/sample_theme_external/style.css';
		$product = new \ThemeGrillSDK\Product( $file );

		$this->assertFalse( ( new \ThemeGrillSDK\Modules\UninstallFeedback() )->can_load( $product ) );
	}


	/**
	 * Test if  uninstall feedback  should load for non whitelisted pages.
	 */
	public function test_un_feedback_load_non_pages() {

		$file    = __DIR__ . '/sample_products/sample_theme/style.css';
		$product = new \ThemeGrillSDK\Product( $file );
		global $pagenow;
		$pagenow = 'index.php';
		$this->assertFalse( ( new \ThemeGrillSDK\Modules\UninstallFeedback() )->can_load( $product ) );
	}

	/**
	 * Test if  uninstall feedback  should load for plugins listing.
	 */
	public function test_un_feedback_load_plugins_pages() {

		$file    = __DIR__ . '/sample_products/sample_plugin/plugin-file.php';
		$product = new \ThemeGrillSDK\Product( $file );
		global $pagenow;
		$pagenow = 'plugins.php';

		$this->assertTrue( ( new \ThemeGrillSDK\Modules\UninstallFeedback() )->can_load( $product ) );
		$this->assertInstanceOf( 'ThemeGrillSDK\\Modules\\UninstallFeedback', ( new \ThemeGrillSDK\Modules\UninstallFeedback() )->load( $product ) );
	}

	/**
	 * Test if  uninstall feedback  should load for themes install.
	 */
	public function test_un_feedback_load_themes_pages() {

		$file    = __DIR__ . '/sample_products/sample_theme/style.css';
		$product = new \ThemeGrillSDK\Product( $file );
		global $pagenow;
		$pagenow = 'theme-install.php';

		$this->assertTrue( ( new \ThemeGrillSDK\Modules\UninstallFeedback() )->can_load( $product ) );
		$this->assertInstanceOf( 'ThemeGrillSDK\\Modules\\UninstallFeedback', ( new \ThemeGrillSDK\Modules\UninstallFeedback() )->load( $product ) );
	}

	/**
	 * Test if  uninstall feedback  loads on ajax requests.
	 */
	public function test_un_feedback_load_ajax() {

		$file    = __DIR__ . '/sample_products/sample_theme/style.css';
		$product = new \ThemeGrillSDK\Product( $file );

		define( 'DOING_AJAX', true );

		$this->assertTrue( ( new \ThemeGrillSDK\Modules\UninstallFeedback() )->can_load( $product ) );
		$this->assertInstanceOf( 'ThemeGrillSDK\\Modules\\UninstallFeedback', ( new \ThemeGrillSDK\Modules\UninstallFeedback() )->load( $product ) );
	}

	/**
	 * Number of feedback API requests made during a test.
	 *
	 * @var int
	 */
	private $api_calls = 0;

	/**
	 * Last body sent to the feedback API.
	 *
	 * @var array
	 */
	private $api_body = array();

	/**
	 * Run post_deactivate() as the AJAX handler would and return the decoded response.
	 *
	 * @param array $post Request fields.
	 *
	 * @return array Decoded JSON response.
	 */
	private function send_feedback( $post ) {
		$file    = __DIR__ . '/sample_products/sample_plugin/plugin_file.php';
		$product = new \ThemeGrillSDK\Product( $file );
		$module  = new \ThemeGrillSDK\Modules\UninstallFeedback();
		$module->load( $product );

		$this->api_calls = 0;
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( \ThemeGrillSDK\Modules\UninstallFeedback::FEEDBACK_ENDPOINT === $url ) {
					++$this->api_calls;
					$this->api_body = json_decode( $args['body'], true );
				}

				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post['nonce'] = wp_create_nonce( \ThemeGrillSDK\Modules\UninstallFeedback::class );
		$_POST         = $post;
		$_REQUEST      = $post;

		ob_start();
		try {
			$module->post_deactivate();
		} catch ( \WPDieException $e ) {
			unset( $e ); // wp_send_json() ends the request through wp_die().
		}

		return json_decode( ob_get_clean(), true );
	}

	/**
	 * Add the WP AJAX die handler so wp_send_json() does not exit PHPUnit.
	 */
	public function set_up() {
		parent::set_up();
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return function ( $message ) {
					throw new \WPDieException( (string) $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				};
			}
		);
		add_filter( 'wp_doing_ajax', '__return_true' );
	}

	/**
	 * Reset request state.
	 */
	public function tear_down() {
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * "Other" with fewer than 10 non-whitespace characters is rejected and never sent.
	 */
	public function test_other_below_minimum_is_rejected() {
		$response = $this->send_feedback(
			array(
				'id'   => '999',
				'msg'  => 'a b c   d e f',
				'type' => 'plugin',
				'key'  => 'sample_plugin',
			)
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame( 0, $this->api_calls );
	}

	/**
	 * Padding with whitespace or newlines does not satisfy the minimum.
	 */
	public function test_other_whitespace_padding_is_rejected() {
		$response = $this->send_feedback(
			array(
				'id'   => '999',
				'msg'  => "ab\n\n\t        \n   cd",
				'type' => 'plugin',
				'key'  => 'sample_plugin',
			)
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame( 0, $this->api_calls );
	}

	/**
	 * Characters the browser and the server must both treat as whitespace.
	 *
	 * @dataProvider unicode_whitespace
	 *
	 * @param string $space Whitespace character.
	 */
	public function test_other_unicode_whitespace_is_not_counted( $space ) {
		$response = $this->send_feedback(
			array(
				'id'   => '999',
				'msg'  => 'abcdefghi' . $space,
				'type' => 'plugin',
				'key'  => 'sample_plugin',
			)
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame( 0, $this->api_calls );
	}

	/**
	 * Whitespace characters where JS and PCRE defaults used to disagree.
	 *
	 * @return array
	 */
	public function unicode_whitespace() {
		return array(
			'next line'         => array( "\u{0085}" ),
			'zero width nbsp'   => array( "\u{FEFF}" ),
			'no-break space'    => array( "\u{00A0}" ),
			'ideographic space' => array( "\u{3000}" ),
			'line separator'    => array( "\u{2028}" ),
		);
	}

	/**
	 * Tags and percent-encoded octets are removed by sanitizing, so they must not count.
	 *
	 * @dataProvider stripped_input
	 *
	 * @param string $msg Raw comment.
	 */
	public function test_other_ignores_stripped_markup( $msg ) {
		$response = $this->send_feedback(
			array(
				'id'   => '999',
				'msg'  => $msg,
				'type' => 'plugin',
				'key'  => 'sample_plugin',
			)
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame( 0, $this->api_calls );
	}

	/**
	 * Inputs that look long in the browser but are short once sanitized.
	 *
	 * @return array
	 */
	public function stripped_input() {
		return array(
			'tag'            => array( 'broken <br>' ),
			'script block'   => array( '<script>alert(1)</script>abc' ),
			'percent octets' => array( 'abc%20%41%42%43de' ),
			'nested octets'  => array( '%%4141abcdefg' ),
			'quoted gt'      => array( 'abcdefgh <a title=">">' ),
		);
	}

	/**
	 * A missing comment on "Other" is rejected.
	 */
	public function test_other_without_comment_is_rejected() {
		$response = $this->send_feedback(
			array(
				'id'   => '999',
				'type' => 'plugin',
				'key'  => 'sample_plugin',
			)
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame( 0, $this->api_calls );
	}

	/**
	 * "Other" with 10 or more non-whitespace characters is sent.
	 */
	public function test_other_at_minimum_is_sent() {
		$response = $this->send_feedback(
			array(
				'id'   => '999',
				'msg'  => 'abcde fghij',
				'type' => 'plugin',
				'key'  => 'sample_plugin',
			)
		);

		$this->assertSame( array(), $response );
		$this->assertSame( 1, $this->api_calls );
		$this->assertSame( 'abcde fghij', $this->api_body['comment'] );
		$this->assertSame( '999', $this->api_body['id'] );
	}

	/**
	 * Multibyte characters count once each, matching the client-side counter.
	 */
	public function test_other_counts_multibyte_characters_once() {
		$this->send_feedback(
			array(
				'id'   => '999',
				'msg'  => 'काम गर्दैन भन्ने',
				'type' => 'plugin',
				'key'  => 'sample_plugin',
			)
		);

		$this->assertSame( 1, $this->api_calls );
	}

	/**
	 * Options 3-6 accept an empty comment.
	 *
	 * @dataProvider optional_option_ids
	 *
	 * @param string $id Option id.
	 */
	public function test_optional_options_pass_with_empty_comment( $id ) {
		$this->send_feedback(
			array(
				'id'   => $id,
				'msg'  => '',
				'type' => 'plugin',
				'key'  => 'sample_plugin',
			)
		);

		$this->assertSame( 1, $this->api_calls );
		$this->assertSame( $id, $this->api_body['id'] );
		$this->assertSame( '', $this->api_body['comment'] );
	}

	/**
	 * Optional option ids.
	 *
	 * @return array
	 */
	public function optional_option_ids() {
		return array(
			array( '3' ),
			array( '4' ),
			array( '5' ),
			array( '6' ),
		);
	}

	/**
	 * The theme drawer keeps its previous behaviour: a short "Other" is still sent.
	 */
	public function test_theme_other_is_not_length_checked() {
		$this->send_feedback(
			array(
				'id'   => '999',
				'msg'  => 'x',
				'type' => 'theme',
				'key'  => 'sample_plugin',
			)
		);

		$this->assertSame( 1, $this->api_calls );
	}

	/**
	 * New labels are present and option ids are unchanged.
	 */
	public function test_labels() {
		$labels = \ThemeGrillSDK\Loader::$labels['uninstall'];

		$this->assertSame( 'Quick feedback before you go', $labels['heading_plugin'] );
		$this->assertSame( 'I have a different reason', $labels['options']['id999']['title'] );
		$this->assertSame( 'Takes about 10 seconds', $labels['time_note'] );
		$this->assertSame( array( 'id3', 'id4', 'id5', 'id6', 'id7', 'id8', 'id9', 'id10', 'id999' ), array_keys( $labels['options'] ) );
		$this->assertSame( 'Which plugin? (optional)', $labels['options']['id3']['placeholder'] );
	}
}
