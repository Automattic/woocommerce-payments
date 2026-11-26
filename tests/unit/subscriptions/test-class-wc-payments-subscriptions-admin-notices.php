<?php
/**
 * Class WC_Payments_Subscriptions_Admin_Notices_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Internal\Proxy\LegacyProxy;
use WCPay\Internal\Service\BundledSubscriptionsStateService;

require_once WCPAY_ABSPATH . 'includes/subscriptions/class-wc-payments-subscriptions-admin-notices.php';

/**
 * WC_Payments_Subscriptions_Admin_Notices unit tests.
 */
class WC_Payments_Subscriptions_Admin_Notices_Test extends WCPAY_UnitTestCase {
	/**
	 * Notices under test, with the installed-plugin lookup under the test's control.
	 *
	 * @var WC_Payments_Subscriptions_Admin_Notices|MockObject
	 */
	private $notices;

	/**
	 * Snapshot the observation service returns, or null.
	 *
	 * @var array|null
	 */
	private $snapshot = null;

	/**
	 * Whether the observation service finds the snapshot current.
	 *
	 * @var bool
	 */
	private $is_current = true;

	/**
	 * Plugin file reported as installed for WooCommerce Subscriptions, or null.
	 *
	 * @var string|null
	 */
	private $installed_plugin_file = null;

	/**
	 * Whether the installed WooCommerce Subscriptions is reported as active.
	 *
	 * @var bool
	 */
	private $installed_plugin_active = false;

	public function set_up() {
		$this->capture_option_cache( WC_Payments_Features::STRIPE_BILLING_FLAG_NAME );
		parent::set_up();
		$this->restore_captured_option_cache_on_tear_down();

		// Only reading the stored snapshot and comparing it with the site are replaced.
		$state = $this->getMockBuilder( BundledSubscriptionsStateService::class )
			->setConstructorArgs( [ new LegacyProxy() ] )
			->onlyMethods( [ 'get_snapshot', 'is_current' ] )
			->getMock();
		$state->method( 'get_snapshot' )->willReturnCallback(
			function () {
				return $this->snapshot;
			}
		);
		$state->method( 'is_current' )->willReturnCallback(
			function () {
				return $this->is_current;
			}
		);

		$this->notices = $this->getMockBuilder( WC_Payments_Subscriptions_Admin_Notices::class )
			->setConstructorArgs( [ $state ] )
			->onlyMethods( [ 'get_subscriptions_plugin_file', 'is_plugin_active' ] )
			->getMock();
		$this->notices->method( 'get_subscriptions_plugin_file' )->willReturnCallback(
			function () {
				return $this->installed_plugin_file;
			}
		);
		$this->notices->method( 'is_plugin_active' )->willReturnCallback(
			function () {
				return $this->installed_plugin_active;
			}
		);

		$this->login_as( 'administrator' );
	}

	public function test_keeps_the_original_callback_removable() {
		$this->notices->init_hooks();

		// Code written for the old notice unhooks it at the default priority.
		$this->assertTrue( remove_action( 'admin_notices', [ $this->notices, 'display_stripe_billing_deprecation_notice' ] ) );
	}

	/**
	 * @return array
	 */
	public function provide_messages(): array {
		return [
			'built-in engine, some subscriptions linked' => [
				BundledSubscriptionsStateService::ENGINE_WOOPAYMENTS_CORE,
				3,
				2,
				[
					'This store has 5 subscriptions that depend on the subscriptions feature built into WooPayments.',
					'3 of them are linked to Stripe Billing.',
				],
				'They are all linked',
			],
			'built-in engine, none linked'               => [
				BundledSubscriptionsStateService::ENGINE_WOOPAYMENTS_CORE,
				0,
				2,
				[ 'This store has 2 subscriptions that depend on the subscriptions feature built into WooPayments.' ],
				'Stripe Billing',
			],
			'no engine, one linked subscription'         => [
				BundledSubscriptionsStateService::ENGINE_NONE,
				1,
				0,
				[
					'This store has 1 subscription, but no subscriptions extension is active, so WooCommerce cannot record or manage its renewals here.',
					'It is linked to Stripe Billing.',
				],
				'of them',
			],
			// With the built-in option off, only subscriptions linked to Stripe Billing are counted.
			'no engine, other subscriptions not counted' => [
				BundledSubscriptionsStateService::ENGINE_NONE,
				2,
				null,
				[
					'This store has 2 subscriptions linked to Stripe Billing, but no subscriptions extension is active, so WooCommerce cannot record or manage their renewals here.',
					'Once WooCommerce Subscriptions is active, you can move them to its own billing',
				],
				'They are all linked',
			],
		];
	}

