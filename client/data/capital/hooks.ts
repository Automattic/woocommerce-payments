/** @format */

/**
 * External dependencies
 */
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { store } from './store';
import { SummaryResponse, LoansResponse } from './types';

export const useActiveLoanSummary = (): SummaryResponse =>
	useSelect( ( select ) => {
		const { getActiveLoanSummary, getActiveLoanSummaryError, isResolving } =
			select( store );

		return {
			summary: getActiveLoanSummary(),
			summaryError: getActiveLoanSummaryError(),
			isLoading: isResolving( 'getActiveLoanSummary' ),
		};
	} );

export const useLoans = (): LoansResponse =>
	useSelect( ( select ) => {
		const { getLoans, getLoansError, isResolving } = select( store );

		return {
			loans: getLoans(),
			loansError: getLoansError(),
			isLoading: isResolving( 'getLoans' ),
		};
	} );
