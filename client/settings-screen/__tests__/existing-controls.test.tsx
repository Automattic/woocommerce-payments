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
import { saveOption } from 'wcpay/data/settings/actions';
import { ButtonPreview, PaymentMethods } from '../existing-controls';

let mockAvailableIds: string[] = [ 'card', 'bancontact' ];
let mockEnabledIds: string[] = [ 'card' ];
let mockStatuses: Record< string, { status: string; requirements: string[] } > =
	{};
let mockDuplicates: Record< string, string[] > = {};
let mockIsManualCapture = false;
let mockIsLoading = false;
let mockIsWooPayEnabled = false;
let mockWooPayIncompat = false;
let mockIsPaymentRequestEnabled = false;
let mockIsAmazonPayEnabled = false;
let mockPmPromotions: Record< string, unknown >[] = [];

const mockSelectMethod = jest.fn();
const mockUnselectMethod = jest.fn();
const mockUpdateEnabledIds = jest.fn();
const mockUpdateWooPay = jest.fn();
const mockUpdatePaymentRequest = jest.fn();
const mockUpdateAmazonPay = jest.fn();

jest.mock( 'wcpay/data/settings', () => ( {
	useGetAvailablePaymentMethodIds: () => mockAvailableIds,
	useEnabledPaymentMethodIds: () => [ mockEnabledIds, mockUpdateEnabledIds ],
	useGetPaymentMethodStatuses: () => mockStatuses,
	useGetDuplicatedPaymentMethodIds: () => mockDuplicates,
	useManualCapture: () => [ mockIsManualCapture ],
	useSelectedPaymentMethod: () => [ null, mockSelectMethod ],
	useUnselectedPaymentMethod: () => [ null, mockUnselectMethod ],
	useSettings: () => ( { isLoading: mockIsLoading, isSaving: false } ),
	useWooPayEnabledSettings: () => [ mockIsWooPayEnabled, mockUpdateWooPay ],
	useWooPayShowIncompatibilityNotice: () => mockWooPayIncompat,
	usePaymentRequestEnabledSettings: () => [
		mockIsPaymentRequestEnabled,
		mockUpdatePaymentRequest,
	],
	useAmazonPayEnabledSettings: () => [
		mockIsAmazonPayEnabled,
		mockUpdateAmazonPay,
	],
} ) );

jest.mock( 'wcpay/data/settings/actions', () => ( {
	saveOption: jest.fn(),
} ) );