	/**
	 * @dataProvider provide_messages
	 */
	public function test_tells_a_store_whose_subscriptions_depend_on_the_built_in_feature_to_install_woocommerce_subscriptions( string $engine, int $linked, ?int $other_live, array $expected_sentences, string $unexpected ) {
		$this->given_snapshot( $engine, $linked, $other_live );

		$output = $this->render();

		$this->assertStringContainsString( 'notice-warning', $output );
		$this->assertStringContainsString( '<h2>Install WooCommerce Subscriptions to keep your subscriptions running</h2>', $output );
		foreach ( $expected_sentences as $sentence ) {
			$this->assertStringContainsString( $sentence, $this->text_of( $output ) );
		}
		$this->assertStringNotContainsString( $unexpected, $this->text_of( $output ) );
	}

	/**
	 * @return array
	 */
	public function provide_install_actions(): array {
		$standard_file = WC_Payments_Subscriptions_Admin_Notices::SUBSCRIPTIONS_PLUGIN_FILE;
		$install       = 'Install WooCommerce Subscriptions to keep your subscriptions running';
		$activate      = 'Activate WooCommerce Subscriptions to keep your subscriptions running';

		// Installed plugin file, user role, then the expected heading, plain text and links (label => URL, whether a button).
		return [
			'not installed, administrator' => [
				null,
				'administrator',
				$install,
				'',
				[
					'Get WooCommerce Subscriptions' => [ 'https://woocommerce.com/products/woocommerce-subscriptions/', true ],
					'Install it from your WooCommerce.com subscriptions' => [ 'admin.php?page=wc-admin&tab=my-subscriptions&path=/extensions', false ],
				],
			],
			'not installed, shop manager'  => [ null, 'shop_manager', $install, 'Ask a site administrator to install it.', [] ],
			'installed, administrator'     => [
				$standard_file,
				'administrator',
				$activate,
				'',
				[
					'Activate WooCommerce Subscriptions' => [ 'plugins.php?action=activate&plugin=woocommerce-subscriptions/woocommerce-subscriptions.php&_wpnonce=valid', true ],
				],
			],
			'installed, shop manager'      => [ $standard_file, 'shop_manager', $activate, 'Ask a site administrator to activate it.', [] ],
			'installed in another folder'  => [
				'renamed-folder/woocommerce-subscriptions.php',
				'administrator',
				$activate,
				'WooCommerce Subscriptions is installed in the folder "renamed-folder". Rename the folder to "woocommerce-subscriptions" before activating it.',
				[
					'Contact WooPayments support' => [ 'https://woocommerce.com/my-account/contact-support/', false ],
				],
			],
		];
	}

	/**
	 * @dataProvider provide_install_actions
	 */
	public function test_offers_what_the_user_can_do_to_run_woocommerce_subscriptions( ?string $plugin_file, string $role, string $expected_heading, string $expected_text, array $expected_links ) {
		$this->login_as( $role );
		$this->installed_plugin_file = $plugin_file;
		$this->given_snapshot( BundledSubscriptionsStateService::ENGINE_WOOPAYMENTS_CORE, 1, 0 );

		$output = $this->render();

		$this->assertStringContainsString( '<h2>' . $expected_heading . '</h2>', $output );
		$this->assertStringContainsString( $expected_text, $this->text_of( $output ) );
		$expected = [];
		foreach ( $expected_links as $label => [ $url, $is_button ] ) {
			$expected[ $label ] = [ $this->describe_url( 0 === strpos( $url, 'https://' ) ? $url : admin_url( $url ) ), $is_button ];
		}
		$this->assertSame( $expected, $this->links_of( $output ) );
	}

