/**
 * External dependencies
 */
import { createContext, type ComponentType } from 'react';

/**
 * Internal dependencies
 */
import type { PaymentMethodItemCheckboxProps } from './types';

/** The parts the payment settings screen replaces in the items. */
export interface PaymentMethodItemSettingsScreen {
	/**
	 * The screen's `@wordpress/ui` checkbox. The classic settings page also renders the items, and its
	 * bundle must not import `@wordpress/ui`, so the screen passes the checkbox in.
	 */
	// eslint-disable-next-line @typescript-eslint/naming-convention -- A component.
	Checkbox: ComponentType< PaymentMethodItemCheckboxProps >;
}

/**
 * Shows the items as the payment settings screen designs them: its own checkbox, square 40x40 icons,
 * an info icon by the fees, and no "(Required)" label or card brand logos on cards. `null`, the
 * default, shows the classic items.
 */
const PaymentMethodItemSettingsScreenContext =
	createContext< PaymentMethodItemSettingsScreen | null >( null );

export default PaymentMethodItemSettingsScreenContext;
