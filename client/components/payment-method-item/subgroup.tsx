/**
 * External dependencies
 */
import clsx from 'clsx';
import React, { useContext } from 'react';

/**
 * Internal dependencies
 */
import PaymentMethodItemSettingsScreenContext from './settings-screen-context';
import type { PaymentMethodItemSubgroupProps } from './types';

const PaymentMethodItemSubgroup: React.FC<
	PaymentMethodItemSubgroupProps
> = ( { Icon, SquareIcon, label, children, className } ) => {
	const isSettingsScreen =
		useContext( PaymentMethodItemSettingsScreenContext ) !== null;
	const useSquareIcon = isSettingsScreen && Boolean( SquareIcon );

	return (
		<div className={ clsx( 'payment-method-item__subgroup', className ) }>
			{ ( useSquareIcon || Icon ) && (
				<div className="payment-method-item__icon">
					{ useSquareIcon && SquareIcon ? (
						<SquareIcon />
					) : (
						Icon && <Icon />
					) }
				</div>
			) }
			<div className="payment-method-item__label payment-method-item__label--mobile">
				{ label }
			</div>
			<div className="payment-method-item__label-container">
				<div className="payment-method-item__label payment-method-item__label--desktop">
					{ label }
				</div>
				{ children && (
					<div className="payment-method-item__description">
						{ children }
					</div>
				) }
			</div>
		</div>
	);
};

PaymentMethodItemSubgroup.displayName = 'PaymentMethodItemSubgroup';

export default PaymentMethodItemSubgroup;