	/**
	 * @return array
	 */
	public function provide_stripe_billing_settings(): array {
		return [
			'Stripe Billing setting off' => [ '0', true ],
			'Stripe Billing setting on'  => [ '1', false ],
		];
	}

	/**
	 * @dataProvider provide_stripe_billing_settings
	 */
	public function test_suggests_migrating_only_when_woocommerce_subscriptions_runs_them_without_stripe_billing( string $setting, bool $expected ) {
		update_option( WC_Payments_Features::STRIPE_BILLING_FLAG_NAME, $setting );
		$this->given_snapshot( BundledSubscriptionsStateService::ENGINE_WC_SUBSCRIPTIONS, 2, null );

		$output = $this->render();

		if ( ! $expected ) {
			$this->assertSame( '', $output );
			return;
		}
		$this->assertStringContainsString( 'notice-info', $output );
		$this->assertStringContainsString( 'Subscriptions on this store are linked to Stripe Billing.', $this->text_of( $output ) );
		// The migration tool counts subscriptions in every status, so the notice gives no count of its own.
		$this->assertStringNotContainsString( '2', $this->text_of( $output ) );
		$this->assertSame(
			[ 'Open the migration tool' => [ $this->describe_url( admin_url( 'admin.php?page=wc-status&tab=tools' ) ), false ] ],
			$this->links_of( $output )
		);
	}

	/**
	 * @return array
	 */
	public function provide_silent_cases(): array {
		$core = BundledSubscriptionsStateService::ENGINE_WOOPAYMENTS_CORE;

		// Snapshot (engine, linked, other live, age), whether it is current, role, active plugin file.
		return [
			'nothing stored'                      => [ null, true, 'administrator', null ],
			'observation no longer current'       => [ [ $core, 1, 0 ], false, 'administrator', null ],
			'observation older than a week'       => [ [ $core, 1, 0, 8 * DAY_IN_SECONDS ], true, 'administrator', null ],
			'nothing found'                       => [ [ $core, 0, 0 ], true, 'administrator', null ],
			'another core runs the subscriptions' => [ [ BundledSubscriptionsStateService::ENGINE_OTHER_CORE, 2, null ], true, 'administrator', null ],
			'user cannot manage WooCommerce'      => [ [ $core, 1, 0 ], true, 'editor', null ],
			// Its own notice tells administrators what it needs.
			'WooCommerce Subscriptions is active but stopped' => [ [ BundledSubscriptionsStateService::ENGINE_NONE, 0, 2 ], true, 'administrator', WC_Payments_Subscriptions_Admin_Notices::SUBSCRIPTIONS_PLUGIN_FILE ],
		];
	}

	/**
	 * @dataProvider provide_silent_cases
	 */
	public function test_says_nothing_when_there_is_nothing_reliable_to_say( ?array $snapshot, bool $current, string $role, ?string $active_plugin_file ) {
		$this->login_as( $role );
		$this->is_current = $current;
		if ( null !== $snapshot ) {
			$this->given_snapshot( ...$snapshot );
		}
		if ( null !== $active_plugin_file ) {
			$this->installed_plugin_file   = $active_plugin_file;
			$this->installed_plugin_active = true;
		}

		$this->assertSame( '', $this->render() );
	}

	public function test_stays_off_the_page_that_says_built_in_subscriptions_are_no_longer_available() {
		$this->given_snapshot( BundledSubscriptionsStateService::ENGINE_WOOPAYMENTS_CORE, 1, 0 );
		$this->assertStringContainsString( 'notice-warning', $this->render() );

		$previous_get = $_GET;
		// Where WC_Payments_Subscriptions_Disabler sends old subscription screens.
		$_GET = [
			'page'                        => 'wc-settings',
			'tab'                         => 'checkout',
			'section'                     => 'woocommerce_payments',
			'wcpay_subscription_disabled' => '1',
		];
		try {
			$output = $this->render();
		} finally {
			$_GET = $previous_get;
		}

		$this->assertSame( '', $output );
	}

