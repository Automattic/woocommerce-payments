<?php
/**
 * Class SettingsScreenService
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\Service;

use Automattic\WooCommerce\Admin\Features\Features;
use Automattic\WooCommerce\Internal\Admin\Screens\Settings\SettingsScreen;
use WC_Payment_Gateway_WCPay;
use WC_Payments;
use WC_Payments_Utils;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * Adds the WooPayments settings to WooCommerce's experimental payment settings screen.
 *
 * WooCommerce shows a page for each core-data entity of kind `woo_settings_payments`. This class supplies
 * the entities, their fields and their layout, and the settings route the entities load and save through.
 */
class SettingsScreenService {
	/**
	 * Name of the main settings entity. WooCommerce shows it at `/settings/payments/woopayments`.
	 */
	const SCREEN_ID = 'woopayments';

	/**
	 * Entity kind of WooCommerce's payment settings pages.
	 */
	const ENTITY_KIND = 'woo_settings_payments';

	/**
	 * Admin page of WooCommerce's payment settings screen.
	 */
	const PAGE_SLUG = 'wc-settings-screen-wp-admin';

	/**
	 * REST route of the settings record, under `wc/v3`. Every page edits the record at `{route}/woopayments`.
	 */
	const REST_ROUTE = '/payments/settings-dataform';

	/**
	 * Script that registers the entities and fields, and provides the existing WooPayments controls.
	 */
	const SCRIPT_HANDLE = 'wcpay-settings-screen';

	/**
	 * Built script module providing the JavaScript parts of the entity fields, without its extension.
	 */
	const FIELDS_MODULE = 'dist/settings-screen-modules/settings-screen-fields';

	/**
	 * Built script modules of the sub-page route, without their extension.
	 */
	const SUBPAGE_MODULES = [
		'route' => 'dist/settings-screen-modules/settings-screen-route',
		'stage' => 'dist/settings-screen-modules/settings-screen-stage',
	];

	/**
	 * Express checkout methods with their own customisation sub-page, keyed by the classic `method` argument.
	 * Each sub-page is an entity named `woopayments/{path}`.
	 */
	const EXPRESS_SUBPAGES = [
		'woopay'          => 'woopay',
		'payment_request' => 'apple-pay-google-pay',
		'amazon_pay'      => 'amazon-pay',
	];

	/**
	 * Path of the advanced fraud protection sub-page, the entity `woopayments/fraud-protection`.
	 */
	const FRAUD_PROTECTION_SUBPAGE = 'fraud-protection';

	/**
	 * WooCommerce feature flag gating the experimental admin screens.
	 */
	const WC_FEATURE_FLAG = 'experimental-admin-screens';

	/**
	 * Cards with a description. DataForm card descriptions can only be text, so each description is a
	 * read-only field, rendered with its links by the screen's script and placed first in its card.
	 */
	private const CARD_DESCRIPTIONS = [
		'fraud-protection'        => 'fraud_protection_description',
		'payouts'                 => 'payouts_description',
		'transactions'            => 'transactions_description',
		'customer-facing-details' => 'customer_facing_details_description',
	];

	/**
	 * Integer fields that the gateway can store as numeric strings.
	 */
	private const INTEGER_FIELDS = [
		'deposit_schedule_monthly_anchor',
		'payment_request_button_border_radius',
	];

	/**
	 * Whether the experimental payment settings screen is available (WooCommerce's feature flag is on
	 * and WordPress 7.2's Entity Fields API is present).
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return function_exists( 'wp_register_entity_fields' )
			&& class_exists( Features::class )
			&& Features::is_enabled( self::WC_FEATURE_FLAG );
	}

	/**
	 * Whether WooCommerce Core's experimental settings screen is registered and safe to route to.
	 *
	 * @return bool
	 */
	public static function is_screen_available(): bool {
		if ( ! self::is_enabled() || ! class_exists( SettingsScreen::class ) ) {
			return false;
		}

		// After `init` in wp-admin, Core's `AdminScreens` has loaded `routes/build.php` if the screen is built.
		if ( is_admin() && did_action( 'init' ) ) {
			return function_exists( 'woocommerce_routes_wc_settings_screen_wp_admin_render_page' );
		}

		return true;
	}

