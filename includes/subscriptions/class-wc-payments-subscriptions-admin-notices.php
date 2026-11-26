<?php
/**
 * Class WC_Payments_Subscriptions_Admin_Notices
 *
 * @package WooCommerce\Payments
 */

defined( 'ABSPATH' ) || exit;

use WCPay\Internal\Service\BundledSubscriptionsStateService;

/**
 * Tells store managers when their subscriptions still depend on the deprecated subscriptions feature built into
 * WooPayments, and what to do about it: install or activate WooCommerce Subscriptions, and optionally move
 * subscriptions linked to Stripe Billing to WooCommerce Subscriptions' own billing.
 *
 * The notice only reads the stored observation; counting happens in a background action.
 */
class WC_Payments_Subscriptions_Admin_Notices {
	/**
	 * Query argument of the link that hides the notice.
	 */
	const HIDE_QUERY_ARG = 'wcpay-hide-subscriptions-notice';

	/**
	 * Nonce action and query argument for the hide link.
	 */
	const NONCE_ACTION = 'wcpay_hide_subscriptions_notice';
	const NONCE_NAME   = '_wcpay_subscriptions_notice_nonce';

	/**
	 * User option (per site) recording that the user hid the notice.
	 */
	const HIDDEN_USER_OPTION = 'wcpay_bundled_subscriptions_notice_hidden';

	/**
	 * How long "Remind me in a week" hides a warning.
	 */
	const REMIND_AFTER = WEEK_IN_SECONDS;

	const LEVEL_WARNING = 'warning';
	const LEVEL_INFO    = 'info';

	/**
	 * WooCommerce Subscriptions' product page.
	 */
	const PRODUCT_URL = 'https://woocommerce.com/products/woocommerce-subscriptions/';

	/**
	 * WooPayments support.
	 */
	const SUPPORT_URL = 'https://woocommerce.com/my-account/contact-support/';

	/**
	 * The only plugin file WooPayments' built-in engine loader recognizes as WooCommerce Subscriptions. Activating a
	 * copy in another folder would load both engines in the same request, so the notice does not offer it.
	 */
	const SUBSCRIPTIONS_PLUGIN_FILE = 'woocommerce-subscriptions/woocommerce-subscriptions.php';

	/**
	 * The observation of the store's subscriptions.
	 *
	 * @var BundledSubscriptionsStateService|null
	 */
	private $state_service;

	/**
	 * Class constructor.
	 *
	 * @param BundledSubscriptionsStateService|null $state_service The observation service. Taken from the container when omitted.
	 */
	public function __construct( ?BundledSubscriptionsStateService $state_service = null ) {
		$this->state_service = $state_service;
	}

	/**
	 * Initializes this class's WP hooks.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'admin_notices', [ $this, 'display_stripe_billing_deprecation_notice' ] );
		add_action( 'admin_init', [ $this, 'handle_hide_request' ] );
	}

	/**
	 * Displays the notice when the store's subscriptions need the merchant's attention.
	 *
	 * The method keeps its original name so code that unhooks it keeps working.
	 *
	 * @return void
	 */
	public function display_stripe_billing_deprecation_notice() {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_woocommerce' ) || $this->is_excluded_screen() ) {
			return;
		}

		$notice = $this->get_notice();
		if ( null === $notice || ( empty( $notice['persistent'] ) && $this->is_hidden( $notice['level'] ) ) ) {
			return;
		}