	public function test_says_stripe_billing_may_keep_collecting_when_no_engine_records_linked_subscriptions() {
		$this->given_snapshot( BundledSubscriptionsStateService::ENGINE_NONE, 2, 1 );

		$output = $this->render();

		$this->assertStringContainsString( "Stripe Billing may continue collecting payments. Check Payments > Transactions for successful charges. WooCommerce won't automatically create the missing renewal orders.", $this->text_of( $output ) );
		$this->assertArrayHasKey( 'View transactions', $this->links_of( $output ) );
	}

	/**
	 * Shop managers don't see WooCommerce Subscriptions' own notice, and only WooPayments knows Stripe Billing may
	 * still be collecting payments.
	 */
	public function test_still_warns_about_stripe_billing_when_woocommerce_subscriptions_is_active_but_stopped() {
		$this->login_as( 'shop_manager' );
		$this->installed_plugin_file   = WC_Payments_Subscriptions_Admin_Notices::SUBSCRIPTIONS_PLUGIN_FILE;
		$this->installed_plugin_active = true;
		$this->given_snapshot( BundledSubscriptionsStateService::ENGINE_NONE, 2, 1 );

		$output = $this->render();

		$this->assertStringContainsString( '<h2>Renewals of your Stripe Billing subscriptions are not being recorded</h2>', $output );
		$this->assertStringContainsString( "2 subscriptions on this store are linked to Stripe Billing, but WooCommerce Subscriptions isn't running, so WooCommerce can't record their renewals. Stripe Billing may continue collecting payments.", $this->text_of( $output ) );
		$this->assertSame(
			[ 'View transactions' => [ $this->describe_url( admin_url( 'admin.php?page=wc-admin&path=/payments/transactions' ) ), false ] ],
			$this->links_of( $output )
		);
		$this->assertStringNotContainsString( 'Remind me in a week', $output );
	}

	public function test_the_no_engine_billing_warning_cannot_be_snoozed() {
		$this->given_snapshot( BundledSubscriptionsStateService::ENGINE_NONE, 1, null );
		$this->hide( WC_Payments_Subscriptions_Admin_Notices::LEVEL_WARNING );

		$output = $this->render();

		$this->assertStringContainsString( 'Stripe Billing may continue collecting payments.', $output );
		$this->assertStringNotContainsString( 'Remind me in a week', $output );
	}

	public function test_a_no_engine_warning_without_linked_subscriptions_can_still_be_snoozed() {
		$this->given_snapshot( BundledSubscriptionsStateService::ENGINE_NONE, 0, 2 );
		$this->assertStringContainsString( 'Remind me in a week', $this->render() );

		$this->hide( WC_Payments_Subscriptions_Admin_Notices::LEVEL_WARNING );

		$this->assertSame( '', $this->render() );
	}

	public function test_reminds_a_week_after_a_warning_is_hidden() {
		$this->given_snapshot( BundledSubscriptionsStateService::ENGINE_WOOPAYMENTS_CORE, 1, 0 );

		$this->hide( WC_Payments_Subscriptions_Admin_Notices::LEVEL_WARNING );

		$this->assertSame( '', $this->render() );
		$hidden = get_user_option( WC_Payments_Subscriptions_Admin_Notices::HIDDEN_USER_OPTION );
		$this->assertSame( 'warning', $hidden['level'] );
		$this->assertEqualsWithDelta( time() + 7 * DAY_IN_SECONDS, $hidden['until'], 5 );

		// A week later.
		$hidden['until'] = time() - 1;
		update_user_option( get_current_user_id(), WC_Payments_Subscriptions_Admin_Notices::HIDDEN_USER_OPTION, $hidden );
		$this->assertStringContainsString( 'Install WooCommerce Subscriptions', $this->render() );
	}

	public function test_hiding_the_information_notice_does_not_hide_a_warning() {
		$this->given_snapshot( BundledSubscriptionsStateService::ENGINE_WC_SUBSCRIPTIONS, 1, null );
		$this->assertStringContainsString( 'notice-info', $this->render() );

		$this->hide( WC_Payments_Subscriptions_Admin_Notices::LEVEL_INFO );
		$this->assertSame( '', $this->render() );

		$this->given_snapshot( BundledSubscriptionsStateService::ENGINE_WOOPAYMENTS_CORE, 1, 0 );
		$this->assertStringContainsString( 'notice-warning', $this->render() );
	}

