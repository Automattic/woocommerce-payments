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

// Injected by the modernised settings screen so classic settings avoids bundling `@wordpress/ui`.
const PaymentMethodFeesContext = createContext<
	( ( props: PaymentMethodFeesProps ) => ReactNode ) | null
>( null );

export default PaymentMethodFeesContext;
