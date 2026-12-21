/** @format */
/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import React from 'react';

/**
 * Internal dependencies
 */
import OrderLink, { OrderIdLink } from '../';

function renderOrder( order: OrderDetails ) {
	return render( <OrderLink order={ order } /> );
}

describe( 'OrderLink', () => {
	test( 'renders a link to a valid order', () => {
		const { container: orderLink } = renderOrder( {
			url: 'https://automattic.com/',
			number: 45891,
		} as any );
		expect( orderLink ).toMatchSnapshot();
	} );

	test( 'renders a dash if no order was provided', () => {
		const { container: orderLink } = renderOrder( null as any );
		expect( orderLink ).toMatchSnapshot();
	} );
} );

describe( 'OrderIdLink', () => {
	const order = {
		id: 123,
		number: 'custom-123',
		url: 'https://example.com/order/123',
	} as OrderDetails;

	test( 'renders the order ID as a link to the order', () => {
		render( <OrderIdLink order={ order } /> );

		const link = screen.getByRole( 'link', { name: '123' } );
		expect( link ).toHaveAttribute(
			'href',
			'https://example.com/order/123'
		);
		expect( screen.queryByText( 'custom-123' ) ).not.toBeInTheDocument();
	} );

	test( 'renders the fallback ID as text when there is no order', () => {
		const fallbackId = 945;

		const { container } = render(
			<OrderIdLink order={ null } fallbackId={ fallbackId } />
		);

		expect( container ).toHaveTextContent( /^945$/ );
		expect( screen.queryByRole( 'link' ) ).not.toBeInTheDocument();
	} );

	test( 'renders a dash when there is no order', () => {
		const { container } = render( <OrderIdLink order={ null } /> );

		expect( container ).toHaveTextContent( '–' );
		expect( screen.queryByRole( 'link' ) ).not.toBeInTheDocument();
	} );
} );
