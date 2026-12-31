/**
 * External dependencies
 */
import React from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { overrideProperty } from 'jest-utils/browser-state';
import { dismissKlarnaAutoEnablementNotices } from 'promotions/klarna-auto-enablement/hooks';
import { saveOption } from 'wcpay/data/settings/actions';
import { ButtonPreview, PaymentMethods } from '../existing-controls';

const createMockState = () => ( {
	availableIds: [ 'card', 'bancontact' ] as string[],
	enabledIds: [ 'card' ] as string[],
	statuses: {
		card_payments: { status: 'active', requirements: [] },
		bancontact_payments: { status: 'active', requirements: [] },
	} as Record< string, { status: string; requirements: string[] } >,
	duplicates: {} as Record< string, string[] >,
	isManualCapture: false,
	isWooPayEnabled: false,
	pmPromotions: [] as Record< string, unknown >[],
	klarnaAutoEnablementNotice: null as { pluginVersion: string } | null,
} );

let mockState = createMockState();
const mockSelectMethod = jest.fn();
const mockUnselectMethod = jest.fn();
const mockSetOnChange = jest.fn();
const mockDismissKlarnaNotice = jest.fn();

jest.mock( 'wcpay/data/settings', () => ( {
	useGetAvailablePaymentMethodIds: () => mockState.availableIds,
	useEnabledPaymentMethodIds: () => [ mockState.enabledIds, jest.fn() ],
	useGetPaymentMethodStatuses: () => mockState.statuses,
	useGetDuplicatedPaymentMethodIds: () => mockState.duplicates,
	useManualCapture: () => [ mockState.isManualCapture ],
	useSelectedPaymentMethod: () => [ null, mockSelectMethod ],
	useUnselectedPaymentMethod: () => [ null, mockUnselectMethod ],
	useSettings: () => ( { isLoading: false, isSaving: false } ),
	useWooPayEnabledSettings: () => [ mockState.isWooPayEnabled, jest.fn() ],
	useWooPayShowIncompatibilityNotice: () => false,
	usePaymentRequestEnabledSettings: () => [ false, jest.fn() ],
	useAmazonPayEnabledSettings: () => [ false, jest.fn() ],
} ) );

jest.mock( 'wcpay/data/settings/actions', () => ( {
	saveOption: jest.fn(),
} ) );

jest.mock( 'wcpay/data/pm-promotions', () => ( {
	usePmPromotions: () => ( { pmPromotions: mockState.pmPromotions } ),
} ) );

jest.mock( 'promotions/klarna-auto-enablement/hooks', () => {
	const actual = jest.requireActual(
		'promotions/klarna-auto-enablement/hooks'
	);
	return {
		...actual,
		dismissKlarnaAutoEnablementNotices: jest.fn(),
		useKlarnaAutoEnablementNotice: () => ( {
			notice: mockState.klarnaAutoEnablementNotice,
			dismiss: mockDismissKlarnaNotice,
		} ),
	};
} );

jest.mock(
	'wcpay/settings/express-checkout-settings/express-checkout-buttons-preview',
	() => () => <div>Express checkout buttons</div>
);

jest.mock( '../settings-registry', () => ( {
	createSettingsRegistry: ( parent: Record< string, unknown > ) => ( {
		...parent,
		setOnChange: mockSetOnChange,
	} ),
	getCurrentEntityName: () => 'woopayments',
} ) );

const globals = global as Record< string, unknown >;
const originalWcpaySettings = globals.wcpaySettings;
const originalConfig = globals.wcpaySettingsScreenConfig;

