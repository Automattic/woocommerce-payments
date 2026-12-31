/** @format */

/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import {
	useEnabledPaymentMethodIds,
	useWooPayEnabledSettings,
	useWooPayCustomMessage,
	useWooPayStoreLogo,
	usePaymentRequestButtonType,
	usePaymentRequestButtonSize,
	usePaymentRequestButtonTheme,
	useWooPayLocations,
	useWooPayShowIncompatibilityNotice,
} from 'wcpay/data/settings';
import methodsConfiguration from 'wcpay/payment-methods-map';
import WooPaySettings from '../woopay-settings';

jest.mock( 'wcpay/data/settings', () => ( {
	useEnabledPaymentMethodIds: jest.fn(),
	useWooPayEnabledSettings: jest.fn(),
	useWooPayCustomMessage: jest.fn(),
	useWooPayStoreLogo: jest.fn(),
	usePaymentRequestButtonType: jest.fn(),
	usePaymentRequestButtonSize: jest.fn(),
	usePaymentRequestButtonTheme: jest.fn(),
	useWooPayLocations: jest.fn(),
	useWooPayShowIncompatibilityNotice: jest.fn().mockReturnValue( false ),
	useWooPayGlobalThemeSupportEnabledSettings: jest
		.fn()
		.mockReturnValue( [ false, jest.fn() ] ),
} ) );

jest.mock( '@wordpress/data', () =>
	jest.requireActual( 'jest-utils/mock-wordpress-data' ).mockWordPressData( {
		useDispatch: jest.fn( () => ( { createErrorNotice: jest.fn() } ) ),
	} )
);

jest.mock( '@woocommerce/components', () => ( {
	Link: jest
		.fn()
		.mockImplementation( ( { href, children } ) => (
			<a href={ href }>{ children }</a>
		) ),
} ) );

const getMockWooPayEnabledSettings = (
	isEnabled,
	updateIsWooPayEnabledHandler
) => [ isEnabled, updateIsWooPayEnabledHandler ];

const getMockWooPayCustomMessage = (
	message,
	updateWooPayCustomMessageHandler
) => [ message, updateWooPayCustomMessageHandler ];
const getMockWooPayStoreLogo = ( message, updateWooPayStoreLogoHandler ) => [
	message,
	updateWooPayStoreLogoHandler,
];

const getMockPaymentRequestButtonType = (
	message,
	updatePaymentRequestButtonTypeHandler
) => [ message, updatePaymentRequestButtonTypeHandler ];
const getMockPaymentRequestButtonSize = (
	message,
	updatePaymentRequestButtonSizeHandler
) => [ message, updatePaymentRequestButtonSizeHandler ];
const getMockPaymentRequestButtonTheme = (
	message,
	updatePaymentRequestButtonThemeHandler
) => [ message, updatePaymentRequestButtonThemeHandler ];
const getMockWooPayLocations = ( message, updateWooPayLocationsHandler ) => [
	message,
	updateWooPayLocationsHandler,
];

