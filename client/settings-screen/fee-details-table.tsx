/**
 * External dependencies
 */
import React from 'react';
import { _x } from '@wordpress/i18n';
import { DataViews } from 'dataviews-settings-screen';
import type { Field, View } from 'dataviews-settings-screen';

/**
 * Internal dependencies
 */
import type { AdditionalMethodFee } from 'wcpay/utils/account-fees';
import './fee-details-table.scss';

const getFields = (): Field< AdditionalMethodFee >[] => [
	{
		id: 'label',
		label: _x(
			'Fee',
			'fee details table column header',
			'woocommerce-payments'
		),
		enableSorting: false,
		enableHiding: false,
	},
	{
		id: 'fee',
		label: _x(
			'Rate',
			'fee details table column header',
			'woocommerce-payments'
		),
		enableSorting: false,
		enableHiding: false,
	},
];

// No sorting, hiding or moving columns, so the column headers stay plain text.
const view: View = {
	type: 'table',
	fields: [ 'label', 'fee' ],
	layout: { enableMoving: false, density: 'compact' },
};

const noop = () => undefined;

/**
 * The additional fees of a payment method, as a table.
 *
 * DataViews is a large dependency, so `FeeDetailsPopover` loads this file only when a merchant
 * opens the fee details.
 */
const FeeDetailsTable = ( { fees }: { fees: AdditionalMethodFee[] } ) => (
	<DataViews
		data={ fees }
		fields={ getFields() }
		view={ view }
		onChangeView={ noop }
		paginationInfo={ { totalItems: fees.length, totalPages: 1 } }
		defaultLayouts={ { table: {} } }
		search={ false }
	>
		<DataViews.Layout />
	</DataViews>
);

export default FeeDetailsTable;
