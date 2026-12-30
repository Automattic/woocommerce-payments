/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { recordEvent } from 'tracks';

export const maxFileSizeInBytes = 510000;

export const isFileTooLarge = ( file: File ) => file.size > maxFileSizeInBytes;

export interface UploadedFile {
	id: string;
	filename?: string;
	type?: string;
	size?: number;
}

export const uploadFile = async ( {
	file,
	purpose,
	trackingKey,
	signal,
}: {
	file: File;
	purpose: string;
	trackingKey: string;
	signal?: AbortSignal;
} ): Promise< UploadedFile | undefined > => {
	recordEvent( 'wcpay_merchant_settings_file_upload_started', {
		type: trackingKey,
	} );

	const body = new FormData();
	body.append( 'file', file );
	body.append( 'purpose', purpose );

	try {
		const uploadedFile = await apiFetch< UploadedFile | undefined >( {
			path: '/wc/v3/payments/file',
			method: 'post',
			body,
			signal,
		} );

		recordEvent( 'wcpay_merchant_settings_file_upload_success', {
			type: trackingKey,
		} );

		return uploadedFile;
	} catch ( error ) {
		// `apiFetch` can report an abort as `AbortError` or `invalid_json`, so check the signal.
		if ( ! signal?.aborted ) {
			recordEvent( 'wcpay_merchant_settings_upload_failed', {
				message: ( error as Error | undefined )?.message,
			} );
		}
		throw error;
	}
};
