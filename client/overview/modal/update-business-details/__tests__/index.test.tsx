/**
 * External dependencies
 */
import React from 'react';
import { render, screen, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import UpdateBusinessDetailsModal from '..';

const mockErrorMessages = [
	'The provided document was from an unsupported country.',
	'The representative must have an address in the same country as the company.',
];

const mockAccountLink = 'http://express.stripe.com/dashboard';
const mockCurrentDeadline = 1640995200;

function expectBusinessDetailsDialog( description: string ) {
	const dialog = within(
		screen.getByRole( 'dialog', { name: 'Update business details' } )
	);
	expect( dialog.getByText( description ) ).toBeVisible();
	expect( dialog.getAllByText( 'Warning notice' ) ).toHaveLength( 2 );
	expect(
		dialog.getByText(
			'The provided document was from an unsupported country.'
		)
	).toBeVisible();
	expect(
		dialog.getByText(
			'The representative must have an address in the same country as the company.'
		)
	).toBeVisible();
	expect( dialog.getByRole( 'button', { name: 'Cancel' } ) ).toBeEnabled();
	expect( dialog.getByRole( 'button', { name: 'Close' } ) ).toBeEnabled();
	expect(
		dialog.getByRole( 'button', { name: 'Update business details' } )
	).toBeEnabled();
}

describe( 'Overview: update business details modal', () => {
	test.each( [
		{
			scenario: 'restricted account',
			accountStatus: 'restricted',
			currentDeadline: mockCurrentDeadline,
		},
		{
			scenario: 'restricted soon account without current deadline',
			accountStatus: 'restricted_soon',
			currentDeadline: undefined,
		},
	] )(
		'renders correctly when opened for $scenario',
		( { accountStatus, currentDeadline } ) => {
			render(
				<UpdateBusinessDetailsModal
					errorMessages={ mockErrorMessages }
					accountStatus={ accountStatus }
					accountLink={ mockAccountLink }
					currentDeadline={ currentDeadline }
				/>
			);

			expectBusinessDetailsDialog(
				'Payments and payouts are disabled for this account until missing information is updated. Please update the following information in the Stripe dashboard.'
			);
		}
	);

	test( 'renders correctly when opened for restricted soon account with current deadline', () => {
		render(
			<UpdateBusinessDetailsModal
				errorMessages={ mockErrorMessages }
				accountStatus="restricted_soon"
				accountLink={ mockAccountLink }
				currentDeadline={ mockCurrentDeadline }
			/>
		);

		expectBusinessDetailsDialog(
			'Additional information is required to verify your business. Update by 7pm Dec 31, 2021 to avoid a disruption in payouts.'
		);
	} );
} );
