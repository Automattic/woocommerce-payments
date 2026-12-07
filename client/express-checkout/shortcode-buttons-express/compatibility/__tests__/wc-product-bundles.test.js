describe( 'ECE product bundles compatibility', () => {
	it( 'filters out cart items that are bundled by something else', () => {
		let applyFilters;
		jest.isolateModules( () => {
			( { applyFilters } = require( '@wordpress/hooks' ) );
			require( '../wc-product-bundles' );
		} );

		const cartData = {
			items: [
				{
					key: 'bundle-parent',
					name: 'T-shirt bundle',
					extensions: {
						bundles: { bundled_items: [ 'bundle-child' ] },
					},
				},
				{
					key: 'bundle-child',
					name: 'T-shirt',
					extensions: { bundles: { bundled_by: 'bundle-parent' } },
				},
				{ key: 'standalone', name: 'Beanie' },
			],
			totals: { total_price: '4500' },
			needs_shipping: true,
		};

		expect(
			applyFilters( 'wcpay.express-checkout.map-line-items', cartData )
		).toStrictEqual( {
			items: [
				{
					key: 'bundle-parent',
					name: 'T-shirt bundle',
					extensions: {
						bundles: { bundled_items: [ 'bundle-child' ] },
					},
				},
				{ key: 'standalone', name: 'Beanie' },
			],
			totals: { total_price: '4500' },
			needs_shipping: true,
		} );
	} );
} );
