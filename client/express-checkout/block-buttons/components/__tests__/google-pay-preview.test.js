/**
 * External dependencies
 */
import React from 'react';
import { act, render, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import GooglePayPreview from '../google-pay-preview';
import { replaceProperties } from '../../../__fixtures__/properties';

const scriptSelector = 'script[src="https://pay.google.com/gp/p/js/pay.js"]';

describe( 'GooglePayPreview', () => {
	test( 'renders the SDK button at the configured height', async () => {
		const existingScripts = new Set(
			document.querySelectorAll( scriptSelector )
		);
		const restoreSdk = replaceProperties( window, { google: undefined } );
		let preview, sdkScript;
		try {
			try {
				preview = render(
					<GooglePayPreview
						buttonAttributes={ { height: 55, borderRadius: 8 } }
					/>
				);
			} finally {
				sdkScript = [
					...document.querySelectorAll( scriptSelector ),
				].find( ( script ) => ! existingScripts.has( script ) );
			}
			expect( sdkScript ).toBeInTheDocument();

			window.google = {
				payments: {
					api: {
						PaymentsClient: class {
							createButton() {
								const button =
									document.createElement( 'button' );
								button.textContent = 'Google Pay';
								return button;
							}
						},
					},
				},
			};
			await act( async () => {
				sdkScript.dispatchEvent( new Event( 'load' ) );
			} );

			const previewHost = preview.container.querySelector(
				'#express-checkout-button-preview-googlePay'
			);
			expect( previewHost ).toHaveStyle( { height: '55px' } );
			expect(
				within( previewHost ).getByRole( 'button', {
					name: 'Google Pay',
				} )
			).toBeInTheDocument();
		} finally {
			try {
				preview?.unmount();
				if ( sdkScript ) {
					await act( async () => {
						sdkScript.dispatchEvent( new Event( 'error' ) );
						Object.assign( sdkScript, {
							onload: null,
							onerror: null,
						} );
						sdkScript.remove();
					} );
				}
			} finally {
				restoreSdk();
			}
		}
	} );
} );
