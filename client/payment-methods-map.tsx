/**
 * External dependencies
 */
import React from 'react';
import { __ } from '@wordpress/i18n';
import clsx from 'clsx';

/**
 * Internal dependencies
 */

import { JCBIcon, JCBSquareIcon } from 'wcpay/payment-methods-icons';
import { getSquarePaymentMethodIconAsset } from './payment-methods-square-icons';

import type { PaymentMethodMapEntry } from './types/payment-methods';

if ( typeof wooPaymentsPaymentMethodDefinitions === 'undefined' ) {
	throw new Error( 'wooPaymentsPaymentMethodDefinitions is undefined' );
}

const PaymentMethodInformationObject: Record< string, PaymentMethodMapEntry > =
	Object.keys( wooPaymentsPaymentMethodDefinitions ).reduce(
		( acc: Record< string, PaymentMethodMapEntry >, key: string ) => {
			const definition = wooPaymentsPaymentMethodDefinitions[ key ];
			const squareAsset = getSquarePaymentMethodIconAsset(
				key,
				definition.settings_icon_url
			);
			acc[ key ] = {
				...definition,
				icon: ( { className }: { className?: string } ) => (
					<img
						src={ definition.settings_icon_url }
						alt={ definition.label }
						className={ clsx( 'payment-method__icon', className ) }
					/>
				),
				...( squareAsset && {
					squareIcon: ( { className }: { className?: string } ) => (
						<img
							src={ squareAsset }
							alt={ definition.label }
							className={ clsx(
								'payment-method__icon',
								className
							) }
						/>
					),
				} ),
			};
			return acc;
		},
		{
			jcb: {
				id: 'jcb',
				label: __( 'JCB', 'woocommerce-payments' ),
				description: __(
					'Let your customers pay with JCB, the only international payment brand based in Japan.',
					'woocommerce-payments'
				),
				icon: JCBIcon,
				squareIcon: JCBSquareIcon,
				currencies: [ 'JPY' ],
				stripe_key: 'jcb_payments',
				allows_manual_capture: false,
				allows_pay_later: false,
				accepts_only_domestic_payment: false,
				settings_icon_url: '',
			},
		}
	);

export default PaymentMethodInformationObject;
