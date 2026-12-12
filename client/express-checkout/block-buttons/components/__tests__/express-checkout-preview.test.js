/**
 * External dependencies
 */
import React from 'react';
import { render } from '@testing-library/react';
import { ExpressCheckoutElement } from '@stripe/react-stripe-js';

/**
 * Internal dependencies
 */
import { ExpressCheckoutPreviewComponent } from '../express-checkout-preview';

jest.mock( '@stripe/react-stripe-js', () => ( {
	Elements: ( { children } ) => children,
	ExpressCheckoutElement: jest.fn( () => null ),
} ) );

describe( 'ExpressCheckoutPreviewComponent', () => {
	test( 'stacks the preview buttons one per row, like the storefront', () => {
		render(
			<ExpressCheckoutPreviewComponent
				stripe={ {} }
				buttonType="default"
				theme="dark"
				height={ 48 }
			/>
		);

		const [ props ] = ExpressCheckoutElement.mock.calls[ 0 ];
		expect( props.options.layout ).toEqual( {
			maxColumns: 1,
			overflow: 'never',
		} );
	} );
} );
