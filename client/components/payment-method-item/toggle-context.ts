/**
 * External dependencies
 */
import { createContext } from 'react';

/**
 * Shows the items as the payment settings screen designs them: a toggle instead of a checkbox,
 * square 40x40 icons, and no "(Required)" label or card brand logos on cards.
 */
const PaymentMethodItemToggleContext = createContext( false );

export default PaymentMethodItemToggleContext;
