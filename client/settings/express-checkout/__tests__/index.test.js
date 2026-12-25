/** @format **/

/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import ExpressCheckout from '..';
import {
	useEnabledPaymentMethodIds,
	useGetAvailablePaymentMethodIds,
	usePaymentRequestEnabledSettings,
	useWooPayEnabledSettings,
	useWooPayShowIncompatibilityNotice,
	useGetDuplicatedPaymentMethodIds,
	useAmazonPayEnabledSettings,
	useGetPaymentMethodStatuses,
	useManualCapture,
} from 'wcpay/data/settings';
import methodsConfiguration from 'wcpay/payment-methods-map';
import WCPaySettingsContext from '../../wcpay-settings-context';
import { PaymentMethodItemSettingsScreenContext } from 'wcpay/components/payment-method-item';
import { upeCapabilityStatuses } from 'wcpay/settings/constants';

jest.mock( 'wcpay/data/settings', () => ( {
	useTestMode: jest.fn().mockReturnValue( [] ),
	usePaymentRequestEnabledSettings: jest.fn(),
	useWooPayEnabledSettings: jest.fn(),
	useEnabledPaymentMethodIds: jest.fn(),
	useGetAvailablePaymentMethodIds: jest.fn(),
	useWooPayShowIncompatibilityNotice: jest.fn(),
	useGetDuplicatedPaymentMethodIds: jest.fn(),
	useAmazonPayEnabledSettings: jest.fn(),
	useGetPaymentMethodStatuses: jest.fn(),
	useManualCapture: jest.fn(),
} ) );

const getMockPaymentRequestEnabledSettings = (
	isEnabled,
	updateIsPaymentRequestEnabledHandler
) => [ isEnabled, updateIsPaymentRequestEnabledHandler ];

const getMockWooPayEnabledSettings = (
	isEnabled,
	updateIsWooPayEnabledHandler
) => [ isEnabled, updateIsWooPayEnabledHandler ];

