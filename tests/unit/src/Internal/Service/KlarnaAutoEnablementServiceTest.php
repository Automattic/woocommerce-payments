<?php
/**
 * Class KlarnaAutoEnablementServiceTest
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Service;

use Automattic\WooCommerce\Admin\Notes\Notes;
use PHPUnit\Framework\MockObject\MockObject;
use WC_Payment_Gateway_WCPay;
use WC_Payments;
use WC_Payments_Account;
use WC_Payments_Notes_Klarna_Auto_Enabled;
use WCPay\Core\Mode;
use WCPay\Duplicates_Detection_Service;
use WCPay\Internal\Logger;
use WCPay\Internal\Proxy\LegacyProxy;
use WCPay\Internal\Service\KlarnaAutoEnablementService;
use WCPay\Internal\Service\PaymentMethodCapabilityRequestService;
use WCPay\MultiCurrency\MultiCurrency;
use WC_Helper_Persistent_Object_Cache;
use WCPAY_UnitTestCase;

/**
 * KlarnaAutoEnablementService unit tests.
 */
class KlarnaAutoEnablementServiceTest extends WCPAY_UnitTestCase {
	const OTHER_REQUEST_OPTION                = 'wcpay_klarna_auto_enablement_test_other_option';
	const ACCOUNT_CURRENCY                    = 'USD';
	const OTHER_CURRENCY                      = 'EUR';
	const ACCOUNT_FLAG                        = 'klarna_auto_enablement_promo';
	const OPTION_NAME                         = 'wcpay_klarna_auto_enablement_promo';
	const DISMISSED_NAME                      = 'wcpay_klarna_auto_enablement_promo_dismissed';
	const PLUGIN_VERSION                      = '11.4.0';
	const PAYMENT_METHOD                      = 'klarna';
	const CAPABILITY_KEY                      = 'klarna_payments';
	const SETTINGS_KEY                        = 'woocommerce_test_gateway_settings';
	const MAIN_GATEWAY_ID                     = 'wcpay_klarna_auto_enablement_test_main';
	const DUE_RETRY_STATE                     = [
		'status'   => 'requested',
		'attempts' => 1,
		'retry_at' => 1,
	];
	const LIVE_ACCOUNT                        = [
		'is_live'          => true,
		'is_test_drive'    => false,
		self::ACCOUNT_FLAG => true,
	];
	const LIVE_ACCOUNT_WITH_ACTIVE_CAPABILITY = [
		'is_live'          => true,
		'is_test_drive'    => false,
		self::ACCOUNT_FLAG => true,
		'capabilities'     => [ self::CAPABILITY_KEY => 'active' ],
	];

	/**
	 * Service under test.
	 *
	 * @var KlarnaAutoEnablementService
	 */
	private $sut;

	/**
	 * @var PaymentMethodCapabilityRequestService|MockObject
	 */
	private $mock_capability_request_service;

	/**
	 * Whether the plugin is in live mode.
	 *
	 * @var bool
	 */
	private $live_mode;

	/**
	 * Payment methods the account offers.
	 *
	 * @var string[]
	 */
	private $available_payment_methods;

	/**
	 * Enabled payment method IDs, shared by every gateway mock like the synced gateway settings.
	 *
	 * @var string[]
	 */
	private $enabled_payment_method_ids;

	/**
	 * Whether the payment method's gateway is enabled.
	 *
	 * @var bool
	 */
	private $payment_method_gateway_enabled;

	/**
	 * Whether the legacy proxy returns a gateway for the payment method.
	 *
	 * @var bool
	 */
	private $payment_method_gateway_available;

	/**
	 * Cached account data, read when a capability request completes.
	 *
	 * @var array|bool
	 */
	private $account_data;

	/**
	 * Whether enabling the payment method's gateway throws.
	 *
	 * @var bool
	 */
	private $payment_method_gateway_enable_throws;

	/**
	 * Whether WooPayments is enabled.
	 *
	 * @var bool
	 */
	private $wcpay_enabled;

	/**
	 * Enabled Klarna gateways of other plugins, or null when looking them up fails.
	 *
	 * @var string[]|null
	 */
	private $other_klarna_gateways;

	/**
	 * Runs inside the payment method gateway's `enable()`, given that gateway, as WooCommerce's option hooks do.
	 *
	 * @var callable|null
	 */
	private $on_payment_method_gateway_enable;

	/**
	 * Multi-Currency instance the service finds, null when Multi-Currency is off.
	 *
	 * @var MultiCurrency|MockObject|null
	 */
	private $multi_currency;

	/**
	 * @var Logger|MockObject
	 */
	private $mock_logger;

	public function set_up() {
		parent::set_up();
		// The plugin's own instance of the service reacts to the same actions.
		remove_all_actions( PaymentMethodCapabilityRequestService::COMPLETED_ACTION );
		remove_all_actions( 'woocommerce_payments_account_refreshed' );

		$this->available_payment_methods            = [ 'card', self::PAYMENT_METHOD ];
		$this->enabled_payment_method_ids           = [ 'card' ];
		$this->payment_method_gateway_enabled       = false;
		$this->payment_method_gateway_available     = true;
		$this->payment_method_gateway_enable_throws = false;
		$this->account_data                         = self::LIVE_ACCOUNT;
		$this->multi_currency                       = null;
		$this->wcpay_enabled                        = true;
		$this->other_klarna_gateways                = [];
		$this->on_payment_method_gateway_enable     = null;
		update_option( 'woocommerce_currency', self::ACCOUNT_CURRENCY );

		$this->mock_capability_request_service = $this->createMock( PaymentMethodCapabilityRequestService::class );
		$this->live_mode                       = true;
		$mock_mode                             = $this->createMock( Mode::class );
		$mock_mode->method( 'is_live' )->willReturnCallback(
			function () {
				return $this->live_mode;
			}
		);

		$card_gateway = $this->create_gateway_mock();
		$card_gateway->method( 'get_upe_available_payment_methods' )->willReturnCallback(
			function () {
				return $this->available_payment_methods;
			}
		);

		$payment_method_gateway = $this->create_gateway_mock();
		$payment_method_gateway->method( 'enable' )->willReturnCallback(
			function () use ( &$payment_method_gateway ) {
				if ( $this->payment_method_gateway_enable_throws ) {
					throw new \Exception( 'Enabling failed.' );
				}
				$this->payment_method_gateway_enabled = true;
				if ( $this->on_payment_method_gateway_enable ) {
					( $this->on_payment_method_gateway_enable )( $payment_method_gateway );
				}
			}
		);

		$mock_legacy_proxy = $this->createMock( LegacyProxy::class );
		$mock_legacy_proxy->method( 'call_static' )->willReturnCallback(
			function ( $class_name, $method_name ) use ( $card_gateway, $payment_method_gateway ) {
				$this->assertSame( WC_Payments::class, $class_name );
				if ( 'get_payment_gateway_by_id' === $method_name ) {
					return $this->payment_method_gateway_available ? $payment_method_gateway : null;
				}

				return [
					'card'               => $card_gateway,
					self::PAYMENT_METHOD => $payment_method_gateway,
				];
			}
		);

		$mock_legacy_proxy->method( 'call_function' )->willReturnCallback(
			function ( $name ) {
				$this->assertSame( 'WC_Payments_Multi_Currency', $name );
				return $this->multi_currency;
			}
		);

		$mock_account = $this->createMock( WC_Payments_Account::class );
		$mock_account->method( 'get_cached_account_data' )->willReturnCallback(
			function () {
				return $this->account_data;
			}
		);

		$this->mock_logger = $this->createMock( Logger::class );

		$this->sut = new KlarnaAutoEnablementService(
			$this->mock_capability_request_service,
			$card_gateway,
			$mock_account,
			$mock_mode,
			$mock_legacy_proxy,
			$this->mock_logger
		);
	}

