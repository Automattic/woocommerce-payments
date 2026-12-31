/**
 * Internal dependencies
 */
import InlineNotice from 'wcpay/components/inline-notice';
import {
	getLinkWooPayConflictMessage,
	getWooPayIncompatibilityMessage,
	renderClassicExternalLink,
} from '../express-checkout/express-checkout-data';

export const WooPayIncompatibilityNotice = () => (
	<InlineNotice status="warning" icon={ true } isDismissible={ false }>
		{ getWooPayIncompatibilityMessage( renderClassicExternalLink ) }
	</InlineNotice>
);

export const LinkWooPayConflictNotice = () => (
	<InlineNotice status="warning" isDismissible={ false }>
		{ getLinkWooPayConflictMessage() }
	</InlineNotice>
);
