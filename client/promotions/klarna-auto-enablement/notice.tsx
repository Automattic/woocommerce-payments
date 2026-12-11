/**
 * External dependencies
 */
import React from 'react';
import { __ } from '@wordpress/i18n';
import { Button, Icon } from '@wordpress/components';
import { closeSmall, info } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import './notice.scss';

interface KlarnaAutoEnablementNoticeLayoutProps {
	/**
	 * Bold first line, if any.
	 */
	title?: string;
	/**
	 * Buttons below the text.
	 */
	actions?: React.ReactNode;
	/**
	 * Called by the close button.
	 */
	onDismiss: () => void;
}

/**
 * Info notice telling merchants that Klarna was turned on automatically: a tinted box with an info icon, text, optional actions and a close button.
 */
const KlarnaAutoEnablementNoticeLayout: React.FC<
	React.PropsWithChildren< KlarnaAutoEnablementNoticeLayoutProps >
> = ( { title, actions, onDismiss, children } ) => (
	<div className="wcpay-klarna-auto-enablement-notice">
		<Icon
			icon={ info }
			size={ 24 }
			className="wcpay-klarna-auto-enablement-notice__icon"
		/>
		<div className="wcpay-klarna-auto-enablement-notice__content">
			{ title && (
				<p className="wcpay-klarna-auto-enablement-notice__title">
					{ title }
				</p>
			) }
			<p className="wcpay-klarna-auto-enablement-notice__text">
				{ children }
			</p>
			{ actions && (
				<div className="wcpay-klarna-auto-enablement-notice__actions">
					{ actions }
				</div>
			) }
		</div>
		<Button
			className="wcpay-klarna-auto-enablement-notice__dismiss"
			icon={ closeSmall }
			label={ __( 'Dismiss this notice', 'woocommerce-payments' ) }
			onClick={ onDismiss }
			showTooltip={ false }
			size="small"
		/>
	</div>
);

export default KlarnaAutoEnablementNoticeLayout;
