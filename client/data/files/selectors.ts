/** @format */

/**
 * Internal dependencies
 */
import { State } from 'wcpay/data/types';
import { File } from './types';
import { ApiError } from 'wcpay/types/errors';

const emptyFile = {} as File;
const emptyError = {} as ApiError;

export const getFile = ( { files }: State, id: string ): File => {
	const file = files?.[ id ];

	return file?.data || emptyFile;
};

export const getFileError = ( { files }: State, id: string ): ApiError => {
	const file = files?.[ id ];

	return file?.error || emptyError;
};