	/**
	 * Registers hooks when the screen is enabled.
	 */
	public function init_hooks(): void {
		if ( ! self::is_enabled() ) {
			return;
		}

		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_action( 'wp_entity_fields_api_init', [ $this, 'register_entity_fields' ] );
		add_filter( 'get_entity_view_config_' . self::ENTITY_KIND . '_' . self::SCREEN_ID, [ $this, 'get_view_config' ] );
		foreach ( self::EXPRESS_SUBPAGES as $method => $path ) {
			add_filter(
				'get_entity_view_config_' . self::ENTITY_KIND . '_' . self::get_subpage_name( $path ),
				fn( $config ) => $this->get_subpage_view_config( $config, $method )
			);
		}
		add_filter( 'get_entity_view_config_' . self::ENTITY_KIND . '_' . self::get_subpage_name( self::FRAUD_PROTECTION_SUBPAGE ), [ $this, 'get_fraud_protection_view_config' ] );
		// wp-build fires this while it enqueues the screen's scripts, only on the screen.
		add_action( self::PAGE_SLUG . '_init', [ $this, 'enqueue_scripts' ] );
		add_action( 'admin_init', [ $this, 'maybe_redirect_classic_settings' ], 15 );
		add_filter( 'wcpay_js_settings', [ $this, 'add_js_settings' ] );
	}

	/**
	 * Exposes settings screen availability to WooPayments admin scripts.
	 *
	 * @param array $settings Localized `wcpaySettings` array.
	 * @return array
	 */
	public function add_js_settings( array $settings ): array {
		$settings['isSettingsScreenEnabled'] = self::is_screen_available();
		return $settings;
	}

	/**
	 * Gets the settings screen URL for the main page or an express checkout sub-page.
	 *
	 * @param string $method Optional classic `method` query parameter (e.g. `woopay`).
	 * @return string
	 */
	public static function get_url_for_method( string $method = '' ): string {
		if ( '' !== $method && isset( self::EXPRESS_SUBPAGES[ $method ] ) ) {
			return self::get_page_url( self::get_subpage_name( self::EXPRESS_SUBPAGES[ $method ] ) );
		}

		return self::get_page_url( self::SCREEN_ID );
	}

	/**
	 * Resolves a classic WooPayments settings admin request to its new settings screen URL, or `null` if it does not match.
	 *
	 * @param array $query_params Unslashed query parameters (`$_GET`).
	 * @return string|null
	 */
	public static function resolve_classic_redirect_url( array $query_params ): ?string {
		$page = isset( $query_params['page'] ) && is_string( $query_params['page'] ) ? $query_params['page'] : '';

		if ( 'wc-admin' === $page ) {
			$path = isset( $query_params['path'] ) && is_string( $query_params['path'] ) ? $query_params['path'] : '';
			if ( '/payments/fraud-protection' === $path ) {
				return self::get_page_url( self::get_subpage_name( self::FRAUD_PROTECTION_SUBPAGE ) );
			}
			return null;
		}

		if ( 'wc-settings' !== $page ) {
			return null;
		}

		$tab     = isset( $query_params['tab'] ) && is_string( $query_params['tab'] ) ? $query_params['tab'] : '';
		$section = isset( $query_params['section'] ) && is_string( $query_params['section'] ) ? $query_params['section'] : '';
		if ( 'checkout' !== $tab ) {
			return null;
		}

		$gateway_id = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		if ( $gateway_id !== $section && 0 !== strpos( $section, $gateway_id . '_' ) ) {
			return null;
		}

		$method = isset( $query_params['method'] ) && is_string( $query_params['method'] ) ? $query_params['method'] : '';
		return self::get_url_for_method( $method );
	}