jest.mock( 'wcpay/data/pm-promotions', () => ( {
	usePmPromotions: () => ( { pmPromotions: mockPmPromotions } ),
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
		mockAvailableIds = [ 'card', 'bancontact' ];
		mockEnabledIds = [ 'card' ];
		mockStatuses = {
			card_payments: { status: 'active', requirements: [] },
			bancontact_payments: { status: 'active', requirements: [] },
		};
		mockDuplicates = {};
		mockIsManualCapture = false;
		mockIsLoading = false;
		mockIsWooPayEnabled = false;
		mockWooPayIncompat = false;
		mockIsPaymentRequestEnabled = false;
		mockIsAmazonPayEnabled = false;
		mockPmPromotions = [];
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
					fx: {
						percentage_rate: 0,
						fixed_rate: 0,
						currency: 'USD',
					},
				},
			},
		};
	} );

	afterEach( () => {
		globals.wcpaySettings = originalWcpaySettings;
	} );

	it( 'names the tab list and hides Buy now, pay later when unavailable', () => {
		render( <PaymentMethods /> );

		expect(
			screen.getByRole( 'tablist', { name: 'Payment methods' } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'tab', { name: 'Buy now, pay later' } )
		).not.toBeInTheDocument();
		expect( screen.getAllByRole( 'tab' ) ).toHaveLength( 2 );
	} );

	it( 'shows the Buy now, pay later tab when a BNPL method is available', () => {
		mockAvailableIds = [ 'card', 'affirm' ];
		mockStatuses.affirm_payments = { status: 'active', requirements: [] };

		render( <PaymentMethods /> );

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

		const bancontact = screen.getByRole( 'checkbox', {
			name: 'Bancontact',
		} );
		expect( bancontact ).not.toBeChecked();
		userEvent.click( bancontact );
		expect( mockSelectMethod ).toHaveBeenCalledWith( 'bancontact' );
	} );

	it( 'opens the activation confirmation modal for unrequested methods with requirements', () => {
		mockStatuses.bancontact_payments = {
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

	it( 'disables unavailable methods and displays their status badge and notice', () => {
		mockStatuses.bancontact_payments = {
			status: 'inactive',
			requirements: [],
		};

		render( <PaymentMethods /> );

		expect(
			screen.getByRole( 'checkbox', { name: 'Bancontact' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
		expect(
			screen.getByText( 'More information needed' )
		).toBeInTheDocument();
		expect(
			screen.getByText(
				/More information is needed to finish setting up this payment method/
			)
		).toBeInTheDocument();
	} );

	it( 'renders promotional badges and fee details popover', () => {
		mockPmPromotions = [
			{
				payment_method: 'bancontact',
				type: 'badge',
				title: 'Promo offer',
				description: 'Zero fees for 30 days.',
				badge_type: 'primary',
			},
		];

		render( <PaymentMethods /> );

		expect( screen.getByText( 'Promo offer' ) ).toBeInTheDocument();
		const feeButton = screen.getByRole( 'button', {
			name: 'Fee details for Credit / Debit Cards',
		} );
		userEvent.click( feeButton );
		expect(
			screen.getByRole( 'dialog', {
				name: 'Fee details for Credit / Debit Cards',
			} )
		).toHaveTextContent( /2\.9% \+ \$0\.30/ );
	} );

	it( 'shows and dismisses duplicate payment method notices', () => {
		mockDuplicates = { bancontact: [ 'other_gateway' ] };

		render( <PaymentMethods /> );

		expect(
			screen.getByText(
				/This payment method is enabled by other extensions/
			)
		).toBeInTheDocument();

		userEvent.click( screen.getByRole( 'button', { name: 'Dismiss' } ) );

		expect( saveOption ).toHaveBeenCalledWith(
			'wcpay_duplicate_payment_method_notices_dismissed',
			{ bancontact: [ 'other_gateway' ] }
		);
		expect(
			screen.queryByText(
				/This payment method is enabled by other extensions/
			)
		).not.toBeInTheDocument();
	} );

	it( 'announces the manual capture notice in Notice.List when manual capture turns on', async () => {
		const { rerender } = render( <PaymentMethods /> );

		mockIsManualCapture = true;
		rerender( <PaymentMethods /> );

		await waitFor( () => {
			expect( screen.getByRole( 'status' ) ).toHaveTextContent(
				"Manual capture is enabled, so any payment methods that don't support it have been automatically disabled."
			);
		} );
	} );

	it( 'shows loading skeletons while settings are loading', () => {
		mockIsLoading = true;
		render( <PaymentMethods /> );

		expect(
			screen.getByLabelText( 'Loading payment methods' )
		).toBeInTheDocument();
	} );

	it( 'renders Express checkouts rows with WPDS ButtonLinks and conflict notices', () => {
		mockAvailableIds = [ 'card', 'link', 'amazon_pay' ];
		mockIsWooPayEnabled = true;
		mockStatuses.amazon_pay_payments = {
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
		expect( customizeLinks ).toHaveLength( 3 );
		expect( customizeLinks[ 0 ] ).toHaveAttribute(
			'href',
			'admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments%2Fwoopay'
		);
		expect( customizeLinks[ 1 ] ).toHaveAttribute(
			'href',
			'admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments%2Fapple-pay-google-pay'
		);
		expect( customizeLinks[ 2 ] ).toHaveAttribute(
			'href',
			'admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments%2Famazon-pay'
		);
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