	public function tear_down() {
		delete_option( self::OPTION_NAME );
		delete_option( self::DISMISSED_NAME );
		delete_option( self::SETTINGS_KEY );
		if ( class_exists( WC_Payments_Notes_Klarna_Auto_Enabled::class ) ) {
			WC_Payments_Notes_Klarna_Auto_Enabled::possibly_delete_note();
		}
		remove_all_actions( 'update_option_' . self::SETTINGS_KEY );
		remove_all_filters( 'wcpay_klarna_auto_enablement_requires_live_mode' );
		remove_all_actions( 'woocommerce_payments_account_refreshed' );
		remove_all_actions( PaymentMethodCapabilityRequestService::COMPLETED_ACTION );
		remove_all_actions( 'woocommerce_note_created' );

		parent::tear_down();
	}

	/**
	 * @dataProvider provider_account_refresh_moments
	 *
	 * @param bool $refreshed_before_hooks Whether the account was refreshed before the service registered its hooks.
	 */
	public function test_account_refresh_starts_promotion( bool $refreshed_before_hooks ) {
		$this->mock_capability_request_service
			->expects( $this->once() )
			->method( 'schedule_request' )
			->with( 'klarna', 'klarna_auto_enablement_promo' )
			->willReturn( true );

		if ( ! $refreshed_before_hooks ) {
			$this->sut->init_hooks();
		}
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Fires the documented action as the account service does.
		do_action( 'woocommerce_payments_account_refreshed', self::LIVE_ACCOUNT );
		if ( $refreshed_before_hooks ) {
			$this->sut->init_hooks();
		}

		$this->assertSame( [ 'status' => 'requested' ], get_option( self::OPTION_NAME ) );
	}

	public function provider_account_refresh_moments(): array {
		return [
			'after the hooks are registered'    => [ false ],
			'before, while gateways were built' => [ true ],
		];
	}

	public function test_refresh_with_flag_requests_capability() {
		$this->mock_capability_request_service
			->expects( $this->once() )
			->method( 'schedule_request' )
			->with( 'klarna', 'klarna_auto_enablement_promo' )
			->willReturn( true );

		$this->sut->maybe_start( self::LIVE_ACCOUNT );

		$this->assertSame( [ 'status' => 'requested' ], get_option( self::OPTION_NAME ) );
	}

	/**
	 * @dataProvider provider_accounts_without_flag
	 *
	 * @param mixed $account Account data.
	 */
	public function test_refresh_without_flag_does_nothing( $account ) {
		$this->mock_capability_request_service->expects( $this->never() )->method( 'schedule_request' );

		$this->sut->maybe_start( $account );

		$this->assertFalse( get_option( self::OPTION_NAME ) );
	}

	public function provider_accounts_without_flag(): array {
		return [
			'refresh failed' => [ false ],
			'flag missing'   => [ [ 'is_live' => true ] ],
			'flag false'     => [ array_merge( self::LIVE_ACCOUNT, [ self::ACCOUNT_FLAG => false ] ) ],
			'flag not bool'  => [ array_merge( self::LIVE_ACCOUNT, [ self::ACCOUNT_FLAG => '1' ] ) ],
		];
	}

	/**
	 * @dataProvider provider_non_live_environments
	 *
	 * @param array $account Account data.
	 * @param bool  $live_mode Whether the plugin is in live mode.
	 */
	public function test_refresh_outside_live_environment_leaves_state_untouched( array $account, bool $live_mode ) {
		$this->live_mode = $live_mode;
		$this->mock_capability_request_service->expects( $this->never() )->method( 'schedule_request' );

		$this->sut->maybe_start( $account );

		$this->assertFalse( get_option( self::OPTION_NAME ) );
	}

	public function provider_non_live_environments(): array {
		return [
			'sandbox account' => [ array_merge( self::LIVE_ACCOUNT, [ 'is_live' => false ] ), true ],
			'test drive'      => [ array_merge( self::LIVE_ACCOUNT, [ 'is_test_drive' => true ] ), true ],
			'test mode'       => [ self::LIVE_ACCOUNT, false ],
		];
	}

	public function test_filter_lets_auto_enablement_run_with_sandbox_account_in_test_mode() {
		$this->live_mode = false;
		$filter_args     = null;
		add_filter(
			'wcpay_klarna_auto_enablement_requires_live_mode',
			function ( $requires_live_mode ) use ( &$filter_args ) {
				$filter_args = [ $requires_live_mode ];
				return false;
			}
		);
		$this->mock_capability_request_service
			->expects( $this->once() )
			->method( 'schedule_request' )
			->with( 'klarna', 'klarna_auto_enablement_promo' )
			->willReturn( true );

		$this->sut->maybe_start( array_merge( self::LIVE_ACCOUNT, [ 'is_live' => false ] ) );

		$this->assertSame( [ true ], $filter_args );
		$this->assertSame( 'requested', get_option( self::OPTION_NAME )['status'] );
	}