describe( 'WooPaySettings', () => {
	beforeEach( () => {
		useEnabledPaymentMethodIds.mockReturnValue( [ [], jest.fn() ] );

		useWooPayEnabledSettings.mockReturnValue(
			getMockWooPayEnabledSettings( true, jest.fn() )
		);

		useWooPayCustomMessage.mockReturnValue(
			getMockWooPayCustomMessage( '', jest.fn() )
		);

		useWooPayStoreLogo.mockReturnValue(
			getMockWooPayStoreLogo( '', jest.fn() )
		);

		usePaymentRequestButtonType.mockReturnValue(
			getMockPaymentRequestButtonType( [ 'default' ], jest.fn() )
		);

		usePaymentRequestButtonSize.mockReturnValue(
			getMockPaymentRequestButtonSize( [ 'small' ], jest.fn() )
		);

		usePaymentRequestButtonTheme.mockReturnValue(
			getMockPaymentRequestButtonTheme( [ 'dark' ], jest.fn() )
		);

		useWooPayLocations.mockReturnValue(
			getMockWooPayLocations( [ true, true, true ], jest.fn() )
		);

		useWooPayShowIncompatibilityNotice.mockReturnValue( false );

		global.wcpaySettings = {
			restUrl: 'http://example.com/wp-json/',
		};
	} );

	it( 'renders settings with defaults', () => {
		render( <WooPaySettings section="enable" /> );

		// confirm checkbox groups displayed
		const [ enableCheckbox ] = screen.queryAllByRole( 'checkbox' );

		expect( enableCheckbox ).toBeInTheDocument();
	} );

	it( 'triggers the hooks when the enable setting is being interacted with', async () => {
		const updateIsWooPayEnabledHandler = jest.fn();

		useWooPayEnabledSettings.mockReturnValue(
			getMockWooPayEnabledSettings( true, updateIsWooPayEnabledHandler )
		);

		render( <WooPaySettings section="enable" /> );

		expect( updateIsWooPayEnabledHandler ).not.toHaveBeenCalled();

		await userEvent.click( screen.getByLabelText( /Enable WooPay/ ) );

		expect( updateIsWooPayEnabledHandler ).toHaveBeenCalledWith( false );
	} );

	it( 'triggers the hooks when the custom message setting is being interacted with', async () => {
		const updateWooPayCustomMessageHandler = jest.fn();

		useWooPayCustomMessage.mockReturnValue(
			getMockWooPayCustomMessage( '', updateWooPayCustomMessageHandler )
		);

		render( <WooPaySettings section="appearance" /> );

		// confirm settings labels
		expect(
			screen.queryByRole( 'textbox', {
				name: 'Checkout policies',
			} )
		).toBeInTheDocument();

		// confirm radio button groups displayed
		const customMessageTextbox = screen.queryByRole( 'textbox' );

		expect( customMessageTextbox ).toBeInTheDocument();

		expect( updateWooPayCustomMessageHandler ).not.toHaveBeenCalled();

		await userEvent.click( screen.getByRole( 'textbox' ) );
		await userEvent.paste( 'test' );

		expect( updateWooPayCustomMessageHandler ).toHaveBeenCalledWith(
			'test'
		);
	} );

	it( 'triggers the hooks when the enable setting is being interacted with', () => {
		useWooPayShowIncompatibilityNotice.mockReturnValue( true );

		render( <WooPaySettings section="enable" /> );

		expect(
			screen.queryByText(
				'One or more of your extensions are incompatible with WooPay.'
			)
		).toBeInTheDocument();
	} );

	it( 'triggers the hooks when the enable setting is being interacted with', () => {
		useWooPayShowIncompatibilityNotice.mockReturnValue( false );

		render( <WooPaySettings section="enable" /> );

		expect(
			screen.queryByText(
				'One or more of your extensions are incompatible with WooPay.'
			)
		).not.toBeInTheDocument();
	} );

	it( 'disables the enable checkbox and shows warning when Link is enabled', () => {
		useEnabledPaymentMethodIds.mockReturnValue( [
			[ 'card', 'link' ],
			jest.fn(),
		] );
		useWooPayEnabledSettings.mockReturnValue(
			getMockWooPayEnabledSettings( false, jest.fn() )
		);

		render( <WooPaySettings section="enable" /> );

		const enableCheckbox = screen.getByLabelText( /Enable WooPay/ );
		expect( enableCheckbox ).toBeDisabled();

		// Use getAllByText since a11y regions may duplicate the text
		expect(
			screen.getAllByText(
				'To enable WooPay, you must first disable Link.'
			)[ 0 ]
		).toBeInTheDocument();
	} );

	it( 'allows disabling WooPay when both WooPay and Link are enabled', async () => {
		const updateIsWooPayEnabledHandler = jest.fn();
		useEnabledPaymentMethodIds.mockReturnValue( [
			[ 'card', 'link' ],
			jest.fn(),
		] );
		useWooPayEnabledSettings.mockReturnValue(
			getMockWooPayEnabledSettings( true, updateIsWooPayEnabledHandler )
		);

		render( <WooPaySettings section="enable" /> );

		const enableCheckbox = screen.getByLabelText( /Enable WooPay/ );
		expect( enableCheckbox ).not.toBeDisabled();
		expect(
			screen.getAllByText(
				"Link and WooPay can't be enabled at the same time. Disable one of them."
			)[ 0 ]
		).toBeInTheDocument();
		expect(
			screen.queryByText(
				'To enable WooPay, you must first disable Link.'
			)
		).not.toBeInTheDocument();

		await userEvent.click( enableCheckbox );

		expect( updateIsWooPayEnabledHandler ).toHaveBeenCalledWith( false );
	} );

	it( 'does not block WooPay on a Link setting hidden because card is disabled', () => {
		useEnabledPaymentMethodIds.mockReturnValue( [ [ 'link' ], jest.fn() ] );
		useWooPayEnabledSettings.mockReturnValue(
			getMockWooPayEnabledSettings( false, jest.fn() )
		);

		render( <WooPaySettings section="enable" /> );

		expect( screen.getByLabelText( /Enable WooPay/ ) ).not.toBeDisabled();
		expect(
			screen.queryByText(
				'To enable WooPay, you must first disable Link.'
			)
		).not.toBeInTheDocument();
	} );

	it( 'hides incompatibility notice when Link is enabled', () => {
		useEnabledPaymentMethodIds.mockReturnValue( [
			[ 'card', 'link' ],
			jest.fn(),
		] );
		useWooPayEnabledSettings.mockReturnValue(
			getMockWooPayEnabledSettings( false, jest.fn() )
		);
		useWooPayShowIncompatibilityNotice.mockReturnValue( true );

		render( <WooPaySettings section="enable" /> );

		expect(
			screen.queryByText(
				'One or more of your extensions are incompatible with WooPay.'
			)
		).not.toBeInTheDocument();

		// Use getAllByText since a11y regions may duplicate the text
		expect(
			screen.getAllByText(
				'To enable WooPay, you must first disable Link.'
			)[ 0 ]
		).toBeInTheDocument();
	} );

	it( 'does not show notices when Link is not enabled', () => {
		useEnabledPaymentMethodIds.mockReturnValue( [ [], jest.fn() ] );

		const { container } = render( <WooPaySettings section="enable" /> );

		const enableCheckbox = screen.getByLabelText( /Enable WooPay/ );
		expect( enableCheckbox ).not.toBeDisabled();

		// checking that there are no `InlineNotice`s rendered, just in case.
		expect(
			container.querySelector( '.wcpay-inline-notice' )
		).not.toBeInTheDocument();
	} );

	describe( 'for UK accounts', () => {
		const UK_COUNTRY = 'GB';
		const originalLinkLabel = methodsConfiguration.link.label;

		beforeEach( () => {
			global.wcpaySettings = {
				...global.wcpaySettings,
				accountStatus: { country: UK_COUNTRY },
			};
			methodsConfiguration.link.label = 'Onelink';
		} );

		afterEach( () => {
			methodsConfiguration.link.label = originalLinkLabel;
		} );

		it( 'names Onelink when it blocks enabling WooPay', () => {
			useEnabledPaymentMethodIds.mockReturnValue( [
				[ 'card', 'link' ],
				jest.fn(),
			] );
			useWooPayEnabledSettings.mockReturnValue(
				getMockWooPayEnabledSettings( false, jest.fn() )
			);

			render( <WooPaySettings section="enable" /> );

			expect(
				screen.getAllByText(
					'To enable WooPay, you must first disable Onelink.'
				)[ 0 ]
			).toBeInTheDocument();
			expect(
				screen.queryByText(
					'To enable WooPay, you must first disable Link.'
				)
			).not.toBeInTheDocument();
		} );

		it( 'names Onelink in the conflict notice', () => {
			useEnabledPaymentMethodIds.mockReturnValue( [
				[ 'card', 'link' ],
				jest.fn(),
			] );

			render( <WooPaySettings section="enable" /> );

			expect(
				screen.getAllByText(
					"Onelink and WooPay can't be enabled at the same time. Disable one of them."
				)[ 0 ]
			).toBeInTheDocument();
			expect(
				screen.queryByText(
					"Link and WooPay can't be enabled at the same time. Disable one of them."
				)
			).not.toBeInTheDocument();
		} );
	} );
} );
