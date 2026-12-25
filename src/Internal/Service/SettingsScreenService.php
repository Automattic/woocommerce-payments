<?php
/**
 * Class SettingsScreenService
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\Service;

use Automattic\WooCommerce\Admin\Features\Features;
use WC_Payments;
use WC_Payments_Account;
use WC_Payments_Utils;
use WCPay\Constants\Country_Code;
use WP_REST_Request;
use WP_REST_Response;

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
	 * Script that registers the entities and provides the existing WooPayments controls.
	 */
	const SCRIPT_HANDLE = 'wcpay-settings-screen';

	/**
	 * Built script module providing the JavaScript parts of the entity fields, without its extension.
	 */
	const FIELDS_MODULE = 'dist/settings-screen-modules/settings-screen-fields';

	/**
	 * WooCommerce feature flag gating the experimental admin screens.
	 */
	const WC_FEATURE_FLAG = 'experimental-admin-screens';

	/**
	 * Cards with a description. Workaround for DataForm card descriptions only accepting plain text:
	 * each description is registered as a read-only, unlabelled first field in its card.
	 *
	 * @see https://github.com/WordPress/gutenberg/pull/80807#discussion_r3843817932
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
	 * Registers hooks when the screen is enabled.
	 */
	public function init_hooks(): void {
		if ( ! self::is_enabled() ) {
			return;
		}

		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_action( 'wp_entity_fields_api_init', [ $this, 'register_entity_fields' ] );
		add_filter( 'get_entity_view_config_' . self::ENTITY_KIND . '_' . self::SCREEN_ID, [ $this, 'get_view_config' ] );
		// wp-build fires this while it enqueues the screen's scripts, only on the screen.
		add_action( self::PAGE_SLUG . '_init', [ $this, 'enqueue_scripts' ] );
	}

	/**
	 * Gets the settings entities: the main page, with its title and fields.
	 *
	 * @return array<int, array{name: string, label: string, fields: array[]}>
	 */
	public function get_entities(): array {
		return [
			[
				'name'   => self::SCREEN_ID,
				'label'  => __( 'WooPayments settings', 'woocommerce-payments' ),
				'fields' => $this->get_fields(),
			],
		];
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
	 * Reads or saves settings through the existing settings route, returning the saved record.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public function handle_settings_request( WP_REST_Request $request ): WP_REST_Response {
		if ( ! in_array( $request->get_method(), [ 'POST', 'PUT' ], true ) ) {
			$response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/payments/settings' ) );
		} else {
			$params = $request->get_params();
			unset( $params['id'] );

			$save = new WP_REST_Request( 'POST', '/wc/v3/payments/settings' );
			$save->set_body_params( $params );
			$response = rest_do_request( $save );
		}

		if ( $response->is_error() ) {
			return $this->format_error_response( $response );
		}

		return $this->format_record( $response );
	}

	/**
	 * Gets the fields of the settings entity.
	 *
	 * @return array[]
	 */
	public function get_fields(): array {
		$toggle   = static function ( string $id, string $label, string $description = '' ): array {
			return array_filter(
				[
					'id'          => $id,
					'type'        => 'boolean',
					'label'       => $label,
					'description' => $description,
					'Edit'        => 'toggle',
				]
			);
		};
		$checkbox = static fn( string $id, string $label, string $description = '' ): array => array_merge( $toggle( $id, $label, $description ), [ 'Edit' => 'checkbox' ] );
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
		if ( Country_Code::JAPAN === $this->get_account_country() ) {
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
				$toggle(
					'is_saved_cards_enabled',
					__( 'Enable payments via saved cards', 'woocommerce-payments' ),
					__( 'When enabled, users will be able to pay with a saved card during checkout. Card details are stored in our platform, not on your store.', 'woocommerce-payments' )
				),
				$toggle( 'is_manual_capture_enabled', __( 'Enable manual capture', 'woocommerce-payments' ) ),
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
				$toggle( 'is_multi_currency_enabled', __( 'Enable Multi-Currency', 'woocommerce-payments' ) ),
				$toggle( 'is_stripe_billing_enabled', __( 'Enable Stripe Billing for future subscriptions', 'woocommerce-payments' ) ),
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

		$payout_schedule = [
			'id'       => 'payout-schedule',
			'layout'   => [ 'type' => 'row' ],
			'children' => [ 'deposit_schedule_interval', 'deposit_schedule_weekly_anchor', 'deposit_schedule_monthly_anchor' ],
		];

		$cards = [
			'fraud-protection'        => [ __( 'Fraud protection', 'woocommerce-payments' ), [ $this->unlabelled_field( 'fraud_protection_error' ), 'current_protection_level', $this->unlabelled_field( 'fraud_rules_link' ) ] ],
			'payouts'                 => [ __( 'Payout schedule', 'woocommerce-payments' ), [ $this->unlabelled_field( 'payout_schedule_notice' ), $payout_schedule, $this->unlabelled_field( 'payout_bank_account' ) ] ],
			'payment-methods'         => [ __( 'Payment methods', 'woocommerce-payments' ), [ $this->unlabelled_field( 'enabled_payment_method_ids' ) ] ],
			'transactions'            => [ __( 'Transaction preferences', 'woocommerce-payments' ), [ 'is_saved_cards_enabled', 'is_manual_capture_enabled', 'is_multi_currency_enabled', 'is_stripe_billing_enabled' ] ],
			'account-details'         => [ __( 'Account details', 'woocommerce-payments' ), [ $this->unlabelled_field( 'account_details_summary' ), 'account_communications_email' ] ],
			'customer-facing-details' => [ __( 'Customer-facing details', 'woocommerce-payments' ), [ 'account_statement_descriptor', 'account_statement_descriptor_kanji', 'account_statement_descriptor_kana', 'account_business_support_email', 'account_business_support_phone' ] ],
			'debug'                   => [ __( 'Debug mode', 'woocommerce-payments' ), [ 'is_debug_log_enabled' ] ],
		];

		$fields = [
			$this->unlabelled_field( 'test_account_notice' ),
			$this->unlabelled_field( 'account_status_notice' ),
			$this->collapsible_card(
				'connection',
				__( 'WooPayments connection', 'woocommerce-payments' ),
				[ $this->unlabelled_field( 'is_test_mode_enabled' ) ],
				[
					'isOpened' => false,
					'summary'  => [
						[
							'id'         => 'is_test_mode_enabled',
							'visibility' => 'when-collapsed',
						],
					],
				]
			),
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
	 * Registers the settings entity fields with the WordPress 7.2 Entity Fields API.
	 */
	public function register_entity_fields(): void {
		if ( ! function_exists( 'wp_register_entity_fields' ) ) {
			return; // @codeCoverageIgnore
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
	 * Enqueues the screen's script and styles on the payment settings screen.
	 */
	public function enqueue_scripts(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( file_exists( WCPAY_ABSPATH . 'dist/settings-screen.js' ) ) {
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

			WC_Payments::register_script_with_dependencies( self::SCRIPT_HANDLE, 'dist/settings-screen' );
			wp_localize_script(
				self::SCRIPT_HANDLE,
				'wcpaySettingsScreenConfig',
				[
					'kind'               => self::ENTITY_KIND,
					'baseURL'            => '/wc/v3' . self::REST_ROUTE,
					'recordId'           => self::SCREEN_ID,
					'entities'           => $entities,
					'fraudRulesUrl'      => admin_url( 'admin.php?page=wc-admin&path=/payments/fraud-protection' ),
					'payoutsUrl'         => admin_url( 'admin.php?page=wc-admin&path=/payments/payouts' ),
					'overviewUrl'        => WC_Payments_Account::get_overview_page_url(),
					'logsUrl'            => admin_url( 'admin.php?page=wc-status&tab=logs' ),
					'accountCountryName' => $account_country_name,
				]
			);
			wp_enqueue_script( self::SCRIPT_HANDLE );

			/**
			 * Adds the account data and styles the existing settings controls need.
			 *
			 * @since 11.4.0
			 *
			 * @param string $handle The screen's script handle.
			 */
			do_action( 'wcpay_settings_screen_register_scripts', self::SCRIPT_HANDLE );
		}

		if ( file_exists( WCPAY_ABSPATH . 'dist/settings-screen.css' ) ) {
			WC_Payments_Utils::enqueue_style(
				self::SCRIPT_HANDLE,
				plugins_url( 'dist/settings-screen.css', WCPAY_PLUGIN_FILE ),
				[ 'WCPAY_ADMIN_SETTINGS' ],
				WC_Payments::get_file_version( 'dist/settings-screen.css' ),
				'all'
			);
		}
	}

	/**
	 * Registers one built script module and returns the WordPress script handles it depends on, or
	 * `null` if the module's asset file has not been built.
	 *
	 * @param string $part Module suffix under `SCRIPT_HANDLE`, such as `fields`.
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
	 * Normalises error payloads in place so the settings screen shows actionable messages while
	 * preserving status, headers, code, and extra error data.
	 *
	 * @param WP_REST_Response $response Error response from the delegated route.
	 * @return WP_REST_Response
	 */
	private function format_error_response( WP_REST_Response $response ): WP_REST_Response {
		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}

		if ( isset( $data['server_error'] ) && ! isset( $data['code'] ) ) {
			$extra = array_diff_key( $data, [ 'server_error' => true ] );
			$response->set_data(
				[
					'code'    => 'wcpay_server_error',
					'message' => (string) $data['server_error'],
					'data'    => array_merge( $extra, [ 'status' => $response->get_status() ] ),
				]
			);
			return $response;
		}

		if ( isset( $data['data']['params'] ) && is_array( $data['data']['params'] ) ) {
			$labels   = $this->get_field_labels();
			$messages = [];
			foreach ( $data['data']['params'] as $param => $param_message ) {
				if ( ! is_string( $param_message ) || '' === trim( $param_message ) ) {
					continue;
				}
				$decoded = html_entity_decode( $param_message, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$label   = is_string( $param ) ? ( $labels[ $param ] ?? null ) : null;
				if ( null !== $label && false === stripos( $decoded, $label ) ) {
					$decoded = sprintf( '%s: %s', $label, $decoded );
				}
				$messages[] = $decoded;
			}
			if ( ! empty( $messages ) ) {
				$data['message'] = implode( ' ', $messages );
				$response->set_data( $data );
			}
		}

		return $response;
	}

	/**
	 * Maps entity field IDs to their human-readable labels across all registered settings entities.
	 *
	 * @return array<string, string>
	 */
	private function get_field_labels(): array {
		$labels = [];
		foreach ( $this->get_entities() as $entity ) {
			foreach ( $entity['fields'] as $field ) {
				if ( isset( $field['id'], $field['label'] ) && is_string( $field['id'] ) && is_string( $field['label'] ) ) {
					$labels[ $field['id'] ] = $field['label'];
				}
			}
		}
		return $labels;
	}

	/**
	 * Formats a settings response as the pages' record in place, preserving status and headers.
	 *
	 * @param WP_REST_Response $response Response from the delegated settings route.
	 * @return WP_REST_Response
	 */
	private function format_record( WP_REST_Response $response ): WP_REST_Response {
		$data = $response->get_data();
		if ( $data instanceof WP_REST_Response ) {
			$data = $data->get_data();
		}
		$data = is_array( $data ) ? $data : [];
		foreach ( self::INTEGER_FIELDS as $field ) {
			if ( isset( $data[ $field ] ) && rest_is_integer( $data[ $field ] ) ) {
				$data[ $field ] = (int) $data[ $field ];
			}
		}
		$response->set_data( array_merge( $data, [ 'id' => self::SCREEN_ID ] ) );
		return $response;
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
	 * @param string  $id       Card ID.
	 * @param string  $label    Card title.
	 * @param array[] $children Field IDs or layout entries inside the card.
	 * @param array   $layout   Extra card layout overrides.
	 * @return array
	 */
	private function collapsible_card( string $id, string $label, array $children, array $layout = [] ): array {
		return [
			'id'       => $id,
			'label'    => $label,
			'layout'   => array_merge(
				[
					'type'          => 'card',
					'isCollapsible' => true,
					'isOpened'      => true,
				],
				$layout
			),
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
