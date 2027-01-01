<?php
/**
 * GenericServiceProvider class.
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\DependencyManagement\ServiceProvider;

use WC_Payment_Gateway_WCPay;
use WC_Payments_Account;
use WC_Payments_Action_Scheduler_Service;
use WCPay\Core\Mode;
use WCPay\Internal\DependencyManagement\AbstractServiceProvider;
use WCPay\Internal\Logger;
use WCPay\Internal\LoggerContext;
use WCPay\Internal\Proxy\HooksProxy;
use WCPay\Internal\Proxy\LegacyProxy;
use WCPay\Internal\Service\AdminRedirectService;
use WCPay\Internal\Service\DisputeReadinessService;
use WCPay\Internal\Service\KlarnaAutoEnablementService;
use WCPay\Internal\Service\Level3Service;
use WCPay\Internal\Service\OrderService;
use WCPay\Internal\Service\PaymentMethodCapabilityRequestService;
use WCPay\Internal\Service\SessionService;
use WCPay\Internal\Service\SettingsScreenService;
use WCPay\Internal\Service\StripeBillingOrderPaymentGuardService;
use WCPay\Internal\Service\SubscriptionProductGuardService;
use WCPay\Internal\Service\TracksRuntimeService;
use WCPay\Internal\PluginManagement\PluginsScreen;
use WCPay\Internal\PluginManagement\TranslationsLoader;

/**
 * WCPay payments generic service provider.
 */
class GenericServiceProvider extends AbstractServiceProvider {
	/**
	 * Contains all provided classes/aliases.
	 *
	 * @var string[]
	 */
	protected $provides = [
		Logger::class,
		LoggerContext::class,
		OrderService::class,
		Level3Service::class,
		DisputeReadinessService::class,
		PaymentMethodCapabilityRequestService::class,
		AdminRedirectService::class,
		SessionService::class,
		TranslationsLoader::class,
		PluginsScreen::class,
		KlarnaAutoEnablementService::class,
		SettingsScreenService::class,
		StripeBillingOrderPaymentGuardService::class,
		SubscriptionProductGuardService::class,
		TracksRuntimeService::class,
	];

	/**
	 * Registers all provided classes.
	 */
	public function register(): void {

		$container = $this->getContainer();

		$container->add( 'wc_get_logger', 'wc_get_logger' );
		$container->addShared( Logger::class )
			->addArgument( 'wc_get_logger' )
			->addArgument( Mode::class );

		$container->addShared( LoggerContext::class );

		$container->addShared( SettingsScreenService::class );

		$container->addShared( PluginsScreen::class );

		$container->addShared( TracksRuntimeService::class )
			->addArgument( HooksProxy::class );

		$container->addShared( OrderService::class )
			->addArgument( LegacyProxy::class )
			->addArgument( HooksProxy::class );

		$container->addShared( Level3Service::class )
			->addArgument( OrderService::class )
			->addArgument( WC_Payments_Account::class )
			->addArgument( LegacyProxy::class );

		$container->addShared( DisputeReadinessService::class )
			->addArgument( WC_Payments_Account::class );

		$container->addShared( PaymentMethodCapabilityRequestService::class )
			->addArgument( WC_Payment_Gateway_WCPay::class )
			->addArgument( WC_Payments_Account::class )
			->addArgument( WC_Payments_Action_Scheduler_Service::class )
			->addArgument( Logger::class );

		$container->addShared( AdminRedirectService::class )
			->addArgument( LegacyProxy::class )
			->addArgument( HooksProxy::class );

		$container->addShared( SessionService::class )
			->addArgument( LegacyProxy::class );

		$container->addShared( TranslationsLoader::class )
			->addArgument( Logger::class )
			->addArgument( HooksProxy::class );

		$container->addShared( KlarnaAutoEnablementService::class )
			->addArgument( PaymentMethodCapabilityRequestService::class )
			->addArgument( WC_Payment_Gateway_WCPay::class )
			->addArgument( WC_Payments_Account::class )
			->addArgument( Mode::class )
			->addArgument( LegacyProxy::class )
			->addArgument( Logger::class );

		$container->addShared( StripeBillingOrderPaymentGuardService::class )
			->addArgument( LegacyProxy::class );

		$container->addShared( SubscriptionProductGuardService::class )
			->addArgument( LegacyProxy::class );
	}
}
