/**
 * Internal dependencies
 */
import InlineNotice from 'wcpay/components/inline-notice';
import {
	getLinkWooPayConflictMessage,
	getWooPayIncompatibilityCopy,
	renderClassicExternalLink,
} from '../express-checkout/express-checkout-data';

export const WooPayIncompatibilityNotice = () => {
	const { message, learnMoreLink } = getWooPayIncompatibilityCopy(
		renderClassicExternalLink
	);

	return (
		<InlineNotice status="warning" icon={ true } isDismissible={ false }>
			{ message } { learnMoreLink }
		</InlineNotice>
	);
};

export const LinkWooPayConflictNotice = () => (
	<InlineNotice status="warning" isDismissible={ false }>
		{ getLinkWooPayConflictMessage() }
	</InlineNotice>
);