		$this->render( $notice );
	}

	/**
	 * Records that the current user hid the notice, from the nonce-protected hide link.
	 *
	 * @return void
	 */
	public function handle_hide_request() {
		if ( ! isset( $_GET[ self::HIDE_QUERY_ARG ], $_GET[ self::NONCE_NAME ] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET[ self::NONCE_NAME ] ) ), self::NONCE_ACTION ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$level = sanitize_text_field( wp_unslash( $_GET[ self::HIDE_QUERY_ARG ] ) );
		if ( ! in_array( $level, [ self::LEVEL_WARNING, self::LEVEL_INFO ], true ) ) {
			return;
		}

		update_user_option(
			get_current_user_id(),
			self::HIDDEN_USER_OPTION,
			[
				'level' => $level,
				// A warning comes back after a week; the information notice stays hidden.
				'until' => self::LEVEL_WARNING === $level ? time() + self::REMIND_AFTER : 0,
			]
		);
	}

	/**
	 * Builds the notice from the stored observation.
	 *
	 * @return array|null `level`, `heading`, `text`, `links` (`url`, `label`, optional `button`) and optional
	 *                    `persistent` (it cannot be hidden), or null when there is nothing to say.
	 */
	public function get_notice(): ?array {
		$state    = $this->get_state_service();
		$snapshot = $state->get_snapshot();

		// Without a current observation there is nothing reliable to say.
		if ( null === $snapshot || ! $state->is_current( $snapshot ) || ! $state->is_fresh( $snapshot ) ) {
			return null;
		}

		// `other_live` is null where only linked subscriptions were counted: no engine and the built-in option off.
		$engine     = $snapshot['engine'];
		$linked     = (int) ( $snapshot['linked'] ?? 0 );
		$other_live = isset( $snapshot['other_live'] ) ? (int) $snapshot['other_live'] : null;

		$depends_on_builtin = in_array( $engine, [ BundledSubscriptionsStateService::ENGINE_WOOPAYMENTS_CORE, BundledSubscriptionsStateService::ENGINE_NONE ], true );
		$total              = $linked + (int) $other_live;

		if ( $depends_on_builtin && $total > 0 ) {
			$plugin_file = $this->get_subscriptions_plugin_file();
			if ( null === $plugin_file || ! $this->is_plugin_active( $plugin_file ) ) {
				return $this->get_install_message( $engine, $linked, $other_live, $plugin_file );
			}

			// WordPress lists WooCommerce Subscriptions as active but its API is not loaded: it stopped itself, and its own
			// notice tells administrators what it needs. Saying more would mean guessing its requirements, so there is no
			// install or activate advice, only the billing warning, which nothing else gives.
			if ( BundledSubscriptionsStateService::ENGINE_NONE !== $engine || 0 === $linked ) {
				return null;
			}

			return [
				'level'      => self::LEVEL_WARNING,
				'heading'    => __( 'Renewals of your Stripe Billing subscriptions are not being recorded', 'woocommerce-payments' ),
				'text'       => sprintf(
					/* translators: %d: number of subscriptions linked to Stripe Billing. */
					_n(
						'%d subscription on this store is linked to Stripe Billing, but WooCommerce Subscriptions isn\'t running, so WooCommerce can\'t record its renewals.',
						'%d subscriptions on this store are linked to Stripe Billing, but WooCommerce Subscriptions isn\'t running, so WooCommerce can\'t record their renewals.',
						$linked,
						'woocommerce-payments'
					),
					$linked
				) . ' ' . $this->get_unrecorded_payments_text(),
				'links'      => [ $this->get_transactions_link() ],
				'persistent' => true,
			];
		}

		if ( BundledSubscriptionsStateService::ENGINE_WC_SUBSCRIPTIONS === $engine && $linked > 0 && ! WC_Payments_Features::is_stripe_billing_enabled() ) {
			return [
				'level'   => self::LEVEL_INFO,
				'heading' => __( 'You can move your Stripe Billing subscriptions to WooCommerce Subscriptions', 'woocommerce-payments' ),
				// No count: the migration tool counts subscriptions in every status, and the two must not disagree.
				'text'    => __( 'Subscriptions on this store are linked to Stripe Billing. To have WooCommerce Subscriptions bill them on your store instead, use WooCommerce > Status > Tools > Migrate Stripe Billing subscriptions.', 'woocommerce-payments' ),
				'links'   => [
					[
						'url'   => admin_url( 'admin.php?page=wc-status&tab=tools' ),
						'label' => __( 'Open the migration tool', 'woocommerce-payments' ),
					],
				],
			];
		}

		return null;
	}

	/**
	 * The warning for live subscriptions that depend on the built-in engine, or that no engine runs.
	 *
	 * @param string      $engine      The engine in the observation.
	 * @param int         $linked      Live subscriptions linked to Stripe Billing.
	 * @param int|null    $other_live  Other live subscriptions, or null when they were not counted.
	 * @param string|null $plugin_file The installed, inactive WooCommerce Subscriptions file, or null when it is not installed.
	 *
	 * @return array
	 */
	private function get_install_message( string $engine, int $linked, ?int $other_live, ?string $plugin_file ): array {
		$total   = $linked + (int) $other_live;
		$heading = null === $plugin_file
			? __( 'Install WooCommerce Subscriptions to keep your subscriptions running', 'woocommerce-payments' )
			: __( 'Activate WooCommerce Subscriptions to keep your subscriptions running', 'woocommerce-payments' );

		if ( BundledSubscriptionsStateService::ENGINE_WOOPAYMENTS_CORE === $engine ) {
			$text = sprintf(
				/* translators: %d: number of subscriptions. */
				_n(
					'This store has %d subscription that depends on the subscriptions feature built into WooPayments. That feature is deprecated and will be removed in an upcoming version of WooPayments. To keep this subscription renewing, and to view, manage or cancel it, install and activate WooCommerce Subscriptions. Your subscription and its history carry over as they are.',
					'This store has %d subscriptions that depend on the subscriptions feature built into WooPayments. That feature is deprecated and will be removed in an upcoming version of WooPayments. To keep these subscriptions renewing, and to view, manage or cancel them, install and activate WooCommerce Subscriptions. Your subscriptions and their history carry over as they are.',
					$total,
					'woocommerce-payments'
				),
				$total
			);
		} elseif ( null === $other_live ) {
			// Only the linked subscriptions were counted, so the text cannot speak for the store's other subscriptions.
			$text = sprintf(
				/* translators: %d: number of subscriptions linked to Stripe Billing. */
				_n(
					'This store has %d subscription linked to Stripe Billing, but no subscriptions extension is active, so WooCommerce cannot record or manage its renewals here. Install and activate WooCommerce Subscriptions. Your subscription and its history carry over as they are. Once WooCommerce Subscriptions is active, you can move it to its own billing under WooCommerce > Status > Tools.',
					'This store has %d subscriptions linked to Stripe Billing, but no subscriptions extension is active, so WooCommerce cannot record or manage their renewals here. Install and activate WooCommerce Subscriptions. Your subscriptions and their history carry over as they are. Once WooCommerce Subscriptions is active, you can move them to its own billing under WooCommerce > Status > Tools.',
					$linked,
					'woocommerce-payments'
				),
				$linked
			);
		} else {
			$text = sprintf(
				/* translators: %d: number of subscriptions. */
				_n(
					'This store has %d subscription, but no subscriptions extension is active, so WooCommerce cannot record or manage its renewals here. Install and activate WooCommerce Subscriptions. Your subscription and its history carry over as they are.',
					'This store has %d subscriptions, but no subscriptions extension is active, so WooCommerce cannot record or manage their renewals here. Install and activate WooCommerce Subscriptions. Your subscriptions and their history carry over as they are.',
					$total,
					'woocommerce-payments'
				),
				$total
			);
		}

		// Where only the linked subscriptions were counted, the text above already speaks only of them.
		if ( $linked > 0 && 0 === $other_live ) {
			$text .= ' ' . _n(
				'It is linked to Stripe Billing. Once WooCommerce Subscriptions is active, you can move it to its own billing under WooCommerce > Status > Tools.',
				'They are all linked to Stripe Billing. Once WooCommerce Subscriptions is active, you can move them to its own billing under WooCommerce > Status > Tools.',
				$total,
				'woocommerce-payments'
			);
		} elseif ( null !== $other_live && $linked > 0 ) {
			$text .= ' ' . sprintf(
				/* translators: %d: number of subscriptions linked to Stripe Billing. */
				_n(
					'%d of them is linked to Stripe Billing. Once WooCommerce Subscriptions is active, you can move it to its own billing under WooCommerce > Status > Tools.',
					'%d of them are linked to Stripe Billing. Once WooCommerce Subscriptions is active, you can move them to its own billing under WooCommerce > Status > Tools.',
					$linked,
					'woocommerce-payments'
				),
				$linked
			);
		}

		$links         = $this->get_install_links( $plugin_file );
		$is_unrecorded = BundledSubscriptionsStateService::ENGINE_NONE === $engine && $linked > 0;
		if ( $is_unrecorded ) {
			$text   .= ' ' . $this->get_unrecorded_payments_text();
			$links[] = $this->get_transactions_link();
		}

		return [
			'level'      => self::LEVEL_WARNING,
			'heading'    => $heading,
			'text'       => $text,
			'links'      => $links,
			'persistent' => $is_unrecorded,
		];
	}

	/**
	 * What happens to Stripe Billing payments while no subscriptions engine records them.
	 *
	 * The wording says "may": subscriptions on hold have collection paused at Stripe.
	 *
	 * @return string
	 */
	private function get_unrecorded_payments_text(): string {
		return __( 'Stripe Billing may continue collecting payments. Check Payments > Transactions for successful charges. WooCommerce won\'t automatically create the missing renewal orders.', 'woocommerce-payments' );
	}

	/**
	 * The link to the transactions list, where those payments show.
	 *
	 * @return array
	 */
	private function get_transactions_link(): array {
		return [
			'url'   => admin_url( 'admin.php?page=wc-admin&path=/payments/transactions' ),
			'label' => __( 'View transactions', 'woocommerce-payments' ),
		];
	}

	/**
	 * The install or activate action for WooCommerce Subscriptions, as far as the user may take it.
	 *
	 * @param string|null $plugin_file The installed, inactive plugin's file, or null when it is not installed.
	 *
	 * @return array[]
	 */
	protected function get_install_links( ?string $plugin_file ): array {
		if ( null !== $plugin_file && self::SUBSCRIPTIONS_PLUGIN_FILE !== $plugin_file ) {
			return [
				[
					'url'   => '',
					'label' => sprintf(
						/* translators: %s: the folder WooCommerce Subscriptions is installed in. */
						__( 'WooCommerce Subscriptions is installed in the folder "%s". Rename the folder to "woocommerce-subscriptions" before activating it.', 'woocommerce-payments' ),
						dirname( $plugin_file )
					),
				],
				[
					'url'   => self::SUPPORT_URL,
					'label' => __( 'Contact WooPayments support', 'woocommerce-payments' ),
				],
			];
		}

		if ( null !== $plugin_file ) {
			if ( ! current_user_can( 'activate_plugin', $plugin_file ) ) {
				return [
					[
						'url'   => '',
						'label' => __( 'Ask a site administrator to activate it.', 'woocommerce-payments' ),
					],
				];
			}

			return [
				[
					'url'    => wp_nonce_url( admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $plugin_file ) ), 'activate-plugin_' . $plugin_file ),
					'label'  => __( 'Activate WooCommerce Subscriptions', 'woocommerce-payments' ),
					'button' => true,
				],
			];
		}

		if ( ! current_user_can( 'install_plugins' ) ) {
			return [
				[
					'url'   => '',
					'label' => __( 'Ask a site administrator to install it.', 'woocommerce-payments' ),
				],
			];
		}

		return [
			[
				'url'    => self::PRODUCT_URL,
				'label'  => __( 'Get WooCommerce Subscriptions', 'woocommerce-payments' ),
				'button' => true,
			],
			[
				'url'   => admin_url( 'admin.php?page=wc-admin&tab=my-subscriptions&path=/extensions' ),
				'label' => __( 'Install it from your WooCommerce.com subscriptions', 'woocommerce-payments' ),
			],
		];
	}

	/**
	 * Finds WooCommerce Subscriptions among the installed plugins, whatever its folder is called.
	 *
	 * @return string|null The plugin file relative to the plugins folder, or null when it is not installed.
	 */
	protected function get_subscriptions_plugin_file(): ?string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$copies = array_filter(
			array_keys( get_plugins() ),
			function ( $file ) {
				return 'woocommerce-subscriptions.php' === basename( $file );
			}
		);

		// Prefer the copy that is active, then the one in the standard folder.
		foreach ( $copies as $file ) {
			if ( $this->is_plugin_active( $file ) ) {
				return $file;
			}
		}
		if ( in_array( self::SUBSCRIPTIONS_PLUGIN_FILE, $copies, true ) ) {
			return self::SUBSCRIPTIONS_PLUGIN_FILE;
		}

		return empty( $copies ) ? null : reset( $copies );
	}

	/**
	 * Whether a plugin is active on this site or network-wide.
	 *
	 * @param string $plugin_file Plugin file relative to the plugins folder.
	 *
	 * @return bool
	 */
	protected function is_plugin_active( string $plugin_file ): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return is_plugin_active( $plugin_file );
	}

	/**
	 * Whether the current user hid a notice of this level and it should stay hidden.
	 *
	 * @param string $level The notice level.
	 *
	 * @return bool
	 */
	protected function is_hidden( string $level ): bool {
		$hidden = get_user_option( self::HIDDEN_USER_OPTION );
		if ( ! is_array( $hidden ) || ( $hidden['level'] ?? null ) !== $level ) {
			return false;
		}

		$until = (int) ( $hidden['until'] ?? 0 );
		return 0 === $until || time() < $until;
	}

	/**
	 * Whether the notice stays off this screen: plugin installs and updates run their own flows, and the page old
	 * subscription screens redirect to shows the subscriptions disabler's own notice.
	 *
	 * @return bool
	 */
	protected function is_excluded_screen(): bool {
		global $pagenow;

		// Set by WC_Payments_Subscriptions_Disabler::redirect_to_admin_overview().
		if ( ! empty( $_GET['wcpay_subscription_disabled'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return true;
		}

		return in_array( $pagenow, [ 'update.php', 'update-core.php', 'plugin-install.php' ], true );
	}

	/**
	 * Prints the notice.
	 *
	 * @param array $notice From get_notice().
	 *
	 * @return void
	 */
	protected function render( array $notice ) {
		$is_warning = self::LEVEL_WARNING === $notice['level'];
		$hide_url   = wp_nonce_url( add_query_arg( self::HIDE_QUERY_ARG, $notice['level'] ), self::NONCE_ACTION, self::NONCE_NAME );
		?>
		<div class="notice <?php echo esc_attr( $is_warning ? 'notice-warning' : 'notice-info' ); ?> wcpay-bundled-subscriptions-notice">
			<h2><?php echo esc_html( $notice['heading'] ); ?></h2>
			<p><?php echo esc_html( $notice['text'] ); ?></p>
			<?php if ( ! empty( $notice['links'] ) ) : ?>
				<p>
					<?php foreach ( $notice['links'] as $link ) : ?>
						<?php if ( '' === $link['url'] ) : ?>
							<?php echo esc_html( $link['label'] ); ?>
						<?php else : ?>
							<a href="<?php echo esc_url( $link['url'] ); ?>"<?php echo empty( $link['button'] ) ? '' : ' class="button button-primary"'; ?>><?php echo esc_html( $link['label'] ); ?></a>
						<?php endif; ?>
					<?php endforeach; ?>
				</p>
			<?php endif; ?>
			<?php if ( empty( $notice['persistent'] ) ) : ?>
				<p>
					<a href="<?php echo esc_url( $hide_url ); ?>">
						<?php echo esc_html( $is_warning ? __( 'Remind me in a week', 'woocommerce-payments' ) : __( 'Hide this message', 'woocommerce-payments' ) ); ?>
					</a>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Whether the current page is a subscription-related page.
	 *
	 * @deprecated The notice no longer depends on the screen. Kept for code that extends this class.
	 *
	 * @return bool
	 */
	protected function is_subscription_page() {
		$screen = $this->get_screen_id();

		if ( ! $screen ) {
			return false;
		}

		return false !== strpos( $screen, 'shop_subscription' )
			|| ( 'woocommerce_page_wc-settings' === $screen && isset( $_GET['tab'] ) && 'subscriptions' === sanitize_text_field( wp_unslash( $_GET['tab'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * The current screen ID.
	 *
	 * @deprecated The notice no longer depends on the screen. Kept for code that extends this class.
	 *
	 * @return string|false
	 */
	protected function get_screen_id() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen ? $screen->id : false;
	}

	/**
	 * The WooPayments version.
	 *
	 * @deprecated The notice no longer depends on the version. Kept for code that extends this class.
	 *
	 * @return string
	 */
	protected function get_wcpay_version() {
		return WC_Payments::get_file_version( WCPAY_PLUGIN_FILE );
	}

	/**
	 * Whether the built-in subscriptions or Stripe Billing option is on while WooCommerce Subscriptions is inactive.
	 *
	 * @deprecated The notice reads the stored observation instead. Kept for code that extends this class.
	 *
	 * @return bool
	 */
	protected function is_bundled_subscriptions_enabled() {
		$has_bundled_subs = WC_Payments_Features::is_wcpay_subscriptions_enabled() || WC_Payments_Features::is_stripe_billing_enabled();

		return $has_bundled_subs && ! class_exists( 'WC_Subscriptions' );
	}

	/**
	 * The observation service.
	 *
	 * @return BundledSubscriptionsStateService
	 */
	private function get_state_service(): BundledSubscriptionsStateService {
		if ( null === $this->state_service ) {
			$this->state_service = wcpay_get_container()->get( BundledSubscriptionsStateService::class );
		}

		return $this->state_service;
	}
}