	/**
	 * @dataProvider provider_skip_reasons
	 *
	 * @param string     $reason       Expected reason.
	 * @param array|bool $stored_state Stored state.
	 */
	public function test_refresh_skips_when_klarna_cannot_be_enabled( string $reason, $stored_state ) {
		$this->store_state( $stored_state );
		switch ( $reason ) {
			case 'already_enabled':
				$this->enabled_payment_method_ids[] = self::PAYMENT_METHOD;
				break;
			case 'not_available':
				$this->available_payment_methods = [ 'card' ];
				break;
			case 'duplicate_gateway':
				$this->other_klarna_gateways = [ 'kco' ];
				break;
			case 'currency_required':
				update_option( 'woocommerce_currency', self::OTHER_CURRENCY );
				$this->multi_currency = $this->create_multi_currency_mock( [ self::OTHER_CURRENCY ] );
				break;
		}
		$this->mock_capability_request_service->expects( $this->never() )->method( 'schedule_request' );

		$this->sut->maybe_start( self::LIVE_ACCOUNT );

		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'skipped', $state['status'] );
		$this->assertSame( $reason, $state['reason'] );
	}

	public function provider_skip_reasons(): array {
		return [
			'already enabled'             => [ 'already_enabled', false ],
			'not available'               => [ 'not_available', false ],
			'already enabled, on retry'   => [ 'already_enabled', self::DUE_RETRY_STATE ],
			'not available, on retry'     => [ 'not_available', self::DUE_RETRY_STATE ],
			'currency required'           => [ 'currency_required', false ],
			'currency required, on retry' => [ 'currency_required', self::DUE_RETRY_STATE ],
			'duplicate gateway'           => [ 'duplicate_gateway', false ],
			'duplicate gateway, on retry' => [ 'duplicate_gateway', self::DUE_RETRY_STATE ],
		];
	}

	/**
	 * @dataProvider provider_stores_selling_in_account_currency
	 *
	 * @param string     $store_currency           Store currency.
	 * @param array|null $multi_currency_enabled   Currencies Multi-Currency has enabled, null when it is off.
	 * @param bool       $multi_currency_initialized Whether Multi-Currency is initialized.
	 * @param bool       $expected_request         Whether the capability is requested.
	 */
	public function test_refresh_requests_only_when_store_sells_in_account_currency( string $store_currency, ?array $multi_currency_enabled, bool $multi_currency_initialized, bool $expected_request ) {
		update_option( 'woocommerce_currency', $store_currency );
		if ( null !== $multi_currency_enabled ) {
			$this->multi_currency = $this->create_multi_currency_mock( $multi_currency_enabled, $multi_currency_initialized );
		}
		$this->mock_capability_request_service
			->expects( $expected_request ? $this->once() : $this->never() )
			->method( 'schedule_request' )
			->willReturn( true );

		$this->sut->maybe_start( self::LIVE_ACCOUNT );

		$this->assertSame( $expected_request ? 'requested' : 'skipped', get_option( self::OPTION_NAME )['status'] );
	}

	public function provider_stores_selling_in_account_currency(): array {
		return [
			'store currency is the account currency'     => [ 'USD', null, true, true ],
			'account currency enabled in Multi-Currency' => [ 'EUR', [ 'EUR', 'USD' ], true, true ],
			'other currency, no Multi-Currency'          => [ 'EUR', null, true, false ],
			'Multi-Currency without account currency'    => [ 'EUR', [ 'EUR', 'GBP' ], true, false ],
			'Multi-Currency not initialized'             => [ 'EUR', [ 'EUR', 'USD' ], false, false ],
		];
	}

	/**
	 * @dataProvider provider_final_statuses
	 *
	 * @param string $status Stored final status.
	 */
	public function test_refresh_never_revisits_ended_state( string $status ) {
		$stored_state = [ 'status' => $status ];
		$this->store_state( $stored_state );
		$this->mock_capability_request_service->expects( $this->never() )->method( 'schedule_request' );

		$this->sut->maybe_start( self::LIVE_ACCOUNT );

		$this->assertSame( $stored_state, get_option( self::OPTION_NAME ) );
	}

	public function provider_final_statuses(): array {
		return [
			'activated' => [ 'activated' ],
			'skipped'   => [ 'skipped' ],
			'failed'    => [ 'failed' ],
		];
	}

	public function test_refresh_leaves_state_untouched_when_request_throws() {
		$this->mock_capability_request_service->method( 'schedule_request' )->willThrowException( new \Exception( 'Scheduling failed.' ) );
		$this->mock_logger->expects( $this->once() )->method( 'warning' )->with( 'Klarna auto-enablement: starting failed: Scheduling failed.' );

		$this->sut->maybe_start( self::LIVE_ACCOUNT );

		$this->assertFalse( get_option( self::OPTION_NAME ) );
	}

	/**
	 * A settings save that enables a never-requested method refreshes the account before it reads the enabled list,
	 * so Klarna enabled during the refresh would be disabled again by the same save.
	 *
	 * @dataProvider provider_states_requesting_capability
	 *
	 * @param array|bool $stored_state Stored state.
	 */
	public function test_refresh_with_active_capability_only_requests_it( $stored_state ) {
		$this->store_state( $stored_state );
		$this->mock_capability_request_service
			->expects( $this->once() )
			->method( 'schedule_request' )
			->with( 'klarna', 'klarna_auto_enablement_promo' )
			->willReturn( true );

		$this->sut->maybe_start( self::LIVE_ACCOUNT_WITH_ACTIVE_CAPABILITY );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$this->assertSame( [ 'card' ], $this->enabled_payment_method_ids );
		$this->assertSame( 'requested', get_option( self::OPTION_NAME )['status'] );
		$this->assertSame( [], $this->get_inbox_note_ids() );
	}

	public function provider_states_requesting_capability(): array {
		return [
			'first request' => [ false ],
			'due retry'     => [ self::DUE_RETRY_STATE ],
		];
	}

	public function test_completion_after_activation_is_ignored() {
		$this->set_activated_state();
		$activated_state = get_option( self::OPTION_NAME );

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertSame( $activated_state, get_option( self::OPTION_NAME ) );
		$this->assertSame( [], $this->get_inbox_note_ids() );
	}

	public function test_refresh_keeps_requested_state_alive() {
		$stored_state = [ 'status' => 'requested' ];
		$this->store_state( $stored_state );
		$this->mock_capability_request_service
			->expects( $this->once() )
			->method( 'schedule_request' )
			->with( 'klarna', 'klarna_auto_enablement_promo' )
			->willReturn( true );

		$this->sut->maybe_start( self::LIVE_ACCOUNT );

		$this->assertSame( $stored_state, get_option( self::OPTION_NAME ) );
	}

	public function test_refresh_waits_before_trying_requested_state_again() {
		$this->store_state(
			[
				'status'   => 'requested',
				'attempts' => 1,
				'retry_at' => time() + HOUR_IN_SECONDS,
			]
		);
		$this->mock_capability_request_service->expects( $this->never() )->method( 'schedule_request' );

		$this->sut->maybe_start( self::LIVE_ACCOUNT );
	}

	public function test_refresh_tries_requested_state_again_once_retry_is_due() {
		$this->store_state(
			[
				'status'   => 'requested',
				'attempts' => 1,
				'retry_at' => time() - 1,
			]
		);
		$this->mock_capability_request_service
			->expects( $this->once() )
			->method( 'schedule_request' )
			->with( 'klarna', 'klarna_auto_enablement_promo' )
			->willReturn( true );

		$this->sut->maybe_start( self::LIVE_ACCOUNT );
	}

	public function test_refresh_keeps_merchant_choice_saved_by_another_request() {
		$this->store_state( [ 'status' => 'requested' ] );
		// Read earlier in this request, then a settings save in another request ended the promotion.
		get_option( self::OPTION_NAME );
		$this->save_option_in_another_request(
			self::OPTION_NAME,
			[
				'status' => 'skipped',
				'reason' => 'disabled_by_merchant',
			]
		);
		$this->mock_capability_request_service->expects( $this->never() )->method( 'schedule_request' );

		$this->sut->maybe_start( self::LIVE_ACCOUNT_WITH_ACTIVE_CAPABILITY );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$this->assertSame(
			[
				'status' => 'skipped',
				'reason' => 'disabled_by_merchant',
			],
			$this->get_option_from_database( self::OPTION_NAME )
		);
	}

	public function test_active_capability_enables_payment_method() {
		$this->set_requested_state();
		$this->sut->init_hooks();
		$logged = [];
		$this->mock_logger->method( 'info' )->willReturnCallback(
			function ( $message ) use ( &$logged ) {
				$logged[] = $message;
			}
		);

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Fires the documented action as the capability service does.
		do_action( PaymentMethodCapabilityRequestService::COMPLETED_ACTION, self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertTrue( $this->payment_method_gateway_enabled );
		$this->assertSame( [ 'card', 'klarna' ], $this->enabled_payment_method_ids );
		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'activated', $state['status'] );
		$this->assertSame( WCPAY_VERSION_NUMBER, $state['plugin_version'] );
		$this->assertArrayNotHasKey( 'reason', $state );
		$this->assertSame( [ 'Klarna auto-enablement: activated.' ], $logged );
	}

	public function test_activation_suppresses_woocommerce_gateway_enabled_email() {
		if ( ! class_exists( \WC_Email_Admin_Payment_Gateway_Enabled::class ) ) {
			$this->markTestSkipped( 'WooCommerce sends this email as a WooCommerce email from 10.7.' );
		}
		$this->set_requested_state();
		$this->sut->init_hooks();
		$enabled_gateway                        = null;
		$this->on_payment_method_gateway_enable = function ( $gateway ) use ( &$enabled_gateway ) {
			$enabled_gateway = $gateway;
			// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Fires the action as WooCommerce does when a gateway is enabled.
			do_action( 'woocommerce_payment_gateway_enabled', $gateway );
		};
		reset_phpmailer_instance();

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Fires the documented action as the capability service does.
		do_action( PaymentMethodCapabilityRequestService::COMPLETED_ACTION, self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertTrue( $this->payment_method_gateway_enabled );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent() );

		// Enabled again by the merchant afterwards, the gateway gets WooCommerce's email as usual.
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Fires the action as WooCommerce does when a gateway is enabled.
		do_action( 'woocommerce_payment_gateway_enabled', $enabled_gateway );
		$this->assertNotFalse( tests_retrieve_phpmailer_instance()->get_sent() );
		reset_phpmailer_instance();
	}

	public function test_activation_adds_inbox_note_once() {
		$this->set_requested_state();
		$this->sut->init_hooks();

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Fires the documented action as the capability service does.
		do_action( PaymentMethodCapabilityRequestService::COMPLETED_ACTION, self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );
		// A repeated completion must not add it again.
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Fires the documented action as the capability service does.
		do_action( PaymentMethodCapabilityRequestService::COMPLETED_ACTION, self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$note_ids = $this->get_inbox_note_ids();
		$this->assertCount( 1, $note_ids );
		$note = Notes::get_note( $note_ids[0] );
		$this->assertStringContainsString( 'WooPayments ' . WCPAY_VERSION_NUMBER, $note->get_content() );
		$this->assertSame( 'http://example.org/wp-admin/admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&anchor=%23payment-method-klarna', $note->get_actions()[0]->query );
	}

	public function test_failed_inbox_note_keeps_activation() {
		$this->set_requested_state();
		add_action(
			'woocommerce_note_created',
			function () {
				throw new \Exception( 'Note failed.' );
			}
		);
		$this->mock_logger->expects( $this->once() )->method( 'warning' )->with( 'Klarna auto-enablement: adding the Inbox note failed: Note failed.' );

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertTrue( $this->payment_method_gateway_enabled );
		$this->assertSame( 'activated', get_option( self::OPTION_NAME )['status'] );
	}

	/**
	 * @dataProvider provider_ineligible_accounts_on_completion
	 *
	 * @param array|bool $account_data Account data when the request completes.
	 * @param bool       $live_mode    Whether the plugin is in live mode when the request completes.
	 */
	public function test_active_capability_tries_again_later_while_store_is_ineligible( $account_data, bool $live_mode ) {
		$this->store_state(
			[
				'status'   => 'requested',
				'attempts' => 1,
			]
		);
		$this->account_data = $account_data;
		$this->live_mode    = $live_mode;

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$this->assertSame( [ 'card' ], $this->enabled_payment_method_ids );
		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'requested', $state['status'] );
		$this->assertSame( 2, $state['attempts'] );
		$this->assertEqualsWithDelta( time() + DAY_IN_SECONDS, $state['retry_at'], 5 );
		$this->assertSame( [], $this->get_inbox_note_ids() );
	}

	public function provider_ineligible_accounts_on_completion(): array {
		return [
			'switched to test mode' => [ self::LIVE_ACCOUNT, false ],
			'sandbox account'       => [ array_merge( self::LIVE_ACCOUNT, [ 'is_live' => false ] ), true ],
			'test drive'            => [ array_merge( self::LIVE_ACCOUNT, [ 'is_test_drive' => true ] ), true ],
			'no account data'       => [ false, true ],
		];
	}

	public function test_active_capability_fails_when_store_is_not_live_on_last_attempt() {
		$this->store_state(
			[
				'status'   => 'requested',
				'attempts' => 2,
			]
		);
		$this->live_mode = false;

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'failed', $state['status'] );
		$this->assertSame( 'not_live', $state['reason'] );
		$this->assertSame( 3, $state['attempts'] );
	}

	/**
	 * @dataProvider provider_accounts_without_promotion_flag
	 *
	 * @param array $account_data Account data when the request completes.
	 */
	public function test_active_capability_skips_when_flag_was_removed( array $account_data ) {
		$this->set_requested_state();
		$this->account_data = $account_data;

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'skipped', $state['status'] );
		$this->assertSame( 'flag_removed', $state['reason'] );
	}

	public function provider_accounts_without_promotion_flag(): array {
		return [
			'flag off'     => [ array_merge( self::LIVE_ACCOUNT, [ self::ACCOUNT_FLAG => false ] ) ],
			'flag missing' => [
				[
					'is_live'       => true,
					'is_test_drive' => false,
				],
			],
		];
	}

	public function test_filter_lets_active_capability_enable_payment_method_in_test_mode() {
		$this->set_requested_state();
		$this->account_data = array_merge( self::LIVE_ACCOUNT, [ 'is_live' => false ] );
		$this->live_mode    = false;
		add_filter( 'wcpay_klarna_auto_enablement_requires_live_mode', '__return_false' );

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertTrue( $this->payment_method_gateway_enabled );
		$this->assertSame( 'activated', get_option( self::OPTION_NAME )['status'] );
	}

	/**
	 * @dataProvider provider_not_activating_completions
	 */
	public function test_no_inbox_note_without_activation( string $status, array $enabled_payment_method_ids ) {
		$this->set_requested_state();
		$this->enabled_payment_method_ids = $enabled_payment_method_ids;

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, $status, self::ACCOUNT_FLAG );

		$this->assertSame( [], $this->get_inbox_note_ids() );
	}

	public function provider_not_activating_completions(): array {
		return [
			'inactive capability'           => [ 'inactive', [ 'card' ] ],
			'merchant enabled it meanwhile' => [ 'active', [ 'card', 'klarna' ] ],
		];
	}

	public function test_capability_not_active_leaves_state_requested_to_try_again() {
		$this->set_requested_state();

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'pending', self::ACCOUNT_FLAG );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$this->assertSame( [ 'card' ], $this->enabled_payment_method_ids );
		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'requested', $state['status'] );
		$this->assertSame( 1, $state['attempts'] );
		$this->assertEqualsWithDelta( time() + DAY_IN_SECONDS, $state['retry_at'], 5 );
	}

	public function test_capability_not_active_fails_after_last_attempt() {
		$this->store_state(
			[
				'status'   => 'requested',
				'attempts' => 2,
			]
		);

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'pending', self::ACCOUNT_FLAG );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'failed', $state['status'] );
		$this->assertSame( 'capability_pending', $state['reason'] );
		$this->assertSame( 3, $state['attempts'] );
	}

	public function test_active_capability_skips_when_merchant_enabled_klarna_meanwhile() {
		$this->set_requested_state();
		$this->enabled_payment_method_ids[] = self::PAYMENT_METHOD;

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'skipped', $state['status'] );
		$this->assertSame( 'already_enabled', $state['reason'] );
	}

	public function test_disabling_payment_method_while_requested_skips_for_good() {
		$this->set_requested_state();
		$this->sut->init_hooks();
		add_option( self::SETTINGS_KEY, [ 'upe_enabled_payment_method_ids' => [ 'card', self::PAYMENT_METHOD ] ] );

		update_option( self::SETTINGS_KEY, [ 'upe_enabled_payment_method_ids' => [ 'card' ] ] );
		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'skipped', $state['status'] );
		$this->assertSame( 'disabled_by_merchant', $state['reason'] );
	}

	public function test_disabling_klarna_through_its_own_gateway_while_requested_skips_for_good() {
		$this->set_requested_state();
		$this->sut->init_hooks();
		add_option( self::SETTINGS_KEY, [ 'enabled' => 'yes' ] );

		// The merchant disables Klarna through its own gateway's settings (WC's settings screen, REST API, CLI),
		// which the main gateway's settings do not reflect.
		update_option( self::SETTINGS_KEY, [ 'enabled' => 'no' ] );
		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'skipped', $state['status'] );
		$this->assertSame( 'disabled_by_merchant', $state['reason'] );
	}

	public function test_enabling_klarna_through_its_own_gateway_while_requested_keeps_the_promotion() {
		$this->set_requested_state();
		$this->sut->init_hooks();
		add_option( self::SETTINGS_KEY, [ 'enabled' => 'no' ] );

		update_option( self::SETTINGS_KEY, [ 'enabled' => 'yes' ] );

		$this->assertSame( [ 'status' => 'requested' ], get_option( self::OPTION_NAME ) );
	}

	public function test_disabling_klarna_through_its_own_gateway_while_activated_keeps_the_notices() {
		$this->set_activated_state();
		$this->sut->init_hooks();
		add_option( self::SETTINGS_KEY, [ 'enabled' => 'yes' ] );

		update_option( self::SETTINGS_KEY, [ 'enabled' => 'no' ] );

		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'activated', $state['status'] );
		$this->assertFalse( get_option( self::DISMISSED_NAME, false ) );
	}

	public function test_active_capability_fails_when_payment_method_cannot_be_enabled() {
		$this->set_requested_state();
		$this->payment_method_gateway_available = false;

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'failed', $state['status'] );
		$this->assertSame( 'enable_failed', $state['reason'] );
	}

	/**
	 * @dataProvider provider_completed_capability_statuses
	 */
	public function test_completion_keeps_merchant_choice_saved_by_another_request( string $capability_status ) {
		$this->store_state( [ 'status' => 'requested' ] );
		// The job read the state before its remote calls, then a settings save in another request ended the promotion.
		// Writing straight to the database leaves this request's cached copy stale, as it is in a background job.
		get_option( self::OPTION_NAME );
		$this->save_option_in_another_request(
			self::OPTION_NAME,
			[
				'status' => 'skipped',
				'reason' => 'disabled_by_merchant',
			]
		);

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, $capability_status, self::ACCOUNT_FLAG );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$this->assertSame( [ 'card' ], $this->enabled_payment_method_ids );
		$this->assertSame(
			[
				'status' => 'skipped',
				'reason' => 'disabled_by_merchant',
			],
			$this->get_option_from_database( self::OPTION_NAME )
		);
		$this->assertSame( [], $this->get_inbox_note_ids() );
	}

	public function provider_completed_capability_statuses(): array {
		return [
			'active'  => [ 'active' ],
			'pending' => [ 'pending' ],
		];
	}

	public function test_activation_keeps_gateway_settings_saved_by_another_request() {
		$gateway    = $this->create_gateway_with_stored_settings();
		$option_key = $gateway->get_option_key();
		$sut        = $this->create_service_for_gateway( $gateway );
		$this->set_requested_state();

		try {
			update_option(
				$option_key,
				[
					'enabled'                        => 'no',
					'upe_enabled_payment_method_ids' => [ 'card' ],
					'title'                          => 'Old title',
				]
			);
			// Loaded when the job started; the merchant then saves another setting in another request.
			$gateway->init_settings();
			$this->save_option_in_another_request(
				$option_key,
				[
					'enabled'                        => 'no',
					'upe_enabled_payment_method_ids' => [ 'card' ],
					'title'                          => 'New title',
				]
			);

			$sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

			$this->assertSame(
				[
					'enabled'                        => 'yes',
					'upe_enabled_payment_method_ids' => [ 'card', 'klarna' ],
					'title'                          => 'New title',
				],
				$this->get_option_from_database( $option_key )
			);
			$this->assertSame( 'activated', $this->get_option_from_database( self::OPTION_NAME )['status'] );
		} finally {
			delete_option( $option_key );
		}
	}

	public function test_activation_keeps_options_saved_by_another_request_in_a_persistent_object_cache() {
		global $wp_object_cache;
		$gateway    = $this->create_gateway_with_stored_settings();
		$option_key = $gateway->get_option_key();
		$sut        = $this->create_service_for_gateway( $gateway );
		$this->set_requested_state();
		update_option(
			$option_key,
			[
				'enabled'                        => 'no',
				'upe_enabled_payment_method_ids' => [ 'card' ],
			]
		);
		$original_cache  = $wp_object_cache;
		$wp_object_cache = new WC_Helper_Persistent_Object_Cache(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.

		try {
			// This request loads the autoloaded options; another request then saves one in the shared cache.
			$alloptions = wp_load_alloptions();
			$wp_object_cache->save_in_another_request( 'alloptions', array_merge( $alloptions, [ self::OTHER_REQUEST_OPTION => 'saved elsewhere' ] ) );

			$sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

			$this->assertSame( 'saved elsewhere', $wp_object_cache->get_shared( 'alloptions' )[ self::OTHER_REQUEST_OPTION ] ?? null );
			$this->assertSame( 'activated', get_option( self::OPTION_NAME )['status'] );
		} finally {
			$wp_object_cache = $original_cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			delete_option( $option_key );
		}
	}

	/**
	 * @dataProvider provider_stored_states_before_request
	 *
	 * @param array|bool $stored_state Stored state.
	 */
	public function test_refresh_waits_while_woopayments_is_disabled( $stored_state ) {
		$this->store_state( $stored_state );
		$this->wcpay_enabled = false;
		$this->mock_capability_request_service->expects( $this->never() )->method( 'schedule_request' );

		$this->sut->maybe_start( self::LIVE_ACCOUNT_WITH_ACTIVE_CAPABILITY );

		$this->assertSame( $stored_state, get_option( self::OPTION_NAME ) );
		$this->assertFalse( $this->payment_method_gateway_enabled );
	}

	public function provider_stored_states_before_request(): array {
		return [
			'first request' => [ false ],
			'due retry'     => [ self::DUE_RETRY_STATE ],
		];
	}

	public function test_activation_tries_again_later_when_woopayments_was_disabled_meanwhile() {
		$this->set_requested_state();
		$this->wcpay_enabled = false;

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'requested', $state['status'] );
		$this->assertSame( 1, $state['attempts'] );
		$this->assertEqualsWithDelta( time() + DAY_IN_SECONDS, $state['retry_at'], 5 );
	}

	public function test_refresh_before_load_starts_once_loaded() {
		global $wp_actions, $wp_filter;
		$this->sut->init_hooks();
		$scheduled = 0;
		$this->mock_capability_request_service->method( 'schedule_request' )->willReturnCallback(
			function () use ( &$scheduled ) {
				++$scheduled;
				return true;
			}
		);
		$loaded_count  = $wp_actions['wp_loaded'] ?? null;
		$load_handlers = $wp_filter['wp_loaded'] ?? null;
		unset( $wp_actions['wp_loaded'], $wp_filter['wp_loaded'] );

		try {
			// As the expired account cache is refreshed at `setup_theme`, and again later in the same request.
			// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Fires the documented action as the account service does.
			do_action( 'woocommerce_payments_account_refreshed', self::LIVE_ACCOUNT );
			// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Fires the documented action as the account service does.
			do_action( 'woocommerce_payments_account_refreshed', self::LIVE_ACCOUNT );

			$this->assertSame( 0, $scheduled );
			$this->assertFalse( get_option( self::OPTION_NAME ) );

			// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Fires the core action.
			do_action( 'wp_loaded' );
		} finally {
			$wp_actions['wp_loaded'] = $loaded_count; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the count the test set aside.
			if ( null === $load_handlers ) {
				unset( $wp_filter['wp_loaded'] );
			} else {
				$wp_filter['wp_loaded'] = $load_handlers; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the handlers the test set aside.
			}
		}

		$this->assertSame( 1, $scheduled );
		$this->assertSame( [ 'status' => 'requested' ], get_option( self::OPTION_NAME ) );
	}

	public function test_activation_tries_again_later_when_checking_other_klarna_gateways_fails() {
		$this->set_requested_state();
		$this->other_klarna_gateways = null;
		$this->mock_logger->expects( $this->once() )->method( 'warning' )->with( 'Klarna auto-enablement: checking other Klarna gateways failed: Gateway failed.' );

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'requested', $state['status'] );
		$this->assertSame( 1, $state['attempts'] );
	}

	public function test_refresh_skips_store_with_another_plugins_klarna_gateway() {
		// Klarna Checkout for WooCommerce, whose ID names no payment method.
		$other_gateway          = new class() extends \WC_Payment_Gateway {};
		$other_gateway->id      = 'kco';
		$other_gateway->enabled = 'yes';
		$gateway                = $this->create_main_gateway_with_stored_settings( [ $other_gateway ] );
		$sut                    = $this->create_service_for_gateway( $gateway );
		$this->mock_capability_request_service->expects( $this->never() )->method( 'schedule_request' );

		try {
			update_option( $gateway->get_option_key(), [ 'enabled' => 'yes' ] );
			$gateway->init_settings();

			$sut->maybe_start( self::LIVE_ACCOUNT );
		} finally {
			delete_option( $gateway->get_option_key() );
		}

		$this->assertSame(
			[
				'status' => 'skipped',
				'reason' => 'duplicate_gateway',
			],
			get_option( self::OPTION_NAME )
		);
	}

	/**
	 * @dataProvider provider_main_gateway_settings_saved_meanwhile
	 *
	 * @param array $saved_settings Main gateway settings another request saved during the remote calls.
	 * @param array $expected_state Expected state, apart from `retry_at`.
	 */
	public function test_activation_checks_main_gateway_settings_saved_by_another_request( array $saved_settings, array $expected_state ) {
		$gateway        = $this->create_main_gateway_with_stored_settings();
		$klarna_gateway = $this->create_gateway_with_stored_settings();
		$sut            = $this->create_service_for_gateway( $gateway, $klarna_gateway );
		$this->set_requested_state();

		try {
			update_option(
				$gateway->get_option_key(),
				[
					'enabled'                        => 'yes',
					'upe_enabled_payment_method_ids' => [ 'card' ],
				]
			);
			// Loaded when the job started.
			$gateway->init_settings();
			$this->save_option_in_another_request( $gateway->get_option_key(), $saved_settings );

			$sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

			$state = $this->get_option_from_database( self::OPTION_NAME );
			unset( $state['retry_at'] );
			$this->assertSame( $expected_state, $state );
			$this->assertSame( $saved_settings, $this->get_option_from_database( $gateway->get_option_key() ) );
		} finally {
			delete_option( $gateway->get_option_key() );
			delete_option( $klarna_gateway->get_option_key() );
		}
	}

	public function provider_main_gateway_settings_saved_meanwhile(): array {
		return [
			'WooPayments disabled' => [
				[
					'enabled'                        => 'no',
					'upe_enabled_payment_method_ids' => [ 'card' ],
				],
				[
					'status'   => 'requested',
					'attempts' => 1,
				],
			],
			'Klarna enabled'       => [
				[
					'enabled'                        => 'yes',
					'upe_enabled_payment_method_ids' => [ 'card', 'klarna' ],
				],
				[
					'status' => 'skipped',
					'reason' => 'already_enabled',
				],
			],
		];
	}

	public function test_activation_skips_when_another_klarna_gateway_was_enabled_meanwhile() {
		$this->set_requested_state();
		$this->other_klarna_gateways = [ 'kco' ];

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'skipped', $state['status'] );
		$this->assertSame( 'duplicate_gateway', $state['reason'] );
	}

	public function test_activation_skips_when_store_stopped_selling_in_account_currency() {
		$this->set_requested_state();
		// The merchant changed the store currency while the request was pending.
		update_option( 'woocommerce_currency', self::OTHER_CURRENCY );

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$this->assertSame( [ 'card' ], $this->enabled_payment_method_ids );
		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'skipped', $state['status'] );
		$this->assertSame( 'currency_required', $state['reason'] );
		$this->assertSame( [], $this->get_inbox_note_ids() );
	}

	public function test_active_capability_fails_when_enabling_throws() {
		$this->set_requested_state();
		$this->payment_method_gateway_enable_throws = true;
		$this->mock_logger->expects( $this->once() )->method( 'warning' )->with( 'Klarna auto-enablement: completing failed: Enabling failed.' );

		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$state = get_option( self::OPTION_NAME );
		$this->assertSame( 'failed', $state['status'] );
		$this->assertSame( 'error', $state['reason'] );
	}

	/**
	 * @dataProvider provider_unrelated_completions
	 *
	 * @param string $payment_method_id Completed payment method.
	 * @param string $source            Completed request source.
	 */
	public function test_unrelated_completion_is_ignored( string $payment_method_id, string $source ) {
		$this->set_requested_state();

		$this->sut->handle_capability_request_completed( $payment_method_id, 'active', $source );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$this->assertSame( 'requested', get_option( self::OPTION_NAME )['status'] );
	}

	public function provider_unrelated_completions(): array {
		return [
			'other source'         => [ self::PAYMENT_METHOD, 'other_source' ],
			'no source'            => [ self::PAYMENT_METHOD, '' ],
			'other payment method' => [ 'card', self::ACCOUNT_FLAG ],
		];
	}

	public function test_completion_without_requested_state_is_ignored() {
		$this->sut->handle_capability_request_completed( self::PAYMENT_METHOD, 'active', self::ACCOUNT_FLAG );

		$this->assertFalse( $this->payment_method_gateway_enabled );
		$this->assertFalse( get_option( self::OPTION_NAME ) );
	}

	public function test_notice_data_after_activation() {
		$this->set_activated_state();

		$this->assertSame(
			[
				'pluginVersion' => '11.4.0',
			],
			$this->sut->get_notice_data()
		);
	}

	public function test_no_notice_data_once_dismissed() {
		$this->set_activated_state();
		// The settings option endpoint stores `true` as '1'.
		update_option( self::DISMISSED_NAME, '1' );

		$this->assertNull( $this->sut->get_notice_data() );
	}

	public function test_no_notice_data_once_payment_method_disabled() {
		$this->set_activated_state();
		$this->enabled_payment_method_ids = [ 'card' ];

		$this->assertNull( $this->sut->get_notice_data() );
	}

	public function test_disabling_payment_method_dismisses_notices_for_good() {
		$this->set_activated_state();
		$this->sut->init_hooks();
		add_option( self::SETTINGS_KEY, [ 'upe_enabled_payment_method_ids' => [ 'card', self::PAYMENT_METHOD ] ] );

		update_option( self::SETTINGS_KEY, [ 'upe_enabled_payment_method_ids' => [ 'card' ] ] );
		$this->enabled_payment_method_ids = [ 'card', self::PAYMENT_METHOD ];

		$this->assertSame( '1', get_option( self::DISMISSED_NAME ) );
		$this->assertNull( $this->sut->get_notice_data() );
	}

	/**
	 * @dataProvider provider_settings_changes_keeping_notices
	 */
	public function test_settings_change_keeps_notices( array $old_enabled_ids, array $enabled_ids ) {
		$this->set_activated_state();

		$this->sut->handle_gateway_settings_updated(
			[ 'upe_enabled_payment_method_ids' => $old_enabled_ids ],
			[ 'upe_enabled_payment_method_ids' => $enabled_ids ]
		);

		$this->assertFalse( get_option( self::DISMISSED_NAME ) );
	}

	public function provider_settings_changes_keeping_notices(): array {
		return [
			'payment method stays enabled'    => [ [ 'card', 'klarna' ], [ 'card', 'klarna', 'affirm' ] ],
			'another payment method disabled' => [ [ 'card', 'affirm', 'klarna' ], [ 'card', 'klarna' ] ],
			'payment method enabled'          => [ [ 'card' ], [ 'card', 'klarna' ] ],
		];
	}

	/**
	 * @dataProvider provider_not_activated_states
	 */
	public function test_disabling_payment_method_leaves_state_that_did_not_enable_it( $state ) {
		$this->store_state( $state );

		$this->sut->handle_gateway_settings_updated(
			[ 'upe_enabled_payment_method_ids' => [ 'card', self::PAYMENT_METHOD ] ],
			[ 'upe_enabled_payment_method_ids' => [ 'card' ] ]
		);

		$this->assertFalse( get_option( self::DISMISSED_NAME ) );
	}

	public function test_disabling_payment_method_ignores_malformed_settings() {
		$this->set_activated_state();

		$this->sut->handle_gateway_settings_updated( false, [ 'upe_enabled_payment_method_ids' => 'klarna' ] );

		$this->assertFalse( get_option( self::DISMISSED_NAME ) );
	}

	/**
	 * @dataProvider provider_not_activated_states
	 */
	public function test_no_notice_data_unless_activated( $state ) {
		$this->enabled_payment_method_ids = [ 'card', self::PAYMENT_METHOD ];
		$this->store_state( $state );

		$this->assertNull( $this->sut->get_notice_data() );
	}

	public function provider_not_activated_states(): array {
		return [
			'never started'   => [ [] ],
			'requested'       => [ [ 'status' => 'requested' ] ],
			'skipped'         => [
				[
					'status' => 'skipped',
					'reason' => 'already_enabled',
				],
			],
			'failed'          => [
				[
					'status' => 'failed',
					'reason' => 'capability_inactive',
				],
			],
			'corrupted value' => [ 'activated' ],
		];
	}

	/**
	 * Saves an option the way another request would: in the database only, leaving this request's option caches
	 * as they were.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Option value.
	 */
	private function save_option_in_another_request( string $name, $value ): void {
		global $wpdb;
		$wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( $value ) ], [ 'option_name' => $name ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Reads an option from the database, bypassing this request's option caches.
	 *
	 * @param string $name Option name.
	 *
	 * @return mixed
	 */
	private function get_option_from_database( string $name ) {
		global $wpdb;
		return maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Creates a gateway that loads and saves its settings like a real one, under a test option.
	 *
	 * @return WC_Payment_Gateway_WCPay|MockObject
	 */
	private function create_gateway_with_stored_settings() {
		$gateway = $this->getMockBuilder( WC_Payment_Gateway_WCPay::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_upe_available_payment_methods', 'get_account_domestic_currency', 'is_enabled', 'find_other_plugin_gateways' ] )
			->getMock();
		$gateway->method( 'get_account_domestic_currency' )->willReturn( self::ACCOUNT_CURRENCY );
		// WooPayments is on; the stored `enabled` setting stands for Klarna's gateway, which shares this instance.
		$gateway->method( 'is_enabled' )->willReturn( true );
		$gateway->method( 'find_other_plugin_gateways' )->willReturn( [] );
		$gateway->id = 'wcpay_klarna_auto_enablement_test';
		// As the card gateway, which loads its settings without looking up its payment method.
		$stripe_id = new \ReflectionProperty( WC_Payment_Gateway_WCPay::class, 'stripe_id' );
		$stripe_id->setAccessible( true );
		$stripe_id->setValue( $gateway, 'card' );
		return $gateway;
	}

	/**
	 * Creates a main gateway that runs its own checks on settings it loads and saves like a real one, under a test
	 * option, and looks for other plugins' gateways among the given ones.
	 *
	 * @param \WC_Payment_Gateway[] $registered_gateways Gateways registered with WooCommerce.
	 *
	 * @return WC_Payment_Gateway_WCPay|MockObject
	 */
	private function create_main_gateway_with_stored_settings( array $registered_gateways = [] ) {
		$gateway = $this->getMockBuilder( WC_Payment_Gateway_WCPay::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_upe_available_payment_methods', 'get_account_domestic_currency' ] )
			->getMock();
		$gateway->method( 'get_upe_available_payment_methods' )->willReturn( [ 'card', self::PAYMENT_METHOD ] );
		$gateway->method( 'get_account_domestic_currency' )->willReturn( self::ACCOUNT_CURRENCY );
		$gateway->id = self::MAIN_GATEWAY_ID;
		$this->set_private_property( $gateway, 'stripe_id', 'card' );

		$detection_service = new Duplicates_Detection_Service();
		$this->set_private_property( $detection_service, 'registered_gateways', $registered_gateways );
		$this->set_private_property( $gateway, 'duplicate_payment_methods_detection_service', $detection_service );

		return $gateway;
	}

	/**
	 * Sets a property a test can't reach otherwise.
	 *
	 * @param object $instance Object.
	 * @param string $name     Property name.
	 * @param mixed  $value    Value.
	 */
	private function set_private_property( $instance, string $name, $value ): void {
		$property = new \ReflectionProperty( $instance, $name );
		$property->setAccessible( true );
		$property->setValue( $instance, $value );
	}

	/**
	 * Creates the service for a live store with the given main gateway, also Klarna's unless another is given.
	 *
	 * @param WC_Payment_Gateway_WCPay      $gateway        Main gateway.
	 * @param WC_Payment_Gateway_WCPay|null $klarna_gateway Klarna's gateway.
	 *
	 * @return KlarnaAutoEnablementService
	 */
	private function create_service_for_gateway( WC_Payment_Gateway_WCPay $gateway, WC_Payment_Gateway_WCPay $klarna_gateway = null ): KlarnaAutoEnablementService {
		$klarna_gateway = $klarna_gateway ?? $gateway;
		$legacy_proxy   = $this->createMock( LegacyProxy::class );
		$legacy_proxy->method( 'call_static' )->willReturnCallback(
			function ( $class_name, $method_name ) use ( $gateway, $klarna_gateway ) {
				return 'get_payment_gateway_by_id' === $method_name ? $klarna_gateway : [
					'card'               => $gateway,
					self::PAYMENT_METHOD => $klarna_gateway,
				];
			}
		);
		$mock_mode = $this->createMock( Mode::class );
		$mock_mode->method( 'is_live' )->willReturn( true );
		$mock_account = $this->createMock( WC_Payments_Account::class );
		$mock_account->method( 'get_cached_account_data' )->willReturn( self::LIVE_ACCOUNT );

		return new KlarnaAutoEnablementService(
			$this->mock_capability_request_service,
			$gateway,
			$mock_account,
			$mock_mode,
			$legacy_proxy,
			$this->mock_logger
		);
	}

	/**
	 * Returns the IDs of the Inbox notes telling the merchant that Klarna was turned on.
	 *
	 * @return array
	 */
	private function get_inbox_note_ids(): array {
		return Notes::load_data_store()->get_notes_with_name( 'wc-payments-notes-klarna-auto-enabled' );
	}

	/**
	 * Stores an activated state with Klarna still enabled.
	 */
	private function set_activated_state(): void {
		$this->enabled_payment_method_ids = [ 'card', self::PAYMENT_METHOD ];
		$this->store_state(
			[
				'status'         => 'activated',
				'plugin_version' => self::PLUGIN_VERSION,
			]
		);
	}

	/**
	 * Stores the promotion state as the service does: not autoloaded, so it is cached per key.
	 *
	 * @param array|bool $state State, or false for none.
	 */
	private function store_state( $state ): void {
		update_option( self::OPTION_NAME, $state, false );
	}

	/**
	 * Stores a requested state.
	 */
	private function set_requested_state(): void {
		$this->store_state( [ 'status' => 'requested' ] );
	}

	/**
	 * Creates a Multi-Currency mock with the given currencies enabled.
	 *
	 * @param string[] $currency_codes Enabled currency codes.
	 * @param bool     $initialized    Whether Multi-Currency is initialized.
	 *
	 * @return MultiCurrency|MockObject
	 */
	private function create_multi_currency_mock( array $currency_codes, bool $initialized = true ) {
		$multi_currency = $this->createMock( MultiCurrency::class );
		$multi_currency->method( 'is_initialized' )->willReturn( $initialized );
		$multi_currency->method( 'get_enabled_currencies' )->willReturn( array_fill_keys( $currency_codes, true ) );
		return $multi_currency;
	}

	/**
	 * Creates a gateway mock sharing the enabled payment method IDs.
	 *
	 * @return WC_Payment_Gateway_WCPay|MockObject
	 */
	private function create_gateway_mock() {
		$gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$gateway->method( 'get_option_key' )->willReturn( self::SETTINGS_KEY );
		// As the real gateway, so the test would notice the service reading the capability from account data.
		$gateway->method( 'get_payment_method_capability_key_map' )->willReturn( [ self::PAYMENT_METHOD => self::CAPABILITY_KEY ] );
		$gateway->method( 'get_account_domestic_currency' )->willReturn( strtolower( self::ACCOUNT_CURRENCY ) );
		$gateway->method( 'is_enabled' )->willReturnCallback(
			function () {
				return $this->wcpay_enabled;
			}
		);
		$gateway->method( 'find_other_plugin_gateways' )->willReturnCallback(
			function ( $payment_method_id ) {
				$this->assertSame( 'klarna', $payment_method_id );
				if ( null === $this->other_klarna_gateways ) {
					throw new \Exception( 'Gateway failed.' );
				}
				return $this->other_klarna_gateways;
			}
		);
		$gateway->method( 'get_upe_enabled_payment_method_ids' )->willReturnCallback(
			function () {
				return $this->enabled_payment_method_ids;
			}
		);
		$gateway->method( 'update_option' )->willReturnCallback(
			function ( $key, $value ) {
				if ( 'upe_enabled_payment_method_ids' === $key ) {
					$this->enabled_payment_method_ids = $value;
				}
				return true;
			}
		);
		return $gateway;
	}
}
