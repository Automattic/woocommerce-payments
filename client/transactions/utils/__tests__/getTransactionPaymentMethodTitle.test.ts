/**
 * Internal dependencies
 */
import { getTransactionPaymentMethodTitle } from '../getTransactionPaymentMethodTitle';
describe( 'getTransactionPaymentMethodTitle', () => {
	// Title is the only field this lookup reads from the payment method configuration.
	const mockConfig = {
		custom_method: {
			title: 'Custom Payment Method',
		},
		visa: {
			title: 'Custom Visa Title',
		},
	} as unknown as Parameters< typeof getTransactionPaymentMethodTitle >[ 1 ];

	let incomingConfig: PropertyDescriptor | undefined;

	beforeEach( () => {
		incomingConfig = Object.getOwnPropertyDescriptor(
			window,
			'wooPaymentsPaymentMethodsConfig'
		);
		delete window.wooPaymentsPaymentMethodsConfig;
	} );

	afterEach( () => {
		if ( incomingConfig ) {
			Object.defineProperty(
				window,
				'wooPaymentsPaymentMethodsConfig',
				incomingConfig
			);
		} else {
			delete window.wooPaymentsPaymentMethodsConfig;
		}
	} );

	it( 'should return title from provided config when available', () => {
		expect(
			getTransactionPaymentMethodTitle( 'custom_method', mockConfig )
		).toBe( 'Custom Payment Method' );
	} );

	it( 'should return title from global config when available', () => {
		window.wooPaymentsPaymentMethodsConfig = mockConfig;
		expect( getTransactionPaymentMethodTitle( 'custom_method' ) ).toBe(
			'Custom Payment Method'
		);
	} );

	it( 'should fallback to TRANSACTION_PAYMENT_METHOD_TITLES when method not in config', () => {
		expect( getTransactionPaymentMethodTitle( 'visa', {} ) ).toBe( 'Visa' );
	} );

	it( 'should return the EFTPOS title', () => {
		expect( getTransactionPaymentMethodTitle( 'eftpos_au', {} ) ).toBe(
			'eftpos'
		);
	} );

	it( 'should prefer config title over TRANSACTION_PAYMENT_METHOD_TITLES', () => {
		expect( getTransactionPaymentMethodTitle( 'visa', mockConfig ) ).toBe(
			'Custom Visa Title'
		);
	} );

	it( 'should fallback to payment method ID when no title is found', () => {
		expect( getTransactionPaymentMethodTitle( 'unknown_method', {} ) ).toBe(
			'unknown_method'
		);
	} );

	it( 'should handle undefined config gracefully', () => {
		expect( getTransactionPaymentMethodTitle( 'visa', undefined ) ).toBe(
			'Visa'
		);
	} );
} );
