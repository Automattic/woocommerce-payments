/** @format */

/**
 * External dependencies
 */
import { apiFetch } from '@wordpress/data-controls';
import { controls } from '@wordpress/data';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { encodePathSegment } from 'utils/path-segment';
import { ApiError } from 'wcpay/types/errors';
import { NAMESPACE } from '../constants';
import { updateFiles, updateErrorForFiles } from './actions';
import { File } from './types';

/**
 * Retrieve a single file from the files API.
 *
 * @param {string} id Identifier for specified file to retrieve.
 */
export function* getFile( id: string ): Generator< unknown > {
	try {
		const result = yield apiFetch( {
			path: `${ NAMESPACE }/file/${ encodePathSegment( id ) }/details`,
		} );
		yield updateFiles( id, result as File );
	} catch ( e ) {
		yield controls.dispatch(
			'core/notices',
			'createErrorNotice',
			__( 'Error retrieving file.', 'woocommerce-payments' )
		);
		yield updateErrorForFiles( id, e as ApiError );
	}
}
