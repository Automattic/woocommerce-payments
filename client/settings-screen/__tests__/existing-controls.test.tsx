/**
 * External dependencies
 */
import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { polyfillPointerEvent } from 'jest-utils/pointer-event';
import { ButtonPreview, PaymentMethods } from '../existing-controls';

const createMockState = () => ( {
	availableIds: [ 'card', 'bancontact' ] as string[],
	enabledIds: [ 'card' ] as string[],
	statuses: {
		card_payments: { status: 'active', requirements: [] },
		bancontact_payments: { status: 'active', requirements: [] },
	} as Record< string, { status: string; requirements: string[] } >,
	isManualCapture: false,
	isWooPayEnabled: false,
	pmPromotions: [] as Record< string, unknown >[],
} );

let mockState = createMockState();
const mockSelectMethod = jest.fn();
const mockUnselectMethod = jest.fn();

jest.mock( 'wcpay/data/settings', () => ( {
	useGetAvailablePaymentMethodIds: () => mockState.availableIds,
	useEnabledPaymentMethodIds: () => [ mockState.enabledIds, jest.fn() ],
	useGetPaymentMethodStatuses: () => mockState.statuses,
	useGetDuplicatedPaymentMethodIds: () => ( {} ),
	useManualCapture: () => [ mockState.isManualCapture ],
	useSelectedPaymentMethod: () => [ null, mockSelectMethod ],
	useUnselectedPaymentMethod: () => [ null, mockUnselectMethod ],
	useSettings: () => ( { isLoading: false, isSaving: false } ),
	useWooPayEnabledSettings: () => [ mockState.isWooPayEnabled, jest.fn() ],
	useWooPayShowIncompatibilityNotice: () => false,
	usePaymentRequestEnabledSettings: () => [ false, jest.fn() ],
	useAmazonPayEnabledSettings: () => [ false, jest.fn() ],
} ) );

jest.mock( 'wcpay/data/pm-promotions', () => ( {
	usePmPromotions: () => ( { pmPromotions: mockState.pmPromotions } ),
} ) );
jest.mock(
	'../../settings/express-checkout-settings/payment-request-button-preview',
	() => () => <div>Express checkout buttons</div>
);
jest.mock( 'utils/express-checkout', () => ( {
	getExpressCheckoutConfig: () => ( {} ),
} ) );
jest.mock( '../settings-registry', () => ( {
	createSettingsRegistry: ( parent: unknown ) => parent,
	getCurrentEntityName: () => 'woopayments',
} ) );
jest.mock( '@stripe/stripe-js', () => ( {
	loadStripe: () => Promise.resolve( null ),
} ) );

const globals = global as Record< string, unknown >;
const originalWcpaySettings = globals.wcpaySettings;

