/**
 * External dependencies
 */
import React, { useEffect, useId, useRef, useState } from 'react';
import { speak } from '@wordpress/a11y';
import { DropZone } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';
import { closeSmall } from '@wordpress/icons';
import {
	Button,
	Fieldset,
	IconButton,
	Stack,
	ValidityIndicator,
} from '@wordpress/ui';

/**
 * Internal dependencies
 */
import {
	UploadedFile,
	uploadFile,
} from '../settings/express-checkout-settings/upload-file';
import type { EditProps } from './shared';
import { LogoPickerContent, UploadingRow } from './store-logo-rows';
import {
	acceptAttribute,
	getErrorMessage,
	getExtension,
	isolate,
	LogoDetails,
	readFileDetails,
	typesByMime,
	validateFiles,
} from './store-logo-utils';
import './store-logo-control.scss';

export const StoreLogoControl = ( { data, onChange }: EditProps ) => {
	const logoId = String( data.woopay_store_logo ?? '' );
	const [ uploaded, setUploaded ] = useState< {
		id: string;
		details: LogoDetails;
	} >();
	const [ uploadingFile, setUploadingFile ] = useState< File >();
	const [ error, setError ] = useState( '' );

	const fileInputRef = useRef< HTMLInputElement >( null );
	const chooseRef = useRef< HTMLButtonElement >( null );
	const uploadingRowRef = useRef< HTMLDivElement >( null );
	const abortRef = useRef< AbortController | undefined >( undefined );
	const focusChooseRef = useRef( false );

	const descriptionId = useId();
	const errorId = useId();

	const isSaving = useSelect( ( select ) => {
		const config = (
			globalThis as {
				wcpaySettingsScreenConfig?: { kind: string; recordId: string };
			}
		 ).wcpaySettingsScreenConfig;
		if ( ! config ) {
			return false;
		}
		const core = select( 'core' ) as
			| { isSavingEntityRecord?: ( ...args: string[] ) => boolean }
			| undefined;
		return Boolean(
			core?.isSavingEntityRecord?.(
				config.kind,
				`${ config.recordId }/woopay`,
				config.recordId
			)
		);
	}, [] );

	const isUploading = Boolean( uploadingFile );
	useEffect( () => {
		if ( ! isUploading ) {
			return;
		}
		window.wcpaySettingsScreen?.setSubpageBusy?.( true );
		return () => {
			window.wcpaySettingsScreen?.setSubpageBusy?.( false );
		};
	}, [ isUploading ] );

	useEffect( () => {
		if ( ! focusChooseRef.current || uploadingFile ) {
			return;
		}
		focusChooseRef.current = false;
		chooseRef.current?.focus();
	}, [ uploadingFile, logoId ] );

	useEffect( () => () => abortRef.current?.abort(), [] );

	const isJustUploaded = Boolean( logoId && uploaded?.id === logoId );
	const details = isJustUploaded ? uploaded?.details : undefined;
	const isSingleLineLogo = Boolean( logoId && ! isJustUploaded );

	const upload = async ( file: File ) => {
		abortRef.current?.abort();
		const controller = new AbortController();
		abortRef.current = controller;
		setUploadingFile( file );

		let response: UploadedFile | undefined;
		let uploadError = '';
		try {
			response = await uploadFile( {
				file,
				purpose: 'business_logo',
				trackingKey: 'woopay-store-logo',
				signal: controller.signal,
			} );
		} catch ( requestError ) {
			uploadError = getErrorMessage( requestError );
		}
		if ( controller.signal.aborted ) {
			return;
		}
		abortRef.current = undefined;

		const ownerDocument = uploadingRowRef.current?.ownerDocument;
		if (
			uploadingRowRef.current?.contains(
				ownerDocument?.activeElement ?? null
			)
		) {
			focusChooseRef.current = true;
		}
		setUploadingFile( undefined );

		const id = response?.id;
		if ( typeof id !== 'string' || ! id ) {
			const failure = sprintf(
				/* translators: %s: The name of the file that couldn't be uploaded. */
				__( 'Couldn’t upload %s.', 'woocommerce-payments' ),
				isolate( file.name )
			);
			const message = [ failure, uploadError ]
				.filter( Boolean )
				.join( ' ' );
			setError( message );
			speak( message );
			return;
		}

		const uploadedDetails = readFileDetails( response );
		setUploaded( {
			id,
			details: {
				name: uploadedDetails.name ?? file.name,
				type:
					uploadedDetails.type ??
					typesByMime[ file.type ] ??
					getExtension( file.name ),
				size: uploadedDetails.size ?? file.size,
			},
		} );
		onChange( { woopay_store_logo: id } );
		speak(
			sprintf(
				/* translators: %s: The name of the uploaded file. */
				__( '%s uploaded.', 'woocommerce-payments' ),
				file.name
			)
		);
	};

	const chooseFiles = ( files: File[] ) => {
		if ( isSaving || isUploading || ! files.length ) {
			return;
		}
		const validationError = validateFiles( files );
		if ( validationError ) {
			setError( validationError );
			return;
		}
		const [ file ] = files;
		setError( '' );
		speak(
			sprintf(
				/* translators: %s: The name of the file being uploaded. */
				__( 'Uploading %s.', 'woocommerce-payments' ),
				file.name
			)
		);
		void upload( file );
	};

	const cancelUpload = () => {
		if ( ! uploadingFile ) {
			return;
		}
		const fileName = uploadingFile.name;
		abortRef.current?.abort();
		abortRef.current = undefined;
		focusChooseRef.current = true;
		setUploadingFile( undefined );
		speak(
			sprintf(
				/* translators: %s: The name of the file whose upload was canceled. */
				__( 'Upload of %s canceled.', 'woocommerce-payments' ),
				fileName
			)
		);
	};

	const removeLogo = () => {
		if ( isSaving ) {
			return;
		}
		focusChooseRef.current = true;
		setError( '' );
		onChange( { woopay_store_logo: '' } );
		speak(
			details?.name
				? sprintf(
						/* translators: %s: The name of the removed logo file. */
						__( '%s removed.', 'woocommerce-payments' ),
						details.name
					)
				: __( 'Logo removed.', 'woocommerce-payments' )
		);
	};

	return (
		<Fieldset.Root className="wcpay-store-logo">
			<Fieldset.Legend>
				{ __( 'Checkout logo', 'woocommerce-payments' ) }
			</Fieldset.Legend>
			<input
				ref={ fileInputRef }
				type="file"
				accept={ acceptAttribute }
				hidden
				disabled={ isSaving || isUploading }
				onChange={ ( { currentTarget } ) => {
					chooseFiles( Array.from( currentTarget.files ?? [] ) );
					// Reset so choosing the same file again still triggers `onChange`.
					currentTarget.value = '';
				} }
			/>
			{ uploadingFile ? (
				<UploadingRow
					file={ uploadingFile }
					rowRef={ uploadingRowRef }
					onCancel={ cancelUpload }
				/>
			) : (
				<Stack
					direction="row"
					align={ isSingleLineLogo ? 'center' : 'flex-start' }
					gap="xs"
					className={
						isSingleLineLogo
							? 'wcpay-store-logo__surface wcpay-store-logo__surface--single'
							: 'wcpay-store-logo__surface'
					}
				>
					<Button
						ref={ chooseRef }
						variant="unstyled"
						className="wcpay-store-logo__choose"
						disabled={ isSaving }
						aria-describedby={
							error
								? `${ descriptionId } ${ errorId }`
								: descriptionId
						}
						onClick={ () => fileInputRef.current?.click() }
					>
						<LogoPickerContent
							logoId={ logoId }
							details={ details }
							isJustUploaded={ isJustUploaded }
						/>
					</Button>
					{ logoId && (
						<IconButton
							className="wcpay-store-logo__remove"
							icon={ closeSmall }
							disabled={ isSaving }
							label={
								details?.name
									? sprintf(
											/* translators: %s: The name of the logo file. */
											__(
												'Remove %s',
												'woocommerce-payments'
											),
											isolate( details.name )
										)
									: __(
											'Remove logo',
											'woocommerce-payments'
										)
							}
							variant="minimal"
							tone="neutral"
							size="small"
							onClick={ removeLogo }
						/>
					) }
				</Stack>
			) }
			{ ! isSaving && ! isUploading && (
				<DropZone
					label={ __(
						'Drop to upload as the checkout logo',
						'woocommerce-payments'
					) }
					onFilesDrop={ chooseFiles }
				/>
			) }
			<Fieldset.Description id={ descriptionId }>
				{ `${ __(
					'Upload a custom logo. Upload a horizontal image with a white' +
						' or transparent background for best results. Use a PNG or JPG' +
						' image format. Recommended width: 512 pixels minimum.',
					'woocommerce-payments'
				) } ${ __(
					'Drop an image here, or choose a file.',
					'woocommerce-payments'
				) }` }
			</Fieldset.Description>
			<div aria-live="polite" className="wcpay-store-logo__error">
				{ error && (
					<ValidityIndicator
						id={ errorId }
						type="invalid"
						message={ error }
					/>
				) }
			</div>
		</Fieldset.Root>
	);
};
