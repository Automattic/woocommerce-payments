/**
 * External dependencies
 */
import React from 'react';
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { dispatch, register, select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import KlarnaAutoEnablementNotice from '..';
import { dismissKlarnaAutoEnablementNotices } from '../hooks';
import { saveOption } from 'wcpay/data/settings/actions';
import { speak } from '@wordpress/a11y';
import domReady from '@wordpress/dom-ready';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
jest.mock( '@wordpress/dom-ready', () =>
	jest.fn( ( callback: () => void ) => callback() )
);
jest.mock( 'wcpay/data/settings/actions', () => ( {
	saveOption: jest.fn(),
} ) );

// WordPress normally registers this store for the admin page.
// eslint-disable-next-line @typescript-eslint/no-var-requires
const { store: noticesStore } = require(
	require.resolve( '@wordpress/notices', {
		paths: [ require.resolve( '@wordpress/core-data' ) ],
	} )
);
register( noticesStore );

type StoreNotice = {
	id: string;
	type: string;
	content: string;
	explicitDismiss: boolean;
	actions: { label: string; url: string }[];
};
const getNotices = () =>
	(
		select( noticesStore ) as { getNotices: () => StoreNotice[] }
	 ).getNotices();

declare const global: {
	wcpaySettings: Pick< typeof wcpaySettings, 'klarnaAutoEnablementNotice' >;
};

const mockSaveOption = saveOption as jest.MockedFunction< any >;
const klarnaNotice = {
	pluginVersion: '11.4.0',
};
const getSnackbars = () =>
	getNotices().filter( ( { type } ) => type === 'snackbar' );

describe( 'KlarnaAutoEnablementNotice', () => {
	const originalSettings = global.wcpaySettings;

	beforeEach( () => {
		global.wcpaySettings = {
			...originalSettings,
			klarnaAutoEnablementNotice: { ...klarnaNotice },
		};
	} );

	afterEach( () => {
		global.wcpaySettings = originalSettings;
		for ( const { id } of getNotices() ) {
			void dispatch( noticesStore ).removeNotice( id );
		}
		jest.clearAllMocks();
	} );

	it( 'renders the design text with the version that enabled Klarna', () => {
		render( <KlarnaAutoEnablementNotice /> );

		expect(
			screen.getByText( 'Klarna was turned on automatically' )
		).toBeInTheDocument();
		expect(
			screen.getByText(
				"Eligible customers can now choose Klarna at checkout, following your store's update to WooPayments 11.4.0. You can turn it off anytime."
			)
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'Turn off in Settings' } )
		).toHaveAttribute(
			'href',
			'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&anchor=%23payment-method-klarna'
		);
	} );

	it( 'links "Learn more" to the Klarna document in a new tab, telling screen readers, in the actions row', () => {
		render( <KlarnaAutoEnablementNotice /> );

		const learnMore = screen.getByRole( 'link', {
			name: 'Learn more (opens in a new tab)',
		} );
		expect( learnMore ).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/payment-methods/buy-now-pay-later/klarna-existing-stores-2027/'
		);
		expect( learnMore ).toHaveAttribute( 'target', '_blank' );
		expect( learnMore.parentElement ).toBe(
			screen.getByRole( 'button', { name: 'Leave Klarna on' } )
				.parentElement
		);
	} );

	it( 'announces the notice to screen readers', () => {
		render( <KlarnaAutoEnablementNotice /> );

		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledWith(
			"Klarna was turned on automatically. Eligible customers can now choose Klarna at checkout, following your store's update to WooPayments 11.4.0. You can turn it off anytime.",
			'polite'
		);
	} );

	it( 'waits for DOM ready to announce, when WordPress adds its live regions', () => {
		let announce: () => void = () => undefined;
		( domReady as jest.Mock ).mockImplementationOnce(
			( callback: () => void ) => {
				announce = callback;
			}
		);
		render( <KlarnaAutoEnablementNotice /> );

		expect( speak ).not.toHaveBeenCalled();

		announce();

		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	it.each( [ [ null ], [ undefined ] ] )(
		'renders nothing without notice data (%p)',
		( value ) => {
			global.wcpaySettings.klarnaAutoEnablementNotice = value;
			const { container } = render( <KlarnaAutoEnablementNotice /> );

			expect( container ).toBeEmptyDOMElement();
			expect( speak ).not.toHaveBeenCalled();
		}
	);

	it.each( [ [ 'Leave Klarna on' ], [ 'Dismiss this notice' ] ] )(
		'"%s" hides the notice, stores the dismissal and shows a snackbar',
		async ( buttonName ) => {
			const { container } = render( <KlarnaAutoEnablementNotice /> );

			await userEvent.click(
				screen.getByRole( 'button', { name: buttonName } )
			);

			expect( container ).toBeEmptyDOMElement();
			expect( mockSaveOption ).toHaveBeenCalledWith(
				'wcpay_klarna_auto_enablement_promo_dismissed',
				true
			);
			expect(
				global.wcpaySettings.klarnaAutoEnablementNotice
			).toBeNull();
			expect( getSnackbars() ).toEqual( [
				expect.objectContaining( {
					content: 'Klarna will stay on.',
					explicitDismiss: true,
					actions: [
						{
							label: 'View Klarna settings',
							url: 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&anchor=%23payment-method-klarna',
						},
					],
				} ),
			] );
		}
	);

	it( 'hides when the notices are dismissed elsewhere on the page, e.g. by unchecking Klarna', () => {
		const { container } = render( <KlarnaAutoEnablementNotice /> );

		act( () => {
			dismissKlarnaAutoEnablementNotices();
		} );

		expect( container ).toBeEmptyDOMElement();
		expect( getSnackbars() ).toEqual( [] );
	} );

	it( '"Turn off in Settings" does not dismiss the notice', async () => {
		render( <KlarnaAutoEnablementNotice /> );

		const link = screen.getByRole( 'link', {
			name: 'Turn off in Settings',
		} );
		// Keep jsdom from attempting the navigation.
		link.addEventListener( 'click', ( event ) => event.preventDefault() );
		await userEvent.click( link );

		expect( mockSaveOption ).not.toHaveBeenCalled();
		expect( getSnackbars() ).toEqual( [] );
	} );
} );
