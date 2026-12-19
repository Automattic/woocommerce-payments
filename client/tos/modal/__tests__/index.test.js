/**
 * External dependencies
 */
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import TosModal from '..';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn( () => Promise.resolve() ),
} ) );

const TOS_MODAL_HEADING = 'WooPayments: Terms of Service';
const DISABLE_PLUGIN_MODAL_HEADING = 'Disable WooPayments';
const termsDialog = () =>
	screen.getByRole( 'dialog', { name: TOS_MODAL_HEADING } );
const disableDialog = () =>
	screen.getByRole( 'dialog', { name: DISABLE_PLUGIN_MODAL_HEADING } );
const expectTermsLink = ( controls ) => {
	const terms = controls.getByRole( 'link', {
		name: /Terms of Service/i,
	} );
	expect( terms ).toHaveAccessibleName( /opens in a new tab/i );
	expect( terms ).toHaveAttribute( 'href', 'https://wordpress.com/tos' );
	expect( terms ).toHaveAttribute( 'target', '_blank' );
	expect( terms.getAttribute( 'rel' )?.split( /\s+/ ) ).toEqual(
		expect.arrayContaining( [ 'noopener', 'noreferrer' ] )
	);
};

describe( 'ToS modal', () => {
	let originalSettings;

	beforeEach( () => {
		originalSettings = Object.getOwnPropertyDescriptor(
			global,
			'wcpay_tos_settings'
		);
		global.wcpay_tos_settings = {
			trackStripeConnected: {
				is_existing_stripe_account: true,
			},
		};
	} );

	afterEach( () => {
		if ( originalSettings ) {
			Object.defineProperty(
				global,
				'wcpay_tos_settings',
				originalSettings
			);
		} else {
			delete global.wcpay_tos_settings;
		}
	} );

	test( 'should render ToS modal', () => {
		render( <TosModal /> );

		const dialog = termsDialog();
		const controls = within( dialog );
		expect(
			controls.getByRole( 'heading', { name: TOS_MODAL_HEADING } )
		).toBeVisible();
		expect( dialog ).toHaveTextContent(
			'By clicking “Accept” you agree to the Terms of Service.'
		);
		expect( dialog ).toHaveTextContent(
			'To continue using WooPayments, please review and agree to our Terms of Service'
		);
		expectTermsLink( controls );
		const acceptButton = controls.getByRole( 'button', { name: 'Accept' } );
		expect( acceptButton ).toBeEnabled();
		expect( acceptButton ).toHaveClass( 'is-primary' );
		const declineButton = controls.getByRole( 'button', {
			name: 'Decline',
		} );
		expect( declineButton ).toBeEnabled();
		expect( declineButton ).toHaveClass( 'is-secondary' );
		expect(
			controls.queryByRole( 'button', { name: 'Close' } )
		).not.toBeInTheDocument();
	} );

	test( 'should accept ToS', async () => {
		render( <TosModal /> );
		const dialog = termsDialog();
		await userEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Accept' } )
		);
		await waitFor( () => expect( dialog ).not.toBeInTheDocument() );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wc/v3/payments/tos',
			method: 'POST',
			data: { accept: true },
		} );

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	test( 'explains the consequences and available actions on decline', async () => {
		render( <TosModal /> );
		const agreement = termsDialog();
		await userEvent.click(
			within( agreement ).getByRole( 'button', { name: 'Decline' } )
		);

		const dialog = disableDialog();
		const controls = within( dialog );
		expect( agreement ).not.toBeInTheDocument();
		expect(
			controls.getByRole( 'heading', {
				name: DISABLE_PLUGIN_MODAL_HEADING,
			} )
		).toBeVisible();
		expect( dialog ).toHaveTextContent(
			'you’ll no longer be able to capture credit card payments using WooPayments. ' +
				'Your previous transaction and payout data will still be available.'
		);
		expectTermsLink( controls );
		const backButton = controls.getByRole( 'button', { name: 'Back' } );
		expect( backButton ).toBeEnabled();
		expect( backButton ).toHaveClass( 'is-tertiary' );
		const disableButton = controls.getByRole( 'button', {
			name: 'Disable',
		} );
		expect( disableButton ).toBeEnabled();
		expect( disableButton ).toHaveClass( 'is-primary' );
		expect(
			controls.queryByRole( 'button', { name: 'Close' } )
		).not.toBeInTheDocument();
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	test( 'should return to ToS modal on back', async () => {
		render( <TosModal /> );
		await userEvent.click(
			within( termsDialog() ).getByRole( 'button', { name: 'Decline' } )
		);
		const confirmation = disableDialog();
		await userEvent.click(
			within( confirmation ).getByRole( 'button', { name: 'Back' } )
		);

		expect( termsDialog() ).toBeVisible();
		expect( confirmation ).not.toBeInTheDocument();
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	test( 'should decline ToS on disable', async () => {
		render( <TosModal /> );
		await userEvent.click(
			within( termsDialog() ).getByRole( 'button', { name: 'Decline' } )
		);
		const dialog = disableDialog();
		const errors = global.console.error.mock.calls;
		const previousErrorCount = errors.length;
		try {
			await userEvent.click(
				within( dialog ).getByRole( 'button', { name: 'Disable' } )
			);
			await waitFor( () => expect( dialog ).not.toBeInTheDocument() );
		} finally {
			// jsdom reports full-page navigation without exposing its destination.
			// Acknowledge only that diagnostic from clicking Disable.
			const navigationErrorIndex = errors.findIndex(
				( [ error ], index ) =>
					index >= previousErrorCount &&
					error?.type === 'not implemented' &&
					error.message ===
						'Not implemented: navigation (except hash changes)'
			);
			if ( navigationErrorIndex !== -1 ) {
				errors.splice( navigationErrorIndex, 1 );
			}
		}

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wc/v3/payments/tos',
			method: 'POST',
			data: { accept: false },
		} );

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );
} );
