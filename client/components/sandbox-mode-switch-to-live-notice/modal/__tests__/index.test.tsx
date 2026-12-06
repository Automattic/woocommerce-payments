/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';
import user from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import SetupLivePaymentsModal from '..';
import { redirectTo } from 'utils/navigation';

jest.mock( 'utils/navigation', () => ( {
	redirectTo: jest.fn(),
} ) );

describe( 'Setup Live Payments Modal', () => {
	it( 'modal is open by default', () => {
		render(
			<SetupLivePaymentsModal
				from="bogus"
				source="bogus-again"
				onClose={ () => jest.fn() }
			/>
		);

		expect(
			screen.queryByText(
				"Before continuing, please make sure that you're aware of the following:"
			)
		).toBeInTheDocument();
	} );

	it( 'navigates to live onboarding when Activate payments is clicked', async () => {
		render(
			<SetupLivePaymentsModal
				from="somewhere"
				source="bogus-source"
				onClose={ () => jest.fn() }
			/>
		);

		await user.click(
			screen.getByRole( 'button', {
				name: 'Activate payments',
			} )
		);

		expect( redirectTo ).toHaveBeenCalledTimes( 1 );
		const [ [ destination ] ] = jest.mocked( redirectTo ).mock.calls;
		const url = new URL(
			destination,
			'http://localhost/wp-admin/index.php'
		);
		expect( url.origin ).toBe( 'http://localhost' );
		expect( url.pathname ).toBe( '/wp-admin/admin.php' );
		expect( Array.from( url.searchParams ).sort() ).toEqual( [
			[ 'from', 'wcpay-setup-live-payments' ],
			[ 'page', 'wc-settings' ],
			[ 'path', '/woopayments/onboarding' ],
			[ 'source', 'bogus-source' ],
			[ 'tab', 'checkout' ],
		] );
	} );
} );
