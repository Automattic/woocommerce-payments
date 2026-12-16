/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { dispatch, register, select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import KlarnaAutoEnablementMethodNotice from '../method-notice';
import KlarnaAutoEnablementNotice from '../page-notice';
import { saveOption } from 'wcpay/data/settings/actions';
import { speak } from '@wordpress/a11y';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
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

describe( 'KlarnaAutoEnablementMethodNotice', () => {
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
			dispatch( noticesStore ).removeNotice( id );
		}
		jest.clearAllMocks();
	} );

	it( 'renders the design text', () => {
		render( <KlarnaAutoEnablementMethodNotice /> );

		expect(
			screen.getByText(
				'Klarna was turned on automatically when your store updated to WooPayments 11.4.0.'
			)
		).toBeInTheDocument();
	} );

	it( 'announces the notice to screen readers', () => {
		render( <KlarnaAutoEnablementMethodNotice /> );

		expect( speak ).toHaveBeenCalledWith(
			expect.stringContaining(
				'Klarna was turned on automatically when your store updated to WooPayments 11.4.0.'
			),
			'polite'
		);
	} );

	it( 'renders nothing without notice data', () => {
		global.wcpaySettings.klarnaAutoEnablementNotice = null;
		const { container } = render( <KlarnaAutoEnablementMethodNotice /> );

		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'dismissing it stores the shared dismissal, shows a snackbar and hides the Overview notice too', async () => {
		const { container } = render( <KlarnaAutoEnablementMethodNotice /> );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Dismiss this notice' } )
		);

		expect( container ).toBeEmptyDOMElement();
		expect( mockSaveOption ).toHaveBeenCalledWith(
			'wcpay_klarna_auto_enablement_promo_dismissed',
			true
		);
		expect( getNotices().map( ( { content } ) => content ) ).toEqual( [
			'Klarna will stay on.',
		] );

		const { container: overviewContainer } = render(
			<KlarnaAutoEnablementNotice />
		);
		expect( overviewContainer ).toBeEmptyDOMElement();
	} );
} );
