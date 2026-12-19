/**
 * Internal dependencies
 */
import { getUPEConfig } from 'utils/checkout';
import { SavedTokenHandler } from './saved-token-handler';
import enqueueFraudScripts from 'fraud-scripts';
import { getDeferredIntentCreationUPEFields } from './payment-elements';
import { startPlaceOrderGuardOnCheckoutBlock } from './guard-place-order';
import { handleWooPayEmailInput } from '../woopay/email-input-iframe';
import { recordUserEvent } from 'tracks';
import { isPreviewing } from '../preview';
import { maybePersistAdminWoopayAppearance } from '../woopay/appearance/persist-admin';
import {
	api,
	enabledPaymentMethodsConfig,
	registerPaymentMethods,
	registerExpressMethodsAndFilters,
} from './register';

registerPaymentMethods( getDeferredIntentCreationUPEFields, SavedTokenHandler );
startPlaceOrderGuardOnCheckoutBlock( enabledPaymentMethodsConfig );

const addCheckoutTracking = () => {
	const placeOrderButton = document.getElementsByClassName(
		'wc-block-components-checkout-place-order-button'
	);
	if ( placeOrderButton.length ) {
		placeOrderButton[ 0 ].addEventListener( 'click', () => {
			const blocksCheckbox = document.getElementById(
				'radio-control-wc-payment-method-options-woocommerce_payments'
			);
			if ( ! blocksCheckbox?.checked ) {
				return;
			}

			recordUserEvent( 'checkout_place_order_button_click' );
		} );
	}
};

// Call handleWooPayEmailInput if woopay is enabled and this is the checkout page.
if ( getUPEConfig( 'isWooPayEnabled' ) ) {
	if (
		document.querySelector( '[data-block-name="woocommerce/checkout"]' ) &&
		getUPEConfig( 'isWooPayEmailInputEnabled' ) &&
		! isPreviewing()
	) {
		handleWooPayEmailInput( '#email', api, true );
	}
}

registerExpressMethodsAndFilters();

window.addEventListener( 'load', () => {
	enqueueFraudScripts( getUPEConfig( 'fraudServices' ) );
	addCheckoutTracking();
	maybePersistAdminWoopayAppearance();
} );