	/**
	 * Redirects direct visits to classic WooPayments settings URLs to the new settings screen when available.
	 */
	public function maybe_redirect_classic_settings(): void {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_woocommerce' ) || ! self::is_screen_available() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only checking whether the request is a POST form submission.
		if ( ! empty( $_POST ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect based on route query params.
		$target = self::resolve_classic_redirect_url( wp_unslash( $_GET ) );
		if ( null === $target ) {
			return;
		}

		$redirect_result = wp_safe_redirect( $target );
		if ( true === $redirect_result ) {
			exit; // @codeCoverageIgnore
		}
	}

	/**
	 * Gets the name of a sub-page's entity. WooPayments' own route shows it at `/settings/payments/{name}`, below the main page.
	 *
	 * @param string $path The sub-page's path, such as `woopay`.
	 * @return string
	 */
	public static function get_subpage_name( string $path ): string {
		return self::SCREEN_ID . '/' . $path;
	}

	/**
	 * Gets the URL of a page of the settings screen.
	 *
	 * @param string $name The page's entity name.
	 * @return string
	 */
	public static function get_page_url( string $name ): string {
		return admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&p=/settings/payments/' . $name );
	}

	/**
	 * Gets the settings entities: the main page and its sub-pages, with their titles and fields.
	 *
	 * @return array<int, array{name: string, label: string, fields: array[]}>
	 */
	public function get_entities(): array {
		$entities = [
			[
				'name'   => self::SCREEN_ID,
				'label'  => __( 'WooPayments settings', 'woocommerce-payments' ),
				'fields' => $this->get_fields(),
			],
		];
		foreach ( $this->get_subpage_titles() as $method => $title ) {
			$entities[] = [
				'name'   => self::get_subpage_name( self::EXPRESS_SUBPAGES[ $method ] ),
				'label'  => $title,
				'fields' => $this->get_subpage_fields( $method ),
			];
		}
		$entities[] = [
			'name'   => self::get_subpage_name( self::FRAUD_PROTECTION_SUBPAGE ),
			'label'  => __( 'Advanced fraud protection', 'woocommerce-payments' ),
			'fields' => $this->get_fraud_protection_fields(),
		];
		return $entities;
	}

	/**
	 * Registers the settings entities' route.
	 */
	public function register_routes(): void {
		register_rest_route(
			'wc/v3',
			self::REST_ROUTE . '/(?P<id>' . self::SCREEN_ID . ')',
			[
				'methods'             => [ 'GET', 'POST', 'PUT' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'callback'            => [ $this, 'handle_settings_request' ],
			]
		);
	}

	/**
	 * Only store managers can read or change the settings. The delegated route checks this too.
	 *
	 * @return bool
	 */
	public function check_permission(): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Reads or saves the settings through the existing settings route, returning the saved record.
	 *
	 * The existing route keeps its validation and side effects. Its save response wraps the record
	 * in another response, so the saved settings are read again for core-data. Every entity reads the
	 * same settings, with the entity's name as the record ID.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_settings_request( WP_REST_Request $request ) {
		$id = (string) $request->get_param( 'id' );
		if ( 'GET' === $request->get_method() ) {
			return $this->get_record( $id );
		}

		$params = $request->get_params();
		unset( $params['id'] );

		// The existing route saves the advanced rules and the protection level only together, but core-data only sends changed values.
		$has_level = isset( $params['current_protection_level'] );
		$has_rules = array_key_exists( 'advanced_fraud_protection_settings', $params );
		if ( $has_level !== $has_rules ) {
			$current = $this->get_settings();
			if ( is_wp_error( $current ) ) {
				return $current;
			}
			if ( $has_level ) {
				$params['advanced_fraud_protection_settings'] = $current->get_data()['advanced_fraud_protection_settings'] ?? [];
			} else {
				$params['current_protection_level'] = $current->get_data()['current_protection_level'] ?? '';
			}
		}

		$save = new WP_REST_Request( 'POST', '/wc/v3/payments/settings' );
		$save->set_body_params( $params );
		$response = rest_do_request( $save );
		if ( $response->is_error() ) {
			return $response->as_error();
		}

		return $this->get_record( $id );
	}

	/**
	 * Gets the fields of the settings entity.
	 *
	 * @return array[]
	 */
	public function get_fields(): array {
		// Checkboxes, not toggles: the screen saves manually, and a toggle reads as a change that applies at once.
		$checkbox = static function ( string $id, string $label, string $description = '' ): array {
			return array_filter(
				[
					'id'          => $id,
					'type'        => 'boolean',
					'label'       => $label,
					'description' => $description,
					'Edit'        => 'checkbox',
				]
			);
		};
		$text     = static function ( string $id, string $label, string $type = 'text' ): array {
			return [
				'id'    => $id,
				'type'  => $type,
				'label' => $label,
			];
		};
		$select   = fn( string $id, string $label, array $options ): array => [
			'id'       => $id,
			'type'     => 'text',
			'label'    => $label,
			'Edit'     => 'select',
			'elements' => $this->format_select_elements( $options ),
		];

		$intervals = [
			'daily'   => __( 'Daily', 'woocommerce-payments' ),
			'weekly'  => __( 'Weekly', 'woocommerce-payments' ),
			'monthly' => __( 'Monthly', 'woocommerce-payments' ),
		];
		// Japanese accounts can't have daily payouts.
		if ( 'JP' === $this->get_account_country() ) {
			unset( $intervals['daily'] );
		}

		$descriptions = array_map(
			static fn( string $id ): array => [
				'id'       => $id,
				'type'     => 'text',
				'label'    => __( 'Description', 'woocommerce-payments' ),
				'readOnly' => true,
			],
			[ ...array_values( self::CARD_DESCRIPTIONS ), 'account_details_summary', 'account_status_notice', 'payout_bank_account', 'payout_schedule_notice', 'test_account_notice', 'fraud_protection_error', 'fraud_rules_link' ]
		);

		return array_merge(
			$descriptions,
			[
				[
					'id'    => 'is_test_mode_enabled',
					'type'  => 'boolean',
					'label' => __( 'Connection status', 'woocommerce-payments' ),
				],
				$text( 'account_communications_email', __( 'Notification email address', 'woocommerce-payments' ), 'email' ),
				array_merge(
					$select(
						'current_protection_level',
						__( 'Set your payment risk level', 'woocommerce-payments' ),
						[
							'basic'    => __( 'Basic', 'woocommerce-payments' ),
							'advanced' => __( 'Advanced', 'woocommerce-payments' ),
						]
					),
					[ 'Edit' => 'radio' ]
				),
				[
					'id'    => 'enabled_payment_method_ids',
					'label' => __( 'Payment methods', 'woocommerce-payments' ),
				],
				[
					'id'    => 'is_payment_request_enabled',
					'label' => __( 'Express checkouts', 'woocommerce-payments' ),
				],
				$checkbox(
					'is_saved_cards_enabled',
					__( 'Enable payments via saved cards', 'woocommerce-payments' ),
					__( 'When enabled, users will be able to pay with a saved card during checkout. Card details are stored in our platform, not on your store.', 'woocommerce-payments' )
				),
				$checkbox( 'is_manual_capture_enabled', __( 'Enable manual capture', 'woocommerce-payments' ) ),
				$text( 'account_statement_descriptor', __( 'Customer bank statement', 'woocommerce-payments' ) ),
				$text( 'account_statement_descriptor_kanji', __( 'Full bank statement (Kanji)', 'woocommerce-payments' ) ),
				$text( 'account_statement_descriptor_kana', __( 'Full bank statement (Kana)', 'woocommerce-payments' ) ),
				array_merge(
					$text( 'account_business_support_email', __( 'Support email', 'woocommerce-payments' ), 'email' ),
					[ 'description' => __( 'This may be visible on receipts, invoices, and automated emails from your store.', 'woocommerce-payments' ) ]
				),
				array_merge(
					$text( 'account_business_support_phone', __( 'Support phone number', 'woocommerce-payments' ) ),
					[
						'description' => __( "This number may appear on customer bank statements and in-person purchase receipts, but not in order emails. Use a number you're comfortable sharing publicly.", 'woocommerce-payments' ),
						'isValid'     => [ 'required' => true ],
					]
				),
				$select( 'deposit_schedule_interval', __( 'Frequency', 'woocommerce-payments' ), $intervals ),
				$select(
					'deposit_schedule_weekly_anchor',
					__( 'Day', 'woocommerce-payments' ),
					[
						'monday'    => __( 'Monday', 'woocommerce-payments' ),
						'tuesday'   => __( 'Tuesday', 'woocommerce-payments' ),
						'wednesday' => __( 'Wednesday', 'woocommerce-payments' ),
						'thursday'  => __( 'Thursday', 'woocommerce-payments' ),
						'friday'    => __( 'Friday', 'woocommerce-payments' ),
					]
				),
				[
					'id'    => 'deposit_schedule_monthly_anchor',
					'type'  => 'integer',
					'label' => __( 'Date', 'woocommerce-payments' ),
					'Edit'  => 'select',
				],
				$checkbox( 'is_multi_currency_enabled', __( 'Enable Multi-Currency', 'woocommerce-payments' ) ),
				$checkbox( 'is_stripe_billing_enabled', __( 'Enable Stripe Billing for future subscriptions', 'woocommerce-payments' ) ),
				$checkbox(
					'is_debug_log_enabled',
					__( 'Log error messages', 'woocommerce-payments' ),
					__( 'When enabled, payment error logs will be saved to WooCommerce > Status > Logs.', 'woocommerce-payments' )
				),
			]
		);
	}

	/**
	 * Lays the fields out as one page of cards, in the order of the designs.
	 *
	 * @param mixed $config The View Config container.
	 * @return mixed
	 */
	public function get_view_config( $config ) {
		if ( ! is_object( $config ) || ! is_callable( [ $config, 'merge' ] ) ) {
			return $config;
		}

		// The payment methods control shows the express checkouts too, in tabs inside its card.
		$payment_methods = $this->unlabelled_field( 'enabled_payment_method_ids' );

		// Frequency and day sit side by side.
		$payout_schedule     = [
			'id'       => 'payout-schedule',
			'layout'   => [ 'type' => 'row' ],
			'children' => [ 'deposit_schedule_interval', 'deposit_schedule_weekly_anchor', 'deposit_schedule_monthly_anchor' ],
		];
		$payout_bank_account = $this->unlabelled_field( 'payout_bank_account' );
		$fraud_rules_link    = $this->unlabelled_field( 'fraud_rules_link' );

		$cards = [
			'fraud-protection'        => [ __( 'Fraud protection', 'woocommerce-payments' ), [ $this->unlabelled_field( 'fraud_protection_error' ), 'current_protection_level', $fraud_rules_link ] ],
			'payouts'                 => [ __( 'Payout schedule', 'woocommerce-payments' ), [ $this->unlabelled_field( 'payout_schedule_notice' ), $payout_schedule, $payout_bank_account ] ],
			'payment-methods'         => [ __( 'Payment methods', 'woocommerce-payments' ), [ $payment_methods ] ],
			'transactions'            => [ __( 'Transaction preferences', 'woocommerce-payments' ), [ 'is_saved_cards_enabled', 'is_manual_capture_enabled', 'is_multi_currency_enabled', 'is_stripe_billing_enabled' ] ],
			'account-details'         => [ __( 'Account details', 'woocommerce-payments' ), [ $this->unlabelled_field( 'account_details_summary' ), 'account_communications_email' ] ],
			'customer-facing-details' => [ __( 'Customer-facing details', 'woocommerce-payments' ), [ 'account_statement_descriptor', 'account_statement_descriptor_kanji', 'account_statement_descriptor_kana', 'account_business_support_email', 'account_business_support_phone' ] ],
			'debug'                   => [ __( 'Debug mode', 'woocommerce-payments' ), [ 'is_debug_log_enabled' ] ],
		];

		// Notices about the whole account sit above the cards; the connection card starts collapsed with its status badge.
		$fields = [
			$this->unlabelled_field( 'test_account_notice' ),
			$this->unlabelled_field( 'account_status_notice' ),
			[
				'id'       => 'connection',
				'label'    => __( 'WooPayments connection', 'woocommerce-payments' ),
				'layout'   => [
					'type'          => 'card',
					'isCollapsible' => true,
					'isOpened'      => false,
					'summary'       => [
						[
							'id'         => 'is_test_mode_enabled',
							'visibility' => 'when-collapsed',
						],
					],
				],
				'children' => [ $this->unlabelled_field( 'is_test_mode_enabled' ) ],
			],
		];
		foreach ( $cards as $id => [ $label, $children ] ) {
			if ( isset( self::CARD_DESCRIPTIONS[ $id ] ) ) {
				array_unshift( $children, $this->unlabelled_field( self::CARD_DESCRIPTIONS[ $id ] ) );
			}
			$fields[] = $this->collapsible_card( $id, $label, $children );
		}

		return $config->merge(
			[
				'form' => [
					'layout' => [
						'type'          => 'regular',
						'labelPosition' => 'top',
					],
					'fields' => $fields,
				],
			],
			1
		);
	}

	/**
	 * Registers the main page and sub-page fields with the WordPress 7.2 Entity Fields API.
	 *
	 * The JavaScript parts (custom controls, visibility, validation, value getters/setters) are
	 * supplied by the `fields` script module, which reads them from the settings-screen script.
	 */
	public function register_entity_fields(): void {
		if ( ! function_exists( 'wp_register_entity_fields' ) ) {
			return;
		}

		$module_id = null;
		if ( null !== $this->register_script_module( 'fields', self::FIELDS_MODULE ) ) {
			$module_id = self::SCRIPT_HANDLE . '/fields';
		}

		foreach ( $this->get_entities() as $entity ) {
			wp_register_entity_fields(
				'woocommerce-payments',
				self::ENTITY_KIND,
				$entity['name'],
				$entity['fields'],
				$module_id
			);
		}
	}

	/**
	 * Enqueues the screen's script and styles on the payment settings screen, and adds the sub-page route.
	 *
	 * The script registers the entities before the screen loads and exposes the JavaScript parts of
	 * their fields for the fields script module.
	 */
	public function enqueue_scripts(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$entities = array_map(
			static fn( array $entity ): array => [
				'name'  => $entity['name'],
				'label' => $entity['label'],
			],
			$this->get_entities()
		);

		$account_country      = $this->get_account_country();
		$countries            = WC()->countries->get_countries();
		$account_country_name = $countries[ $account_country ] ?? $account_country;

		WC_Payments::register_script_with_dependencies(
			self::SCRIPT_HANDLE,
			'dist/settings-screen',
			array_merge( $this->register_subpage_route(), [ 'wp-api-request' ] )
		);
		wp_localize_script(
			self::SCRIPT_HANDLE,
			'wcpaySettingsScreenConfig',
			[
				'kind'               => self::ENTITY_KIND,
				'baseURL'            => '/wc/v3' . self::REST_ROUTE,
				'recordId'           => self::SCREEN_ID,
				'entities'           => $entities,
				'fraudRulesUrl'      => self::get_page_url( self::get_subpage_name( self::FRAUD_PROTECTION_SUBPAGE ) ),
				'payoutsUrl'         => admin_url( 'admin.php?page=wc-admin&path=/payments/deposits' ),
				'overviewUrl'        => admin_url( 'admin.php?page=wc-admin&path=/payments/overview' ),
				'logsUrl'            => admin_url( 'admin.php?page=wc-status&tab=logs' ),
				'accountCountryName' => $account_country_name,
			]
		);
		wp_enqueue_script( self::SCRIPT_HANDLE );
		wp_set_script_translations( self::SCRIPT_HANDLE, 'woocommerce-payments' );
		WC_Payments_Utils::register_style(
			self::SCRIPT_HANDLE,
			plugins_url( 'dist/settings-screen.css', WCPAY_PLUGIN_FILE ),
			// The reused classic controls include WooCommerce components, such as the fraud rules' amount inputs.
			[ 'wc-components' ],
			WC_Payments::get_file_version( 'dist/settings-screen.css' ),
			'all'
		);
		wp_enqueue_style( self::SCRIPT_HANDLE );

		/**
		 * Adds the account data the existing settings controls need.
		 *
		 * @since 11.2.0
		 *
		 * @param string $handle The screen's script handle.
		 */
		do_action( 'wcpay_settings_screen_register_scripts', self::SCRIPT_HANDLE );
	}

	/**
	 * Gets the fields of an express checkout's customisation sub-page.
	 *
	 * Each method's placement is stored as the method's ID in the express checkout location lists, so the
	 * script module maps the `{method}_on_{location}` checkboxes to those lists. The button style is shared by
	 * all express checkout buttons, as on the classic page.
	 *
	 * @param string $method The express checkout method, a key of `EXPRESS_SUBPAGES`.
	 * @return array[]
	 */
	public function get_subpage_fields( string $method ): array {
		$read_only = static fn( string $id ): array => [
			'id'       => $id,
			'type'     => 'text',
			'label'    => __( 'Description', 'woocommerce-payments' ),
			'readOnly' => true,
		];
		$select    = fn( string $id, string $label, string $edit ): array => [
			'id'       => $id,
			'type'     => 'text',
			'label'    => $label,
			'Edit'     => $edit,
			'elements' => $this->format_select_elements( $this->get_form_field_options( $id ) ),
		];

		$fields = [ $read_only( "{$method}_placement_description" ) ];
		foreach ( [
			'product'  => __( 'Show on product page', 'woocommerce-payments' ),
			'cart'     => __( 'Show on cart page', 'woocommerce-payments' ),
			'checkout' => __( 'Show on checkout page', 'woocommerce-payments' ),
		] as $location => $label ) {
			$fields[] = [
				'id'    => "{$method}_on_{$location}",
				'type'  => 'boolean',
				'label' => $label,
				'Edit'  => 'checkbox',
			];
		}

		if ( 'woopay' === $method ) {
			$fields[] = [
				'id'    => 'woopay_store_logo',
				'type'  => 'text',
				'label' => __( 'Checkout logo', 'woocommerce-payments' ),
			];
			$fields[] = [
				'id'    => 'is_woopay_global_theme_support_enabled',
				'type'  => 'boolean',
				'label' => __( 'Enable global theme support', 'woocommerce-payments' ),
				'Edit'  => 'checkbox',
			];
			$fields[] = [
				'id'    => 'woopay_custom_message',
				'type'  => 'text',
				'label' => __( 'Checkout policies', 'woocommerce-payments' ),
				'Edit'  => 'textarea',
			];
			$fields[] = $read_only( 'woopay_checkout_preview' );
		}

		if ( 'amazon_pay' !== $method ) {
			$fields[] = $read_only( 'button_style_description' );
			$fields[] = $select( 'payment_request_button_type', __( 'Button label', 'woocommerce-payments' ), 'select' );
			$fields[] = $select( 'payment_request_button_size', __( 'Button size', 'woocommerce-payments' ), 'radio' );
			$fields[] = $select( 'payment_request_button_theme', __( 'Theme', 'woocommerce-payments' ), 'radio' );
			// DataForm's number input, with the 0 to 30 pixel range of the classic page. The express checkout buttons need a radius, so it can't be left empty.
			// Only a direct REST request can store a radius outside that range. Such a value fails validation, and the page can't be saved until it's changed.
			$fields[] = [
				'id'          => 'payment_request_button_border_radius',
				'type'        => 'integer',
				'label'       => __( 'Corner radius (px)', 'woocommerce-payments' ),
				'description' => __( 'Controls the corner roundness of express payment buttons.', 'woocommerce-payments' ),
				'isValid'     => [
					'required' => true,
					'min'      => 0,
					'max'      => 30,
				],
			];
			$fields[] = $read_only( 'button_preview' );
		}

		return $fields;
	}

	/**
	 * Lays out an express checkout's customisation sub-page as cards, in the order of the designs.
	 *
	 * @param mixed  $config The View Config container.
	 * @param string $method The express checkout method, a key of `EXPRESS_SUBPAGES`.
	 * @return mixed
	 */
	public function get_subpage_view_config( $config, string $method ) {
		if ( ! is_object( $config ) || ! is_callable( [ $config, 'merge' ] ) ) {
			return $config;
		}

		$cards = [
			$this->collapsible_card( 'placement', __( 'Button placement', 'woocommerce-payments' ), [ $this->unlabelled_field( "{$method}_placement_description" ), "{$method}_on_product", "{$method}_on_cart", "{$method}_on_checkout" ] ),
		];
		if ( 'woopay' === $method ) {
			$cards[] = $this->collapsible_card( 'appearance', __( 'Checkout appearance', 'woocommerce-payments' ), [ 'woopay_store_logo', $this->unlabelled_field( 'is_woopay_global_theme_support_enabled' ), 'woopay_custom_message', $this->unlabelled_field( 'woopay_checkout_preview' ) ] );
		}
		if ( 'amazon_pay' !== $method ) {
			$cards[] = $this->collapsible_card( 'button-style', __( 'Button style', 'woocommerce-payments' ), [ $this->unlabelled_field( 'button_style_description' ), 'payment_request_button_type', 'payment_request_button_size', 'payment_request_button_theme', 'payment_request_button_border_radius', $this->unlabelled_field( 'button_preview' ) ] );
		}

		return $config->merge(
			[
				'form' => [
					'layout' => [
						'type'          => 'regular',
						'labelPosition' => 'top',
					],
					'fields' => $cards,
				],
			],
			1
		);
	}

	/**
	 * Gets the fields of the advanced fraud protection sub-page.
	 *
	 * The rules are one field: the script module renders the existing rule cards, which edit the ruleset together.
	 *
	 * @return array[]
	 */
	public function get_fraud_protection_fields(): array {
		return [
			[
				'id'    => 'advanced_fraud_protection_settings',
				'label' => __( 'Advanced fraud protection', 'woocommerce-payments' ),
			],
		];
	}

	/**
	 * Lays out the advanced fraud protection sub-page. The rule cards are the field's own cards.
	 *
	 * @param mixed $config The View Config container.
	 * @return mixed
	 */
	public function get_fraud_protection_view_config( $config ) {
		if ( ! is_object( $config ) || ! is_callable( [ $config, 'merge' ] ) ) {
			return $config;
		}

		return $config->merge(
			[
				'form' => [
					'layout' => [
						'type'          => 'regular',
						'labelPosition' => 'none',
					],
					'fields' => [ 'advanced_fraud_protection_settings' ],
				],
			],
			1
		);
	}

	/**
	 * Adds the sub-pages to the screen as WooPayments' own route, `/settings/payments/woopayments/{path}`.
	 *
	 * WooCommerce shows one page per entity and leaves sub-pages to plugins. The route's script modules
	 * use some WordPress scripts, which script modules can't depend on, so the screen's script loads them.
	 *
	 * @return string[] Handles of the WordPress scripts the route's modules use.
	 */
	private function register_subpage_route(): array {
		// wp-build generates this from the screen's page, and WooCommerce only loads it while it loads the screen.
		if ( ! function_exists( 'woocommerce_routes_register_wc_settings_screen_wp_admin_route' ) ) {
			return [];
		}

		$dependencies = [];
		foreach ( self::SUBPAGE_MODULES as $part => $path ) {
			$module_deps = $this->register_script_module( $part, $path );
			if ( null === $module_deps ) {
				return [];
			}
			$dependencies = array_merge( $dependencies, $module_deps );
		}

		woocommerce_routes_register_wc_settings_screen_wp_admin_route(
			'/settings/payments/' . self::SCREEN_ID . '/$subpage',
			self::SCRIPT_HANDLE . '/stage',
			self::SCRIPT_HANDLE . '/route'
		);

		return array_values( array_unique( $dependencies ) );
	}

	/**
	 * Registers one built script module and returns the WordPress script handles it depends on, or
	 * `null` if the module's asset file has not been built.
	 *
	 * @param string $part Module suffix under `SCRIPT_HANDLE`, such as `fields`, `route`, or `stage`.
	 * @param string $path Built module path relative to the plugin root, without extension.
	 * @return string[]|null
	 */
	private function register_script_module( string $part, string $path ): ?array {
		$asset_path = WCPAY_ABSPATH . $path . '.asset.php';
		if ( ! function_exists( 'wp_register_script_module' ) || ! file_exists( $asset_path ) ) {
			return null;
		}
		$asset = require $asset_path; // nosemgrep: audit.php.lang.security.file.inclusion-arg -- server generated path is used.
		$id    = self::SCRIPT_HANDLE . '/' . $part;
		wp_register_script_module( $id, plugins_url( $path . '.js', WCPAY_PLUGIN_FILE ), $asset['module_dependencies'], $asset['version'] );
		if ( function_exists( 'wp_set_script_module_translations' ) ) {
			wp_set_script_module_translations( $id, 'woocommerce-payments' );
		}
		return $asset['dependencies'];
	}

	/**
	 * Gets the titles of the express checkout sub-pages, keyed by method.
	 *
	 * @return array<string, string>
	 */
	private function get_subpage_titles(): array {
		return [
			'woopay'          => __( 'WooPay', 'woocommerce-payments' ),
			'payment_request' => __( 'Apple Pay / Google Pay', 'woocommerce-payments' ),
			'amazon_pay'      => __( 'Amazon Pay', 'woocommerce-payments' ),
		];
	}

	/**
	 * Gets the options of one of the gateway's form fields, such as the express checkout button types.
	 *
	 * @param string $key The form field key.
	 * @return array<string, string>
	 */
	private function get_form_field_options( string $key ): array {
		$options = WC_Payments::get_gateway()->get_form_fields()[ $key ]['options'] ?? [];
		return is_array( $options ) ? $options : [];
	}

	/**
	 * Reads the current settings through the existing settings route.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	private function get_settings() {
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/payments/settings' ) );
		return $response->is_error() ? $response->as_error() : $response;
	}

	/**
	 * Reads the current settings as the pages' record.
	 *
	 * @param string $id The record ID.
	 * @return WP_REST_Response|WP_Error
	 */
	private function get_record( string $id ) {
		$response = $this->get_settings();
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data = $response->get_data();
		$data = is_array( $data ) ? $data : [];
		foreach ( self::INTEGER_FIELDS as $field ) {
			if ( isset( $data[ $field ] ) && rest_is_integer( $data[ $field ] ) ) {
				$data[ $field ] = (int) $data[ $field ];
			}
		}
		return new WP_REST_Response( array_merge( $data, [ 'id' => $id ] ) );
	}

	/**
	 * Formats a `[ value => label ]` map into DataForm `elements`.
	 *
	 * @param array<string|int, string> $options Key-label pairs.
	 * @return array<int, array{value: string|int, label: string}>
	 */
	private function format_select_elements( array $options ): array {
		return array_map(
			static fn( $value, $option_label ): array => [
				'value' => $value,
				'label' => $option_label,
			],
			array_keys( $options ),
			$options
		);
	}

	/**
	 * Builds a DataForm field layout entry without a field label.
	 *
	 * @param string $id Field ID.
	 * @return array
	 */
	private function unlabelled_field( string $id ): array {
		return [
			'id'     => $id,
			'layout' => [
				'type'          => 'regular',
				'labelPosition' => 'none',
			],
		];
	}

	/**
	 * Builds a collapsible DataForm card layout entry.
	 *
	 * @param string                   $id        Card ID.
	 * @param string                   $label     Card title.
	 * @param array<int, string|array> $children  Field IDs or layout entries inside the card.
	 * @param bool                     $is_opened Whether the card starts expanded.
	 * @return array
	 */
	private function collapsible_card( string $id, string $label, array $children, bool $is_opened = true ): array {
		return [
			'id'       => $id,
			'label'    => $label,
			'layout'   => [
				'type'          => 'card',
				'isCollapsible' => true,
				'isOpened'      => $is_opened,
			],
			'children' => $children,
		];
	}

	/**
	 * Gets the country of the connected account.
	 *
	 * @return string
	 */
	private function get_account_country(): string {
		return (string) WC_Payments::get_gateway()->get_option( 'account_country' );
	}
}