describe( 'ExpressCheckout', () => {
	beforeEach( () => {
		usePaymentRequestEnabledSettings.mockReturnValue(
			getMockPaymentRequestEnabledSettings( false, jest.fn() )
		);
		useWooPayEnabledSettings.mockReturnValue(
			getMockWooPayEnabledSettings( false, jest.fn() )
		);
		useAmazonPayEnabledSettings.mockReturnValue( [ false, jest.fn() ] );

		useWooPayShowIncompatibilityNotice.mockReturnValue( false );

		useGetDuplicatedPaymentMethodIds.mockReturnValue( [] );

		useGetPaymentMethodStatuses.mockReturnValue( {
			amazon_pay_payments: upeCapabilityStatuses.ACTIVE,
		} );
		useManualCapture.mockReturnValue( [ false ] );
	} );

	it( 'should dispatch enabled status update if express checkout is being toggled', async () => {
		const updateIsWooPayEnabledHandler = jest.fn();
		const updateIsPaymentRequestEnabledHandler = jest.fn();

		useGetAvailablePaymentMethodIds.mockReturnValue( [ 'link', 'card' ] );
		useEnabledPaymentMethodIds.mockReturnValue( [ [ 'card' ] ] );

		useWooPayEnabledSettings.mockReturnValue(
			getMockWooPayEnabledSettings( true, updateIsWooPayEnabledHandler )
		);
		usePaymentRequestEnabledSettings.mockReturnValue(
			getMockPaymentRequestEnabledSettings(
				false,
				updateIsPaymentRequestEnabledHandler
			)
		);

		const context = { accountStatus: {}, featureFlags: { woopay: true } };

		render(
			<WCPaySettingsContext.Provider value={ context }>
				<ExpressCheckout />
			</WCPaySettingsContext.Provider>
		);

		await userEvent.click( screen.getByLabelText( 'WooPay' ) );

		expect( updateIsWooPayEnabledHandler ).toHaveBeenCalledWith( false );
	} );

	it( 'has the correct href links to the express checkout settings pages', async () => {
		const context = { accountStatus: {}, featureFlags: { woopay: true } };

		useGetAvailablePaymentMethodIds.mockReturnValue( [ 'link', 'card' ] );
		useEnabledPaymentMethodIds.mockReturnValue( [ [ 'card', 'link' ] ] );

		render(
			<WCPaySettingsContext.Provider value={ context }>
				<ExpressCheckout />
			</WCPaySettingsContext.Provider>
		);

		const [ woopayCheckbox, paymentRequestCheckbox ] = screen.getAllByRole(
			'link',
			{ name: 'Customize' }
		);

		expect( woopayCheckbox ).toHaveAttribute(
			'href',
			'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&method=woopay'
		);

		expect( paymentRequestCheckbox ).toHaveAttribute(
			'href',
			'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&method=payment_request'
		);
	} );

	it( 'hide link payment if card payment method is inactive', async () => {
		const context = { accountStatus: {}, featureFlags: { woopay: true } };
		useGetAvailablePaymentMethodIds.mockReturnValue( [ 'link', 'card' ] );
		useEnabledPaymentMethodIds.mockReturnValue( [ [ 'link' ] ] );

		render(
			<WCPaySettingsContext.Provider value={ context }>
				<ExpressCheckout />
			</WCPaySettingsContext.Provider>
		);

		expect( screen.queryByText( 'Link' ) ).toBeNull();
	} );

	it( 'shows a checked Link checkbox when cards and Link are enabled', () => {
		const context = { accountStatus: {}, featureFlags: { woopay: true } };
		useGetAvailablePaymentMethodIds.mockReturnValue( [ 'link', 'card' ] );
		useEnabledPaymentMethodIds.mockReturnValue( [ [ 'card', 'link' ] ] );

		render(
			<WCPaySettingsContext.Provider value={ context }>
				<ExpressCheckout />
			</WCPaySettingsContext.Provider>
		);
		const linkCheckbox = screen.getByRole( 'checkbox', { name: 'Link' } );
		expect( linkCheckbox ).toBeChecked();
	} );

	it( 'test stripe link checkbox not checked', async () => {
		const context = { accountStatus: {}, featureFlags: { woopay: true } };
		useGetAvailablePaymentMethodIds.mockReturnValue( [ 'link', 'card' ] );
		useEnabledPaymentMethodIds.mockReturnValue( [ [ 'card' ] ] );

		const container = render(
			<WCPaySettingsContext.Provider value={ context }>
				<ExpressCheckout />
			</WCPaySettingsContext.Provider>
		);
		const linkCheckbox = container.getByLabelText( 'Link' );
		expect( linkCheckbox ).not.toBeChecked();
	} );

	it( 'should prevent enabling both Link and WooPay at the same time', async () => {
		const updateIsWooPayEnabledHandler = jest.fn();
		useWooPayEnabledSettings.mockReturnValue(
			getMockWooPayEnabledSettings( false, updateIsWooPayEnabledHandler )
		);
		const context = { accountStatus: {}, featureFlags: { woopay: true } };
		useGetAvailablePaymentMethodIds.mockReturnValue( [ 'link', 'card' ] );
		useEnabledPaymentMethodIds.mockReturnValue( [ [ 'card', 'link' ] ] );

		render(
			<WCPaySettingsContext.Provider value={ context }>
				<ExpressCheckout />
			</WCPaySettingsContext.Provider>
		);

		expect(
			screen.queryByText(
				'To enable WooPay, you must first disable Link.',
				{
					ignore: '.a11y-speak-region',
				}
			)
		).toBeInTheDocument();
		expect(
			screen.queryByText(
				'To enable Link, you must first disable WooPay.',
				{
					ignore: '.a11y-speak-region',
				}
			)
		).not.toBeInTheDocument();
		expect( screen.getByLabelText( 'Link' ) ).toBeChecked();
		expect( screen.getByLabelText( 'WooPay' ) ).toBeDisabled();
	} );

	it( 'should prevent enabling Link while WooPay is enabled', async () => {
		useWooPayEnabledSettings.mockReturnValue(
			getMockWooPayEnabledSettings( true, jest.fn() )
		);
		const context = { accountStatus: {}, featureFlags: { woopay: true } };
		useGetAvailablePaymentMethodIds.mockReturnValue( [ 'link', 'card' ] );
		useEnabledPaymentMethodIds.mockReturnValue( [ [ 'card' ], jest.fn() ] );

		render(
			<WCPaySettingsContext.Provider value={ context }>
				<ExpressCheckout />
			</WCPaySettingsContext.Provider>
		);

		expect( screen.getByLabelText( 'Link' ) ).toBeDisabled();
		expect( screen.getByLabelText( 'WooPay' ) ).not.toBeDisabled();
		expect(
			screen.queryByText(
				'To enable Link, you must first disable WooPay.',
				{
					ignore: '.a11y-speak-region',
				}
			)
		).toBeInTheDocument();
	} );

	describe( 'when both Link and WooPay are already enabled', () => {
		const updateIsWooPayEnabledHandler = jest.fn();
		const updateEnabledMethodIdsHandler = jest.fn();

		beforeEach( () => {
			updateIsWooPayEnabledHandler.mockClear();
			updateEnabledMethodIdsHandler.mockClear();
			useWooPayEnabledSettings.mockReturnValue(
				getMockWooPayEnabledSettings(
					true,
					updateIsWooPayEnabledHandler
				)
			);
			useGetAvailablePaymentMethodIds.mockReturnValue( [
				'link',
				'card',
			] );
			useEnabledPaymentMethodIds.mockReturnValue( [
				[ 'card', 'link' ],
				updateEnabledMethodIdsHandler,
			] );

			render(
				<WCPaySettingsContext.Provider
					value={ {
						accountStatus: {},
						featureFlags: { woopay: true },
					} }
				>
					<ExpressCheckout />
				</WCPaySettingsContext.Provider>
			);
		} );

		it( 'allows disabling Link', async () => {
			const linkCheckbox = screen.getByLabelText( 'Link' );
			expect( linkCheckbox ).toBeChecked();
			expect( linkCheckbox ).not.toBeDisabled();

			await userEvent.click( linkCheckbox );

			expect( updateEnabledMethodIdsHandler ).toHaveBeenCalledWith( [
				'card',
			] );
		} );

		it( 'allows disabling WooPay', async () => {
			const wooPayCheckbox = screen.getByLabelText( 'WooPay' );
			expect( wooPayCheckbox ).toBeChecked();
			expect( wooPayCheckbox ).not.toBeDisabled();

			await userEvent.click( wooPayCheckbox );

			expect( updateIsWooPayEnabledHandler ).toHaveBeenCalledWith(
				false
			);
		} );

		it( 'explains the conflict instead of the enable-first warnings', () => {
			expect(
				screen.getAllByText(
					"Link and WooPay can't be enabled at the same time. Disable one of them.",
					{ ignore: '.a11y-speak-region' }
				)
			).toHaveLength( 2 );
			expect(
				screen.queryByText(
					'To enable WooPay, you must first disable Link.',
					{ ignore: '.a11y-speak-region' }
				)
			).not.toBeInTheDocument();
			expect(
				screen.queryByText(
					'To enable Link, you must first disable WooPay.',
					{ ignore: '.a11y-speak-region' }
				)
			).not.toBeInTheDocument();
		} );
	} );

	it( 'does not block WooPay on a Link setting hidden because card is disabled', () => {
		const context = { accountStatus: {}, featureFlags: { woopay: true } };
		useGetAvailablePaymentMethodIds.mockReturnValue( [ 'link', 'card' ] );
		useEnabledPaymentMethodIds.mockReturnValue( [ [ 'link' ], jest.fn() ] );

		render(
			<WCPaySettingsContext.Provider value={ context }>
				<ExpressCheckout />
			</WCPaySettingsContext.Provider>
		);

		expect( screen.queryByLabelText( 'Link' ) ).toBeNull();
		expect( screen.getByLabelText( 'WooPay' ) ).not.toBeDisabled();
		expect(
			screen.queryByText(
				'To enable WooPay, you must first disable Link.',
				{ ignore: '.a11y-speak-region' }
			)
		).not.toBeInTheDocument();
	} );

	it( 'should show WooPay incompatibility warning', async () => {
		const updateIsWooPayEnabledHandler = jest.fn();
		useWooPayEnabledSettings.mockReturnValue(
			getMockWooPayEnabledSettings( true, updateIsWooPayEnabledHandler )
		);
		const context = { accountStatus: {}, featureFlags: { woopay: true } };
		useGetAvailablePaymentMethodIds.mockReturnValue( [ 'link', 'card' ] );
		useEnabledPaymentMethodIds.mockReturnValue( [ [ 'card' ] ] );

		useWooPayShowIncompatibilityNotice.mockReturnValue( true );

		render(
			<WCPaySettingsContext.Provider value={ context }>
				<ExpressCheckout />
			</WCPaySettingsContext.Provider>
		);

		expect(
			screen.queryByText(
				'One or more of your extensions are incompatible with WooPay.'
			)
		).toBeInTheDocument();
	} );

	it( 'renders each express checkout row with the ID the settings redirect links to', () => {
		const context = {
			accountStatus: {},
			featureFlags: { woopay: true, amazonPay: true },
		};
		useGetAvailablePaymentMethodIds.mockReturnValue( [
			'link',
			'card',
			'amazon_pay',
		] );
		useEnabledPaymentMethodIds.mockReturnValue( [ [ 'card', 'link' ] ] );

		render(
			<WCPaySettingsContext.Provider value={ context }>
				<ExpressCheckout />
			</WCPaySettingsContext.Provider>
		);

		[
			'express-checkouts-woopay',
			'express-checkouts-apple-google-pay',
			'express-checkouts-link',
			'express-checkouts-amazon-pay',
		].forEach( ( rowId ) => {
			expect( document.getElementById( rowId ) ).toBeInTheDocument();
		} );
	} );

	it( 'should render Amazon Pay when the feature flag is enabled', () => {
		const context = {
			accountStatus: {},
			featureFlags: { woopay: true, amazonPay: true },
		};
		useGetAvailablePaymentMethodIds.mockReturnValue( [
			'link',
			'card',
			'amazon_pay',
		] );
		useEnabledPaymentMethodIds.mockReturnValue( [ [ 'card' ] ] );

		render(
			<WCPaySettingsContext.Provider value={ context }>
				<ExpressCheckout />
			</WCPaySettingsContext.Provider>
		);

		expect( screen.getByLabelText( 'Amazon Pay' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'WooPay' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'Link' ) ).toBeInTheDocument();
	} );

	it( 'should not render Amazon Pay by default', () => {
		const context = {
			accountStatus: {},
			featureFlags: { woopay: true },
		};
		useGetAvailablePaymentMethodIds.mockReturnValue( [ 'link', 'card' ] );
		useEnabledPaymentMethodIds.mockReturnValue( [ [ 'card' ] ] );

		render(
			<WCPaySettingsContext.Provider value={ context }>
				<ExpressCheckout />
			</WCPaySettingsContext.Provider>
		);

		expect(
			screen.queryByLabelText( 'Amazon Pay' )
		).not.toBeInTheDocument();
		expect( screen.getByLabelText( 'WooPay' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'Link' ) ).toBeInTheDocument();
	} );

	describe( 'for UK accounts', () => {
		const UK_COUNTRY = 'GB';
		const originalSettings = global.wcpaySettings;
		const originalLinkLabel = methodsConfiguration.link.label;
		const context = { accountStatus: {}, featureFlags: { woopay: true } };

		beforeEach( () => {
			global.wcpaySettings = {
				...originalSettings,
				accountStatus: { country: UK_COUNTRY },
			};
			methodsConfiguration.link.label = 'Onelink';
			useGetAvailablePaymentMethodIds.mockReturnValue( [
				'link',
				'card',
			] );
		} );

		afterEach( () => {
			global.wcpaySettings = originalSettings;
			methodsConfiguration.link.label = originalLinkLabel;
		} );

		const renderExpressCheckout = () =>
			render(
				<WCPaySettingsContext.Provider value={ context }>
					<ExpressCheckout />
				</WCPaySettingsContext.Provider>
			);

		it( 'names Onelink in the terms when Link is not enabled', () => {
			useEnabledPaymentMethodIds.mockReturnValue( [
				[ 'card' ],
				jest.fn(),
			] );

			renderExpressCheckout();

			const termsLink = screen.getByRole( 'link', {
				name: 'Onelink terms',
			} );
			expect( termsLink ).toHaveAttribute(
				'href',
				'https://link.com/terms'
			);
			expect(
				screen.queryByRole( 'link', { name: 'Link terms' } )
			).not.toBeInTheDocument();
		} );

		it( 'names Onelink when WooPay blocks enabling it', () => {
			useWooPayEnabledSettings.mockReturnValue(
				getMockWooPayEnabledSettings( true, jest.fn() )
			);
			useEnabledPaymentMethodIds.mockReturnValue( [
				[ 'card' ],
				jest.fn(),
			] );

			renderExpressCheckout();

			expect(
				screen.getByText(
					'To enable Onelink, you must first disable WooPay.',
					{ ignore: '.a11y-speak-region' }
				)
			).toBeInTheDocument();
			expect(
				screen.queryByText(
					'To enable Link, you must first disable WooPay.',
					{ ignore: '.a11y-speak-region' }
				)
			).not.toBeInTheDocument();
		} );

		it( 'names Onelink when it blocks enabling WooPay', () => {
			useEnabledPaymentMethodIds.mockReturnValue( [
				[ 'card', 'link' ],
				jest.fn(),
			] );

			renderExpressCheckout();

			expect(
				screen.getByText(
					'To enable WooPay, you must first disable Onelink.',
					{ ignore: '.a11y-speak-region' }
				)
			).toBeInTheDocument();
			expect(
				screen.queryByText(
					'To enable WooPay, you must first disable Link.',
					{ ignore: '.a11y-speak-region' }
				)
			).not.toBeInTheDocument();
		} );

		it( 'names Onelink in the conflict notice', () => {
			useWooPayEnabledSettings.mockReturnValue(
				getMockWooPayEnabledSettings( true, jest.fn() )
			);
			useEnabledPaymentMethodIds.mockReturnValue( [
				[ 'card', 'link' ],
				jest.fn(),
			] );

			renderExpressCheckout();

			expect(
				screen.getAllByText(
					"Onelink and WooPay can't be enabled at the same time. Disable one of them.",
					{ ignore: '.a11y-speak-region' }
				)
			).toHaveLength( 2 );
			expect(
				screen.queryByText(
					"Link and WooPay can't be enabled at the same time. Disable one of them.",
					{ ignore: '.a11y-speak-region' }
				)
			).not.toBeInTheDocument();
		} );
	} );

	describe( 'square icons', () => {
		const renderWithToggleContext = ( isModern ) => {
			useGetAvailablePaymentMethodIds.mockReturnValue( [
				'card',
				'link',
				'amazon_pay',
			] );
			useEnabledPaymentMethodIds.mockReturnValue( [ [ 'card' ] ] );

			return render(
				<WCPaySettingsContext.Provider
					value={ {
						accountStatus: {},
						featureFlags: { woopay: true, amazonPay: true },
					} }
				>
					<PaymentMethodItemSettingsScreenContext.Provider
						value={ isModern ? { Checkbox: () => null } : null }
					>
						<ExpressCheckout />
					</PaymentMethodItemSettingsScreenContext.Provider>
				</WCPaySettingsContext.Provider>
			);
		};

		it( 'renders classic icons when PaymentMethodItemSettingsScreenContext is null', () => {
			renderWithToggleContext( false );

			expect(
				screen.getByRole( 'img', { name: 'WooPay' } )
			).toHaveAttribute( 'src', 'assets/images/payment-methods/woo.svg' );
			expect(
				screen.getByRole( 'img', { name: 'Amazon Pay' } )
			).toHaveAttribute( 'src', 'assets/images/icon-amazon_pay.svg' );
		} );

		it( 'renders square icons when PaymentMethodItemSettingsScreenContext is provided', () => {
			renderWithToggleContext( true );

			expect(
				screen.getByRole( 'img', { name: 'WooPay' } )
			).toHaveAttribute(
				'src',
				'assets/images/payment-methods-square/woopay.svg'
			);
			expect(
				screen.getByRole( 'img', { name: 'Amazon Pay' } )
			).toHaveAttribute(
				'src',
				'assets/images/payment-methods-square/amazon-pay.svg'
			);
		} );
	} );
} );
