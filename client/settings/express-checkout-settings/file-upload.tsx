/** @format */
/**
 * External dependencies
 */
import React from 'react';
import { recordEvent } from 'tracks';
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { useDispatch } from '@wordpress/data';
import { useState } from '@wordpress/element';
import TrashIcon from 'gridicons/dist/trash';
import clsx from 'clsx';

/**
 * Internal dependencies
 */
import { BaseControl, Button } from '@wordpress/components';
import { FileUploadControl } from 'wcpay/components/file-upload';
import FileUploadError from 'wcpay/components/file-upload/upload-error';
import './file-upload.scss';

interface WooPayFileUploadProps {
	fieldKey: string;
	label: string;
	accept: string;
	disabled?: boolean;
	help?: string;
	purpose: string;
	fileID: string;
	updateFileID: ( id: string ) => void;
}

const WooPayFileUpload: React.FunctionComponent< WooPayFileUploadProps > = ( {
	fieldKey,
	label,
	accept,
	disabled,
	help,
	purpose,
	fileID,
	updateFileID,
} ) => {
	const [ isLoading, setLoading ] = useState( false );
	const [ uploadError, setUploadError ] = useState< boolean | string >(
		false
	);

	const { createErrorNotice } = useDispatch( 'core/notices' );

	const fileSizeExceeded = ( size: number ) => {
		const fileSizeLimitInBytes = 510000;
		if ( fileSizeLimitInBytes < size ) {
			const message = __(
				'The file you have attached is exceeding the maximum limit.',
				'woocommerce-payments'
			);
			setUploadError( message );
			speak( message, 'assertive' );
			void createErrorNotice( message, { speak: false } );

			return true;
		}
	};

	const handleFileChange = async ( key: string, file: File ) => {
		if ( ! file ) {
			return;
		}

		if ( fileSizeExceeded( file.size ) ) {
			return;
		}

		setUploadError( false );
		setLoading( true );

		recordEvent( 'wcpay_merchant_settings_file_upload_started', {
			type: key,
		} );

		const body = new FormData();
		body.append( 'file', file );
		body.append( 'purpose', purpose );

		try {
			const uploadedFile: unknown = await apiFetch( {
				path: '/wc/v3/payments/file',
				method: 'post',
				body,
			} );

			if ( uploadedFile ) {
				// Store uploaded file ID.
				updateFileID( ( uploadedFile as any ).id );
			}

			setLoading( false );
			setUploadError( false );

			recordEvent( 'wcpay_merchant_settings_file_upload_success', {
				type: key,
			} );
		} catch ( err: any ) {
			recordEvent( 'wcpay_merchant_settings_upload_failed', {
				message: err.message,
			} );

			// Remove file ID
			updateFileID( '' );

			setLoading( false );
			setUploadError( err.message || '' );

			if ( err.message ) {
				speak( err.message, 'assertive' );
			}
			// Show error notice without double-speaking alongside speak() above.
			void createErrorNotice( err.message, { speak: false } );
		}
	};

	const handleFileRemove = () => {
		updateFileID( '' );

		setLoading( false );
		setUploadError( false );
	};

	const openFileDialog = ( event: React.MouseEvent< HTMLButtonElement > ) => {
		const fileInput: HTMLInputElement | null | undefined = (
			event.target as HTMLButtonElement
		 )
			.closest( '.woopay-settings__update-store-logo' )
			?.querySelector( 'input[type="file"]' );

		fileInput?.click();
	};

	const isDone = ( ! isLoading && fileID && fileID.length > 0 ) as boolean;
	const error = ( uploadError || '' ) as string;

	return (
		<BaseControl
			id={ `form-file-upload-${ fieldKey }` }
			help={ help }
			label={ label }
			__nextHasNoMarginBottom
		>
			<div
				className={ clsx(
					'woopay-settings__update-store-logo',
					fileID && 'has-file'
				) }
			>
				<FileUploadControl
					fieldKey={ fieldKey }
					fileName={ fileID }
					isLoading={ isLoading }
					accept={ accept }
					disabled={ disabled }
					isDone={ false }
					error={ fileID ? '' : error }
					onFileChange={ handleFileChange }
					onFileRemove={ handleFileRemove }
					showPreview={ true }
					type="image"
					uploadButtonLabel={ __(
						'Upload custom logo',
						'woocommerce-payments'
					) }
				/>

				<div
					style={ {
						display: 'flex',
						alignItems: 'center',
					} }
				>
					{ isDone && (
						<>
							<Button onClick={ openFileDialog } isLink>
								{ __( 'Replace', 'woocommerce-payments' ) }
							</Button>
							<Button
								className="delete-uploaded-file-button"
								aria-label={ __(
									'Remove file',
									'woocommerce-payments'
								) }
								icon={ <TrashIcon size={ 18 } /> }
								onClick={ handleFileRemove }
							/>
						</>
					) }
				</div>
			</div>
			{ fileID && error && (
				<div className="woopay-settings__update-store-logo-error">
					<FileUploadError error={ error } />
				</div>
			) }
		</BaseControl>
	);
};

export default WooPayFileUpload;
