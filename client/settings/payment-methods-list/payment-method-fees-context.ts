/**
 * External dependencies
 */
import { createContext } from 'react';
import type { ReactNode } from 'react';

/**
 * Internal dependencies
 */
import type { FeeStructure } from 'wcpay/types/fees';

export interface PaymentMethodFeesProps {
	fees: FeeStructure;
	methodLabel: string;
}

/**
 * Renders a payment method's fees in its row instead of the classic pill and hover tooltip.
 *
 * The payment settings screen provides one built with `@wordpress/ui`. The classic settings page
 * shares the row but must not load `@wordpress/ui`, so the row cannot import that component.
 */
const PaymentMethodFeesContext = createContext<
	( ( props: PaymentMethodFeesProps ) => ReactNode ) | null
>( null );

export default PaymentMethodFeesContext;
