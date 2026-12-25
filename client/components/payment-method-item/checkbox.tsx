/**
 * External dependencies
 */
import React, { useContext } from 'react';
import { CheckboxControl } from '@wordpress/components';

/**
 * Internal dependencies
 */
import type { PaymentMethodItemCheckboxProps } from './types';
import PaymentMethodItemSettingsScreenContext from './settings-screen-context';

const PaymentMethodItemCheckbox: React.FC< PaymentMethodItemCheckboxProps > = (
	props
) => {
	const settingsScreen = useContext( PaymentMethodItemSettingsScreenContext );
	const {
		label,
		checked,
		disabled,
		onChange,
		'data-testid': dataTestId,
	} = props;
	return (
		<div className="payment-method-item__checkbox">
			{ settingsScreen ? (
				<settingsScreen.Checkbox { ...props } />
			) : (
				<CheckboxControl
					label={ label }
					checked={ checked }
					disabled={ disabled }
					onChange={ onChange }
					data-testid={ dataTestId }
					__nextHasNoMarginBottom
				/>
			) }
		</div>
	);
};

PaymentMethodItemCheckbox.displayName = 'PaymentMethodItemCheckbox';

export default PaymentMethodItemCheckbox;