describe( 'PaymentMethods', () => {
	let restorePointerEvent: ( () => void ) | undefined;

	beforeAll( () => {
		if ( ! ( 'PointerEvent' in window ) ) {
			restorePointerEvent = overrideProperty(
				window,
				'PointerEvent',
				MouseEvent as typeof PointerEvent
			);
		}
	} );

	afterAll( () => {
		restorePointerEvent?.();
	} );

	beforeEach( () => {
		mockState = createMockState();
		jest.clearAllMocks();

		globals.wcpaySettings = {
			adminUrl: 'https://example.test/wp-admin/',
			isSettingsScreenEnabled: true,
			paymentMethodSettingsUrls: {
				woopay: 'admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments%2Fwoopay',
				payment_request:
					'admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments%2Fapple-pay-google-pay',
				amazon_pay:
					'admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments%2Famazon-pay',
			},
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
		globals.wcpaySettingsScreenConfig = {
			kind: 'woo_settings_payments',
			recordId: 'woopayments',
		};
	} );

	afterEach( () => {
		globals.wcpaySettings = originalWcpaySettings;
		globals.wcpaySettingsScreenConfig = originalConfig;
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

	it( 'wires onChange into the settings registry and cleans it up on unmount', () => {
		const onChange = jest.fn();
		const { unmount } = render( <PaymentMethods onChange={ onChange } /> );

		expect( mockSetOnChange ).toHaveBeenCalledWith( onChange );
		unmount();
		expect( mockSetOnChange ).toHaveBeenLastCalledWith( undefined );
	} );

	it( 'keeps the enabled card method locked, toggles other methods, and dismisses Klarna auto-enablement notices on uncheck', async () => {
		mockState.availableIds = [ 'card', 'bancontact', 'klarna' ];
		mockState.enabledIds = [ 'card', 'klarna' ];
		mockState.statuses.klarna_payments = {
			status: 'active',
			requirements: [],
		};

		render( <PaymentMethods /> );

		const card = screen.getByRole( 'switch', {
			name: 'Credit / Debit Cards',
		} );
		expect( card ).toBeChecked();
		expect( card ).toHaveAttribute( 'aria-disabled', 'true' );
		await userEvent.click( card );
		expect( mockUnselectMethod ).not.toHaveBeenCalled();

		await userEvent.click(
			screen.getByRole( 'switch', { name: 'Bancontact' } )
		);
		expect( mockSelectMethod ).toHaveBeenCalledWith( 'bancontact' );

		await userEvent.click(
			screen.getByRole( 'tab', { name: 'Buy now, pay later' } )
		);
		await userEvent.click(
			screen.getByRole( 'switch', { name: 'Klarna' } )
		);
		expect( dismissKlarnaAutoEnablementNotices ).toHaveBeenCalledTimes( 1 );
		expect( mockUnselectMethod ).toHaveBeenCalledWith( 'klarna' );
	} );

	it( 'opens the activation confirmation modal for unrequested methods with requirements', async () => {
		mockState.statuses.bancontact_payments = {
			status: 'unrequested',
			requirements: [ 'company.tax_id' ],
		};

		render( <PaymentMethods /> );

		await userEvent.click(
			screen.getByRole( 'switch', { name: 'Bancontact' } )
		);
		expect(
			screen.getByText( 'One more step to enable Bancontact' )
		).toBeInTheDocument();
		expect( mockSelectMethod ).not.toHaveBeenCalled();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Continue' } )
		);
		expect( mockSelectMethod ).toHaveBeenCalledWith( 'bancontact' );
	} );

	it( 'displays availability notices, promotional badges, and fee details popover', async () => {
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
			screen.getByRole( 'switch', { name: 'iDEAL | Wero' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
		expect(
			screen.getByText( 'More information needed' )
		).toBeInTheDocument();
		expect( screen.getByText( 'Promo offer' ) ).toBeInTheDocument();

		await userEvent.click(
			screen.getByRole( 'button', {
				name: 'Fee details for Credit / Debit Cards',
			} )
		);
		const dialog = screen.getByRole( 'dialog', {
			name: 'Credit / Debit Cards fees',
		} );
		expect( dialog ).toHaveTextContent( /Base fee/ );
		expect( dialog ).toHaveTextContent( /2\.9% \+ \$0\.30/ );
	} );

	it( 'renders 40x40 square icons and falls back to classic icons when none exists', async () => {
		mockState.availableIds = [
			'card',
			'bancontact',
			'giropay',
			'amazon_pay',
		];
		mockState.statuses.giropay_payments = {
			status: 'active',
			requirements: [],
		};
		mockState.statuses.amazon_pay_payments = {
			status: 'active',
			requirements: [],
		};

		const { container } = render( <PaymentMethods /> );

		expect(
			container.querySelector( 'img[alt="Bancontact"]' )
		).toHaveAttribute(
			'src',
			'assets/images/payment-methods-square/bancontact.svg'
		);
		expect(
			container.querySelector( 'img[alt="Giropay"]' )
		).toHaveAttribute( 'src', 'assets/images/icon-giropay.svg' );

		await userEvent.click(
			screen.getByRole( 'tab', { name: 'Express checkouts' } )
		);
		expect(
			container.querySelector( 'img[alt="WooPay"]' )
		).toHaveAttribute(
			'src',
			'assets/images/payment-methods-square/woopay.svg'
		);
		expect(
			container.querySelector( 'img[alt="Amazon Pay"]' )
		).toHaveAttribute(
			'src',
			'assets/images/payment-methods-square/amazon-pay.svg'
		);
	} );

	it( 'announces manual capture and express checkout notices in Notice.List', async () => {
		mockState.availableIds = [ 'card', 'link' ];
		const { rerender } = render( <PaymentMethods /> );

		mockState.isManualCapture = true;
		rerender( <PaymentMethods /> );

		await waitFor( () => {
			expect(
				screen
					.getAllByRole( 'status' )
					.some( ( el ) =>
						el.textContent?.includes(
							"Manual capture is enabled, so any payment methods that don't support it have been automatically disabled."
						)
					)
			).toBe( true );
		} );

		await userEvent.click(
			screen.getByRole( 'tab', { name: 'Express checkouts' } )
		);
		mockState.isWooPayEnabled = true;
		rerender( <PaymentMethods /> );

		await waitFor( () => {
			expect(
				screen
					.getAllByRole( 'status' )
					.some( ( el ) =>
						el.textContent?.includes(
							'To enable Link, you must first disable WooPay.'
						)
					)
			).toBe( true );
		} );
	} );

	it( 'renders Express checkouts rows with WPDS ButtonLinks, conflict notices, and navigation interception', async () => {
		mockState.availableIds = [ 'card', 'link', 'amazon_pay' ];
		mockState.isWooPayEnabled = true;
		mockState.statuses.amazon_pay_payments = {
			status: 'active',
			requirements: [],
		};

		const mockNavigate = jest.fn();
		const originalScreen = window.wcpaySettingsScreen;
		window.wcpaySettingsScreen = {
			fieldParts: {},
			useNavigate: () => mockNavigate,
		};

		try {
			render( <PaymentMethods /> );

			await userEvent.click(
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
				screen.getByRole( 'switch', { name: 'Link' } )
			).toHaveAttribute( 'aria-disabled', 'true' );
			expect(
				within( screen.getByRole( 'tabpanel' ) ).getByText(
					'To enable Link, you must first disable WooPay.'
				)
			).toBeInTheDocument();

			await userEvent.click( customizeLinks[ 0 ] );
			expect( mockNavigate ).toHaveBeenCalledWith( {
				to: '/settings/payments/woopayments/woopay',
			} );
		} finally {
			window.wcpaySettingsScreen = originalScreen;
		}
	} );

	it( 'omits the notice wrapper for Klarna until an auto-enablement notice is active and dismisses it', async () => {
		mockState.availableIds = [ 'card', 'klarna' ];
		mockState.enabledIds = [ 'card', 'klarna' ];
		mockState.statuses.klarna_payments = {
			status: 'active',
			requirements: [],
		};

		const { container, rerender } = render( <PaymentMethods /> );

		await userEvent.click(
			screen.getByRole( 'tab', { name: 'Buy now, pay later' } )
		);

		const klarnaRow = container.querySelector( '#payment-method-klarna' );
		expect(
			klarnaRow?.querySelector(
				'.wcpay-settings-screen__payment-method-notices'
			)
		).not.toBeInTheDocument();

		mockState.klarnaAutoEnablementNotice = { pluginVersion: '11.4.0' };
		rerender( <PaymentMethods /> );

		const noticeText =
			'Klarna was turned on automatically when your store updated to WooPayments 11.4.0.';
		expect(
			within( klarnaRow as HTMLElement ).getByText( noticeText )
		).toBeInTheDocument();

		await userEvent.click(
			within( klarnaRow as HTMLElement ).getByRole( 'button', {
				name: 'Dismiss',
			} )
		);
		expect( mockDismissKlarnaNotice ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'removes the duplicate notice and its wrapper when dismissed on checkout and express checkout rows', async () => {
		mockState.duplicates = {
			bancontact: [ 'woocommerce_stripe' ],
			apple_pay_google_pay: [ 'woocommerce_stripe' ],
		};

		const { container } = render( <PaymentMethods /> );

		const bancontactRow = container.querySelector(
			'#payment-method-bancontact'
		) as HTMLElement;
		expect(
			within( bancontactRow ).getByText(
				/This payment method is enabled by other extensions\./
			)
		).toBeInTheDocument();

		await userEvent.click(
			within( bancontactRow ).getByRole( 'button', { name: 'Dismiss' } )
		);
		expect(
			bancontactRow.querySelector(
				'.wcpay-settings-screen__payment-method-notices'
			)
		).not.toBeInTheDocument();
		expect( saveOption ).toHaveBeenCalledWith(
			'wcpay_duplicate_payment_method_notices_dismissed',
			{ bancontact: [ 'woocommerce_stripe' ] }
		);

		await userEvent.click(
			screen.getByRole( 'tab', { name: 'Express checkouts' } )
		);
		const appleGoogleRow = container.querySelector(
			'#express-checkouts-apple-google-pay'
		) as HTMLElement;
		expect(
			within( appleGoogleRow ).getByText(
				/This payment method is enabled by other extensions\./
			)
		).toBeInTheDocument();

		await userEvent.click(
			within( appleGoogleRow ).getByRole( 'button', { name: 'Dismiss' } )
		);
		expect(
			appleGoogleRow.querySelector(
				'.wcpay-settings-screen__payment-method-notices'
			)
		).not.toBeInTheDocument();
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