describe( 'PaymentMethods', () => {
	polyfillPointerEvent();

	beforeEach( () => {
		mockState = createMockState();
		jest.clearAllMocks();

		globals.wcpaySettings = {
			adminUrl: 'https://example.test/wp-admin/',
			isSettingsScreenEnabled: true,
			isMultiCurrencyEnabled: true,
			storeCurrency: 'USD',
			zeroDecimalCurrencies: [],
			connect: { country: 'US' },
			currencyData: {
				US: {
					code: 'USD',
					symbol: '$',
					symbolPosition: 'left',
					thousandSeparator: ',',
					decimalSeparator: '.',
					precision: 2,
				},
			},
			accountEmail: 'merchant@example.test',
			dismissedDuplicateNotices: {},
			featureFlags: { woopay: true, amazonPay: true },
			accountFees: {
				card: {
					base: {
						percentage_rate: 0.029,
						fixed_rate: 30,
						currency: 'USD',
					},
					discount: [],
					additional: {
						percentage_rate: 0,
						fixed_rate: 0,
						currency: 'USD',
					},
					fx: { percentage_rate: 0, fixed_rate: 0, currency: 'USD' },
				},
			},
		};
	} );

	afterEach( () => {
		globals.wcpaySettings = originalWcpaySettings;
	} );

	it( 'names the tab list and toggles the Buy now, pay later tab by availability', () => {
		const { rerender } = render( <PaymentMethods /> );

		expect(
			screen.getByRole( 'tablist', { name: 'Payment methods' } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'tab', { name: 'Buy now, pay later' } )
		).not.toBeInTheDocument();

		mockState.availableIds = [ 'card', 'affirm' ];
		mockState.statuses.affirm_payments = {
			status: 'active',
			requirements: [],
		};
		rerender( <PaymentMethods /> );

		expect(
			screen.getByRole( 'tab', { name: 'Buy now, pay later' } )
		).toBeInTheDocument();
	} );

	it( 'keeps the enabled card method locked and toggles other payment methods', () => {
		render( <PaymentMethods /> );

		const card = screen.getByRole( 'checkbox', {
			name: 'Credit / Debit Cards',
		} );
		expect( card ).toBeChecked();
		expect( card ).toHaveAttribute( 'aria-disabled', 'true' );
		userEvent.click( card );
		expect( mockUnselectMethod ).not.toHaveBeenCalled();

		userEvent.click(
			screen.getByRole( 'checkbox', { name: 'Bancontact' } )
		);
		expect( mockSelectMethod ).toHaveBeenCalledWith( 'bancontact' );
	} );

	it( 'opens the activation confirmation modal for unrequested methods with requirements', () => {
		mockState.statuses.bancontact_payments = {
			status: 'unrequested',
			requirements: [ 'company.tax_id' ],
		};

		render( <PaymentMethods /> );

		userEvent.click(
			screen.getByRole( 'checkbox', { name: 'Bancontact' } )
		);
		expect(
			screen.getByText( 'One more step to enable Bancontact' )
		).toBeInTheDocument();
		expect( mockSelectMethod ).not.toHaveBeenCalled();

		userEvent.click( screen.getByRole( 'button', { name: 'Continue' } ) );
		expect( mockSelectMethod ).toHaveBeenCalledWith( 'bancontact' );
	} );

	it( 'displays availability notices, promotional badges, and fee details popover', () => {
		mockState.availableIds = [ 'card', 'bancontact', 'ideal' ];
		mockState.statuses.ideal_payments = {
			status: 'inactive',
			requirements: [],
		};
		mockState.pmPromotions = [
			{
				payment_method: 'bancontact',
				type: 'badge',
				title: 'Promo offer',
				description: 'Zero fees for 30 days.',
				badge_type: 'primary',
			},
		];

		render( <PaymentMethods /> );

		expect(
			screen.getByRole( 'checkbox', { name: 'iDEAL | Wero' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
		expect(
			screen.getByText( 'More information needed' )
		).toBeInTheDocument();
		expect( screen.getByText( 'Promo offer' ) ).toBeInTheDocument();

		userEvent.click(
			screen.getByRole( 'button', {
				name: 'Fee details for Credit / Debit Cards',
			} )
		);
		expect(
			screen.getByRole( 'dialog', {
				name: 'Fee details for Credit / Debit Cards',
			} )
		).toHaveTextContent( /2\.9% \+ \$0\.30/ );
	} );

	it( 'announces the manual capture notice in Notice.List when manual capture turns on', async () => {
		const { rerender } = render( <PaymentMethods /> );

		mockState.isManualCapture = true;
		rerender( <PaymentMethods /> );

		await waitFor( () => {
			expect( screen.getByRole( 'status' ) ).toHaveTextContent(
				"Manual capture is enabled, so any payment methods that don't support it have been automatically disabled."
			);
		} );
	} );

	it( 'renders Express checkouts rows with WPDS ButtonLinks and conflict notices', () => {
		mockState.availableIds = [ 'card', 'link', 'amazon_pay' ];
		mockState.isWooPayEnabled = true;
		mockState.statuses.amazon_pay_payments = {
			status: 'active',
			requirements: [],
		};

		render( <PaymentMethods /> );

		userEvent.click(
			screen.getByRole( 'tab', { name: 'Express checkouts' } )
		);

		const customizeLinks = screen.getAllByRole( 'link', {
			name: 'Customize',
		} );
		expect(
			customizeLinks.map( ( el ) => el.getAttribute( 'href' ) )
		).toEqual( [
			'admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments%2Fwoopay',
			'admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments%2Fapple-pay-google-pay',
			'admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments%2Famazon-pay',
		] );
		expect(
			screen.getByRole( 'link', {
				name: 'Read more (opens in a new tab)',
			} )
		).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/payment-methods/link-by-stripe/'
		);
		expect(
			screen.getByRole( 'checkbox', { name: 'Link' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
		expect(
			screen.getByText( 'To enable Link, you must first disable WooPay.' )
		).toBeInTheDocument();
	} );
} );

describe( 'ButtonPreview', () => {
	it( 'labels the preview', () => {
		render( <ButtonPreview /> );

		expect(
			screen.getByRole( 'group', { name: 'Preview' } )
		).toHaveTextContent( 'Express checkout buttons' );
	} );
} );
