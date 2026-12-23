/**
 * External dependencies
 */
import React from 'react';
import { cleanup, render, screen } from '@testing-library/react';
import user from '@testing-library/user-event';
import { rest } from 'msw';

/**
 * Internal dependencies
 */
import ConnectionSuccessModal from '..';

import { overrideProperty } from 'jest-utils/browser-state';
import { server } from 'jest-utils/msw-server';

const settingsActions = jest.requireActual<
	typeof import( 'wcpay/data/settings/actions' )
>( 'wcpay/data/settings/actions' );
const saveOption = settingsActions.saveOption;

describe( 'Connection Success Modal', () => {
	let restoreSettings: () => void;
	let bodyClass: string | null;
	beforeEach( () => {
		bodyClass = document.body.getAttribute( 'class' );
		restoreSettings = overrideProperty( globalThis, 'wcpaySettings', {
			isConnectionSuccessModalDismissed: false,
		} );
	} );

	afterEach( () => {
		try {
			cleanup();
		} finally {
			if ( bodyClass === null ) {
				document.body.removeAttribute( 'class' );
			} else {
				document.body.setAttribute( 'class', bodyClass );
			}
			restoreSettings();
		}
	} );

	it( 'modal is open by default', () => {
		render( <ConnectionSuccessModal /> );

		expect(
			screen.queryByRole( 'heading', {
				name: "You're ready to accept payments!",
			} )
		).toBeInTheDocument();
	} );

	it( 'closes the modal and persists dismissal when the merchant clicks Dismiss', async () => {
		const saves: unknown[] = [];
		let saving: ReturnType< typeof saveOption > | undefined;
		// The click handler does not return the save promise. Keep the actual
		// request alive through teardown if an assertion interrupts the case.
		const restoreSaveOption = overrideProperty(
			settingsActions,
			'saveOption',
			( ...args: Parameters< typeof saveOption > ) => {
				saving = saveOption( ...args );
				return saving;
			}
		);
		server.use(
			rest.post(
				'/wc/v3/payments/settings/:option',
				async ( request, response, context ) => {
					saves.push( {
						option: request.params.option,
						body: await request.json(),
					} );
					return response( context.json( { success: true } ) );
				}
			)
		);

		try {
			render( <ConnectionSuccessModal /> );
			await user.click(
				screen.getByRole( 'button', {
					name: 'Dismiss',
				} )
			);
			expect(
				screen.queryByRole( 'heading', {
					name: "You're ready to accept payments!",
				} )
			).not.toBeInTheDocument();
			await saving;
			expect( saves ).toStrictEqual( [
				{
					option: 'wcpay_connection_success_modal_dismissed',
					body: { value: true },
				},
			] );
		} finally {
			try {
				await saving;
			} finally {
				restoreSaveOption();
			}
		}
	} );
} );