	public function test_ignores_hide_requests_without_a_valid_nonce() {
		$this->with_request(
			[
				WC_Payments_Subscriptions_Admin_Notices::HIDE_QUERY_ARG => WC_Payments_Subscriptions_Admin_Notices::LEVEL_WARNING,
				WC_Payments_Subscriptions_Admin_Notices::NONCE_NAME     => 'not-a-nonce',
			]
		);

		$this->assertFalse( get_user_option( WC_Payments_Subscriptions_Admin_Notices::HIDDEN_USER_OPTION ) );
	}

	/**
	 * Makes the observation service return a current snapshot.
	 *
	 * @param string   $engine      Engine.
	 * @param int      $linked      Linked count.
	 * @param int|null $other_live  Other live count.
	 * @param int      $age         Seconds since it was taken.
	 */
	private function given_snapshot( string $engine, int $linked, ?int $other_live, int $age = 0 ) {
		$this->snapshot = [
			'checked_at' => time() - $age,
			'engine'     => $engine,
			'storage'    => BundledSubscriptionsStateService::STORAGE_POSTS,
			'flag'       => true,
			'linked'     => $linked,
			'other_live' => $other_live,
			'failed'     => false,
		];
	}

	/**
	 * Logs in a new user with a role.
	 *
	 * @param string $role The role.
	 */
	private function login_as( string $role ) {
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
	}

	/**
	 * Hides the notice through its nonce-protected link.
	 *
	 * @param string $level Level to hide.
	 */
	private function hide( string $level ) {
		$this->with_request(
			[
				WC_Payments_Subscriptions_Admin_Notices::HIDE_QUERY_ARG => $level,
				WC_Payments_Subscriptions_Admin_Notices::NONCE_NAME     => wp_create_nonce( WC_Payments_Subscriptions_Admin_Notices::NONCE_ACTION ),
			]
		);
	}

	/**
	 * Handles a hide request with these query arguments, then puts the request back.
	 *
	 * @param array $query Query arguments.
	 */
	private function with_request( array $query ) {
		$previous_get = $_GET;
		$_GET         = $query;
		try {
			$this->notices->handle_hide_request();
		} finally {
			$_GET = $previous_get;
		}
	}

	/**
	 * Renders the notice and returns its markup.
	 *
	 * @return string
	 */
	private function render(): string {
		ob_start();
		$this->notices->display_stripe_billing_deprecation_notice();
		return (string) ob_get_clean();
	}

	/**
	 * The notice's text, as a reader sees it.
	 *
	 * @param string $output Notice markup.
	 *
	 * @return string
	 */
	private function text_of( string $output ): string {
		return html_entity_decode( wp_strip_all_tags( $output ), ENT_QUOTES );
	}

	/**
	 * The notice's action links, without the link that hides it.
	 *
	 * @param string $output Notice markup.
	 *
	 * @return array Label => [ URL from describe_url(), whether it is a button ].
	 */
	private function links_of( string $output ): array {
		preg_match_all( '#<a href="([^"]*)"( class="button button-primary")?>\s*([^<]*?)\s*</a>#', $output, $matches, PREG_SET_ORDER );

		$links = [];
		foreach ( $matches as [ , $href, $button, $label ] ) {
			[ $address, $query ] = $this->describe_url( html_entity_decode( $href, ENT_QUOTES ) );
			if ( isset( $query['_wpnonce'] ) ) {
				// Nonces change per request; what matters is whether this one lets the user activate the linked plugin.
				$query['_wpnonce'] = 1 === wp_verify_nonce( $query['_wpnonce'], 'activate-plugin_' . ( $query['plugin'] ?? '' ) ) ? 'valid' : 'invalid';
			}
			$links[ html_entity_decode( $label, ENT_QUOTES ) ] = [ [ $address, $query ], '' !== $button ];
		}
		unset( $links['Remind me in a week'], $links['Hide this message'] );

		return $links;
	}

	/**
	 * A URL as its address and decoded query arguments.
	 *
	 * @param string $url The URL.
	 *
	 * @return array
	 */
	private function describe_url( string $url ): array {
		$query = [];
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		ksort( $query );

		return [ strtok( $url, '?' ), $query ];
	}
}
