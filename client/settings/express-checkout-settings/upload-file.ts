/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { recordEvent } from 'tracks';

/** The largest file, in bytes, that the WooPay settings accept. */
export const maxFileSizeInBytes = 510000;

export const isFileTooLarge = ( file: File ) => file.size > maxFileSizeInBytes;

/** The file object that `POST /wc/v3/payments/file` returns. */
export interface UploadedFile {
	id: string;
	filename?: string;
	/** The file type, such as `png`. */
	type?: string;
	/** The size in bytes. */
	size?: number;
}

/**
 * Uploads a file for the WooPay settings and records the upload's Tracks events.
 *
 * An aborted upload rethrows the `AbortError` without recording a failure.
 */
export const uploadFile = async ( {
	file,
	purpose,
	trackingKey,
	signal,
}: {
	file: File;
	purpose: string;
	/** The `type` property of the Tracks events. */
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
		if ( ( error as Error | undefined )?.name !== 'AbortError' ) {
			recordEvent( 'wcpay_merchant_settings_upload_failed', {
				message: ( error as Error | undefined )?.message,
			} );
		}
		throw error;
	}
};
