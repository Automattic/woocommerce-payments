/** @format **/

/**
 * External dependencies
 */
import React from 'react';

/**
 * Internal dependencies
 */
import { formatStringValue } from 'utils';
import Pill from '../pill';
import transactionStatusMapping, { TransactionStatus } from './mappings';

interface TransactionStatusPillProps {
	status: TransactionStatus;
}

const TransactionStatusPill: React.FC< TransactionStatusPillProps > = ( {
	status,
} ) => {
	const mapping = transactionStatusMapping[ status ] || {};
	const message = mapping.message || formatStringValue( status );
	const type = mapping.type || 'light';

	return <Pill type={ type }>{ message }</Pill>;
};

export default TransactionStatusPill;
