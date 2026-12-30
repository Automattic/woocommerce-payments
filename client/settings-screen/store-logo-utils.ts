/**
 * External dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	isFileTooLarge,
	maxFileSizeInBytes,
} from '../settings/express-checkout-settings/upload-file';

export type LogoDetails = {
	name?: string;
	type?: string;
	size?: number;
};

export const acceptAttribute = '.png,.jpg,.jpeg,image/png,image/jpeg';

const acceptedTypes = [ 'image/png', 'image/jpeg' ];
const acceptedExtensions = [ '.png', '.jpg', '.jpeg' ];
const kbInBytes = 1024;

export const typesByMime: Record< string, string > = {
	'image/png': 'png',
	'image/jpeg': 'jpg',
};

export const getExtension = ( name: string ) => {
	const index = name.lastIndexOf( '.' );
	return index > 0 ? name.slice( index ) : '';
};

const isAcceptedType = ( file: File ) =>
	acceptedTypes.includes( file.type ) ||
	acceptedExtensions.includes( getExtension( file.name ).toLowerCase() );

export const readFileDetails = ( file: unknown ): Partial< LogoDetails > => {
	const { filename, type, size } = ( file ?? {} ) as Record<
		string,
		unknown
	>;
	return {
		name: typeof filename === 'string' && filename ? filename : undefined,
		type: typeof type === 'string' && type ? type : undefined,
		size: Number.isFinite( size ) ? ( size as number ) : undefined,
	};
};

// `apiFetch` rejections can be plain REST error objects whose messages contain HTML.
export const getErrorMessage = ( error: unknown ) => {
	const message = ( error as { message?: unknown } | null )?.message;
	if ( typeof message !== 'string' ) {
		return '';
	}
	return (
		new DOMParser().parseFromString( message, 'text/html' ).body
			.textContent ?? ''
	).trim();
};

// Isolates filename direction inside plain strings (errors, labels) that cannot hold `<bdi>`.
export const isolate = ( name: string ) => `\u2068${ name }\u2069`;

const getAdminLocale = () => {
	const lang = document.documentElement.lang;
	if ( ! lang ) {
		return undefined;
	}
	try {
		return Intl.NumberFormat.supportedLocalesOf( lang )[ 0 ];
	} catch {
		return undefined;
	}
};

// Matches WordPress's `size_format()` (1 KB = 1,024 bytes); accepted logos are <= 510 KB.
export const formatFileSize = ( bytes: number ) => {
	const format = ( value: number ) =>
		value.toLocaleString( getAdminLocale(), { maximumFractionDigits: 1 } );
	if ( bytes >= kbInBytes ) {
		/* translators: %s: A file size in kilobytes. */
		return sprintf(
			__( '%s KB', 'woocommerce-payments' ),
			format( bytes / kbInBytes )
		);
	}
	/* translators: %s: A file size in bytes. */
	return sprintf( __( '%s B', 'woocommerce-payments' ), format( bytes ) );
};

export const validateFiles = ( files: File[] ): string => {
	if ( files.length > 1 ) {
		return sprintf(
			/* translators: %d: The number of files that were dropped. */
			_n(
				'Couldn’t use %d file. Choose one PNG or JPG image.',
				'Couldn’t use %d files. Choose one PNG or JPG image.',
				files.length,
				'woocommerce-payments'
			),
			files.length
		);
	}
	const [ file ] = files;
	if ( ! isAcceptedType( file ) ) {
		return sprintf(
			/* translators: %s: The name of the rejected file. */
			__(
				'Couldn’t use %s. Choose a PNG or JPG image.',
				'woocommerce-payments'
			),
			isolate( file.name )
		);
	}
	if ( isFileTooLarge( file ) ) {
		return sprintf(
			/* translators: %1$s: The name of the rejected file. %2$s: The largest file size allowed, such as "498 KB". */
			__(
				'Couldn’t use %1$s. Choose an image of %2$s or less.',
				'woocommerce-payments'
			),
			isolate( file.name ),
			formatFileSize( maxFileSizeInBytes )
		);
	}
	return '';
};
