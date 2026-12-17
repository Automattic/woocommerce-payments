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
					id: 261,
					name: 'T-shirt bundle',
					extensions: {
						bundles: {
							bundled_items: [
								'bundle-child',
								'bundle-child-logo',
							],
						},
					},
				},
				{
					key: 'bundle-child',
					id: 13,
					name: 'T-shirt',
					extensions: { bundles: { bundled_by: 'bundle-parent' } },
				},
				{
					key: 'bundle-child-logo',
					id: 30,
					name: 'T-shirt with logo',
					type: 'variation',
					extensions: { bundles: { bundled_by: 'bundle-parent' } },
				},
				{
					key: 'standalone',
					id: 13,
					name: 'T-shirt',
					extensions: { bundles: [] },
				},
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
					id: 261,
					name: 'T-shirt bundle',
					extensions: {
						bundles: {
							bundled_items: [
								'bundle-child',
								'bundle-child-logo',
							],
						},
					},
				},
				{
					key: 'standalone',
					id: 13,
					name: 'T-shirt',
					extensions: { bundles: [] },
				},
			],
			totals: { total_price: '4500' },
			needs_shipping: true,
		} );
	} );
} );
