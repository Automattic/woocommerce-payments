/**
 * External dependencies
 */
import React, { useEffect, useId, useRef, useState } from 'react';
import type { DragEvent } from 'react';
import { flushSync } from 'react-dom';
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import { DropZone, FormFileUpload } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { closeSmall, file as fileIcon, plus } from '@wordpress/icons';
import {
	Badge,
	Button,
	Fieldset,
	Icon,
	IconButton,
	Progress,
	Stack,
	Text,
	ValidityIndicator,
	VisuallyHidden,
} from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { getFileUrl } from 'wcpay/utils';
import { encodePathSegment } from 'utils/path-segment';
import {
	isFileTooLarge,
	maxFileSizeInBytes,
	UploadedFile,
	uploadFile,
} from '../settings/express-checkout-settings/upload-file';
import type { EditProps } from './express-checkout-controls';
import './store-logo-control.scss';

/** What the field shows about the saved logo. */
type LogoDetails = {
	name: string;
	/** The file type, such as `png`. */
	type?: string;
	/** The size in bytes. */
	size?: number;
};

/** A chosen file that is still uploading, or that failed to upload. */
type PendingUpload = {
	file: File;
	status: 'uploading' | 'failed';
	/** Why the upload failed, when the request says. */
	error?: string;
};

/**
 * Reads a file object from the REST API, which this code didn't create, so each field is checked.
 *
 * @param file The response of `POST /file` or `GET /file/{id}/details`.
 */
const toLogoDetails = ( file: unknown ): LogoDetails | undefined => {
	const { filename, type, size } = ( file ?? {} ) as Record<
		string,
		unknown
	>;
	if ( typeof filename !== 'string' || ! filename ) {
		return undefined;
	}
	return {
		name: filename,
		type: typeof type === 'string' && type ? type : undefined,
		size: Number.isFinite( size ) ? ( size as number ) : undefined,
	};
};

/**
 * Returns the reason a request failed, or an empty string when it gives none. A rejected `apiFetch`
 * can be an `Error`, a REST error object or something else, and its message can contain HTML.
 *
 * @param error The rejection.
 */
const getErrorMessage = ( error: unknown ) => {
	const message = ( error as { message?: unknown } | null )?.message;
	if ( typeof message !== 'string' ) {
		return '';
	}
	return (
		new DOMParser().parseFromString( message, 'text/html' ).body
			.textContent ?? ''
	).trim();
};

const acceptedTypes = [ 'image/png', 'image/jpeg' ];
const acceptedExtensions = [ '.png', '.jpg', '.jpeg' ];

/**
 * Returns the extension of a filename, including the dot, or an empty string.
 *
 * @param name The filename.
 */
const getExtension = ( name: string ) => {
	const index = name.lastIndexOf( '.' );
	return index > 0 ? name.slice( index ) : '';
};

/**
 * `accept` only filters the picker, and allows both the extension and the MIME type, so the
 * handler checks both too.
 *
 * @param file The chosen file.
 */
const isAcceptedType = ( file: File ) =>
	acceptedTypes.includes( file.type ) ||
	acceptedExtensions.includes( getExtension( file.name ).toLowerCase() );

/**
 * Isolates a filename's direction inside a string that is shown, such as an error or a button's
 * label in its tooltip, which can't hold a `<bdi>`.
 *
 * @param name The filename.
 */
const isolate = ( name: string ) => `\u2068${ name }\u2069`;

/**
 * Returns the language of the admin page, so numbers match the rest of the screen, or `undefined`
 * for the browser's language when the page doesn't name a supported one.
 */
const getAdminLocale = () => {
	try {
		return Intl.NumberFormat.supportedLocalesOf(
			document.documentElement.lang
		)[ 0 ];
	} catch {
		// An empty or malformed `lang` attribute isn't a language tag.
		return undefined;
	}
};

const kbInBytes = 1024;
const mbInBytes = 1024 * kbInBytes;

/**
 * Formats a size in bytes, such as "812 KB". Like WordPress's `size_format()`, a kilobyte is
 * 1,024 bytes.
 *
 * @param bytes The size of the file.
 */
const formatFileSize = ( bytes: number ) => {
	const format = ( value: number ) =>
		value.toLocaleString( getAdminLocale(), { maximumFractionDigits: 1 } );
	if ( bytes >= mbInBytes ) {
		/* translators: %s: A file size in megabytes. */
		return sprintf(
			__( '%s MB', 'woocommerce-payments' ),
			format( bytes / mbInBytes )
		);
	}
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

/**
 * Stops a file dropped beside the drop area from opening in the browser tab.
 *
 * @param event The drag event.
 */
const preventFileNavigation = ( event: DragEvent< HTMLFieldSetElement > ) => {
	if ( event.dataTransfer.types.includes( 'Files' ) ) {
		event.preventDefault();
	}
};

/**
 * Returns a URL that shows a chosen file, and revokes it when the file changes.
 *
 * @param file The chosen file.
 */
const useObjectUrl = ( file: File ) => {
	const [ url, setUrl ] = useState< string >();
	useEffect( () => {
		const objectUrl = URL.createObjectURL( file );
		// The effect owns the URL, so it can revoke it when the file changes or the row goes away.
		// eslint-disable-next-line react-hooks/set-state-in-effect
		setUrl( objectUrl );
		return () => URL.revokeObjectURL( objectUrl );
	}, [ file ] );
	return url;
};

/** An image thumbnail, or a file icon when the image can't be shown. */
const Thumbnail = ( { src }: { src?: string } ) => {
	const [ failedSrc, setFailedSrc ] = useState< string >();
	return (
		<span className="wcpay-store-logo__thumbnail">
			{ src && src !== failedSrc ? (
				<img src={ src } alt="" onError={ () => setFailedSrc( src ) } />
			) : (
				<Icon icon={ fileIcon } />
			) }
		</span>
	);
};

/** The file type and size, such as "PNG · 12 KB", then an optional status. */
const FileDetails = ( {
	type,
	size,
	status,
}: {
	type?: string;
	size?: number;
	status?: string;
} ) => {
	const parts = [
		type?.replace( /^\./, '' ).toUpperCase(),
		size === undefined ? undefined : formatFileSize( size ),
		status,
	].filter( Boolean );
	if ( ! parts.length ) {
		return null;
	}
	return (
		<Text variant="body-sm" className="wcpay-store-logo__weak">
			{ parts.map( ( part, index ) => (
				<React.Fragment key={ index }>
					{ index > 0 && <span aria-hidden="true"> · </span> }
					{ part }
				</React.Fragment>
			) ) }
		</Text>
	);
};

/**
 * A row for a file that is uploading or failed to upload. While it uploads, a progress bar takes
 * the place of its type and size, and its remove button cancels the upload.
 */
const PendingFile = ( {
	pending: { file, status, error },
	rowRef,
	removeRef,
	onRetry,
	onRemove,
}: {
	pending: PendingUpload;
	rowRef: React.Ref< HTMLDivElement >;
	removeRef: React.Ref< HTMLButtonElement >;
	onRetry: () => void;
	onRemove: () => void;
} ) => {
	const previewUrl = useObjectUrl( file );
	const isUploading = status === 'uploading';
	return (
		<Stack
			ref={ rowRef }
			direction="row"
			align="flex-start"
			gap="md"
			className="wcpay-store-logo__surface wcpay-store-logo__row"
		>
			<Thumbnail src={ previewUrl } />
			<div className="wcpay-store-logo__text">
				<Text
					className={
						isUploading
							? 'wcpay-store-logo__name wcpay-store-logo__weak'
							: 'wcpay-store-logo__name'
					}
				>
					<bdi>{ file.name }</bdi>
				</Text>
				<div className="wcpay-store-logo__trailing">
					{ isUploading ? (
						<Progress.Root
							className="wcpay-store-logo__progress"
							// The request doesn't report its progress.
							value={ null }
							aria-label={ sprintf(
								/* translators: %s: The name of the file being uploaded. */
								__( 'Uploading %s', 'woocommerce-payments' ),
								file.name
							) }
						>
							<Progress.Track>
								<Progress.Indicator />
							</Progress.Track>
						</Progress.Root>
					) : (
						<>
							<Badge intent="high">
								{ __(
									'Couldn’t upload',
									'woocommerce-payments'
								) }
							</Badge>
							<Button
								variant="minimal"
								tone="neutral"
								size="small"
								onClick={ onRetry }
							>
								{ __( 'Retry', 'woocommerce-payments' ) }
							</Button>
						</>
					) }
				</div>
				{ error && <Text variant="body-sm">{ error }</Text> }
			</div>
			<IconButton
				ref={ removeRef }
				className="wcpay-store-logo__remove"
				icon={ closeSmall }
				label={ sprintf(
					isUploading
						? /* translators: %s: The name of the file being uploaded. */
							__( 'Cancel upload of %s', 'woocommerce-payments' )
						: /* translators: %s: The name of the file that couldn't be uploaded. */
							__(
								'Dismiss failed upload of %s',
								'woocommerce-payments'
							),
					isolate( file.name )
				) }
				variant="minimal"
				tone="neutral"
				size="small"
				onClick={ onRemove }
			/>
		</Stack>
	);
};

/**
 * The WooPay checkout logo, following the WordPress Design System "Selecting local files" pattern:
 * a drop area that uploads the logo as soon as it is chosen, and shows the upload's status.
 */
export const StoreLogoControl = ( { data, onChange }: EditProps ) => {
	const savedLogoId = String( data.woopay_store_logo ?? '' );
	// A logo ID, or `''` after a removal, that the form hasn't taken yet. The form ignores edits while
	// the settings save, and an upload can finish during a save, so the field keeps the value and
	// shows it until the form's value has it.
	const [ pendingLogoId, setPendingLogoId ] = useState< string >();
	if ( pendingLogoId !== undefined && pendingLogoId === savedLogoId ) {
		setPendingLogoId( undefined );
	}
	const logoId = pendingLogoId ?? savedLogoId;
	const [ detailsById, setDetailsById ] = useState<
		Record< string, LogoDetails >
	>( {} );
	const [ uploadedId, setUploadedId ] = useState< string >();
	const [ pending, setPending ] = useState< PendingUpload >();
	const [ error, setError ] = useState( '' );
	const chooseRef = useRef< HTMLButtonElement >( null );
	const pendingRowRef = useRef< HTMLDivElement >( null );
	const pendingRemoveRef = useRef< HTMLButtonElement >( null );
	const abortRef = useRef< AbortController | undefined >( undefined );
	const descriptionId = useId();
	const errorId = useId();

	const details = detailsById[ logoId ];
	const hasDetails = details !== undefined;

	// A saved logo has only its ID, so ask for its name, type and size.
	useEffect( () => {
		if ( ! logoId || hasDetails ) {
			return;
		}
		let isCurrent = true;
		let path: string;
		try {
			path = `/wc/v3/payments/file/${ encodePathSegment(
				logoId
			) }/details`;
		} catch {
			// An ID that can't be a path segment has no details to ask for. The field shows the
			// thumbnail with a generic name, as it does while the details load.
			return;
		}
		apiFetch( { path } )
			.then( ( file ) => {
				const fileDetails = toLogoDetails( file );
				if ( isCurrent && fileDetails ) {
					setDetailsById( ( current ) => ( {
						...current,
						[ logoId ]: fileDetails,
					} ) );
				}
			} )
			// The details only name the logo. Without them, the field keeps the generic name.
			.catch( () => undefined );
		return () => {
			isCurrent = false;
		};
	}, [ logoId, hasDetails ] );

	// Stop a running upload when the field goes away.
	useEffect( () => () => abortRef.current?.abort(), [] );

	// The form passes a new `onChange` after each render, so this tries again until the form takes it.
	useEffect( () => {
		if ( pendingLogoId !== undefined && pendingLogoId !== savedLogoId ) {
			onChange( { woopay_store_logo: pendingLogoId } );
		}
	}, [ pendingLogoId, savedLogoId, onChange ] );

	const upload = async ( file: File ) => {
		abortRef.current?.abort();
		const controller = new AbortController();
		abortRef.current = controller;
		setPending( { file, status: 'uploading' } );

		let uploaded: UploadedFile | undefined;
		let uploadError = '';
		try {
			uploaded = await uploadFile( {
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

		const id = uploaded?.id;
		if ( typeof id !== 'string' || ! id ) {
			// Keep the previous logo, so a failed upload loses nothing.
			setPending( { file, status: 'failed', error: uploadError } );
			const failure = sprintf(
				/* translators: %s: The name of the file that couldn't be uploaded. */
				__( 'Couldn’t upload %s.', 'woocommerce-payments' ),
				file.name
			);
			speak(
				[
					failure,
					uploadError,
					__(
						'Select “Retry” to try again.',
						'woocommerce-payments'
					),
				]
					.filter( Boolean )
					.join( ' ' )
			);
			return;
		}

		const ownerDocument = pendingRowRef.current?.ownerDocument;
		const hadFocus = !! pendingRowRef.current?.contains(
			ownerDocument?.activeElement ?? null
		);
		// The row goes away. When it had focus, move focus to the picker button, after it shows
		// the new logo.
		flushSync( () => {
			setPending( undefined );
			setUploadedId( id );
			setDetailsById( ( current ) => ( {
				...current,
				[ id ]: toLogoDetails( uploaded ) ?? {
					name: file.name,
					type: getExtension( file.name ),
					size: file.size,
				},
			} ) );
			setPendingLogoId( id );
		} );
		if ( hadFocus ) {
			chooseRef.current?.focus();
		}
		speak(
			sprintf(
				/* translators: %s: The name of the uploaded file. */
				__( '%s uploaded.', 'woocommerce-payments' ),
				file.name
			)
		);
	};

	const chooseFiles = ( files: File[] ) => {
		if ( ! files.length ) {
			return;
		}
		if ( files.length > 1 ) {
			setError(
				sprintf(
					/* translators: %d: The number of files that were dropped. */
					_n(
						'Couldn’t use %d file. Choose one PNG or JPG image.',
						'Couldn’t use %d files. Choose one PNG or JPG image.',
						files.length,
						'woocommerce-payments'
					),
					files.length
				)
			);
			return;
		}
		const [ file ] = files;
		if ( ! isAcceptedType( file ) ) {
			setError(
				sprintf(
					/* translators: %s: The name of the rejected file. */
					__(
						'Couldn’t use %s. Choose a PNG or JPG image.',
						'woocommerce-payments'
					),
					isolate( file.name )
				)
			);
			return;
		}
		if ( isFileTooLarge( file ) ) {
			setError(
				sprintf(
					/* translators: %1$s: The name of the rejected file. %2$s: The largest file size allowed, such as "498 KB". */
					__(
						'Couldn’t use %1$s. Choose an image of %2$s or less.',
						'woocommerce-payments'
					),
					isolate( file.name ),
					formatFileSize( maxFileSizeInBytes )
				)
			);
			return;
		}
		setError( '' );
		speak(
			sprintf(
				/* translators: %s: The name of the file being uploaded. */
				__( 'Uploading %s.', 'woocommerce-payments' ),
				file.name
			)
		);
		upload( file );
	};

	const retry = ( file: File ) => {
		// "Retry" goes away, so move focus to the row's remove button, which now cancels the
		// upload. Render the change first, so the button has its new name when it gets focus.
		flushSync( () => setPending( { file, status: 'uploading' } ) );
		pendingRemoveRef.current?.focus();
		speak(
			sprintf(
				/* translators: %s: The name of the file being uploaded. */
				__( 'Uploading %s again.', 'woocommerce-payments' ),
				file.name
			)
		);
		upload( file );
	};

	const removePending = ( { file, status }: PendingUpload ) => {
		abortRef.current?.abort();
		abortRef.current = undefined;
		flushSync( () => setPending( undefined ) );
		chooseRef.current?.focus();
		speak(
			sprintf(
				status === 'uploading'
					? /* translators: %s: The name of the file whose upload was canceled. */
						__( 'Upload of %s canceled.', 'woocommerce-payments' )
					: /* translators: %s: The name of the file that couldn't be uploaded. */
						__(
							'Failed upload of %s dismissed.',
							'woocommerce-payments'
						),
				file.name
			)
		);
	};

	const removeLogo = () => {
		// Removing the logo only clears the setting. It doesn't delete the uploaded file.
		flushSync( () => {
			setError( '' );
			setPendingLogoId( '' );
		} );
		chooseRef.current?.focus();
		speak(
			details
				? sprintf(
						/* translators: %s: The name of the removed logo file. */
						__( '%s removed.', 'woocommerce-payments' ),
						details.name
					)
				: __( 'Logo removed.', 'woocommerce-payments' )
		);
	};

	const logoName =
		details?.name ?? __( 'Current logo', 'woocommerce-payments' );

	return (
		<Fieldset.Root
			// The drop target covers the whole field, so the overlay has room for its icon and
			// label, and a file dropped on the legend or description doesn't open in the tab.
			className="wcpay-store-logo"
			onDragOver={ preventFileNavigation }
			onDrop={ ( event ) => {
				// `DropZone` stays hidden while a drag also carries HTML, such as an image dragged from a
				// web page, so the drop lands here. A drop on its overlay is already handled.
				if (
					event.dataTransfer.types.includes( 'Files' ) &&
					! event.nativeEvent.defaultPrevented
				) {
					chooseFiles( Array.from( event.dataTransfer.files ) );
				}
				preventFileNavigation( event );
			} }
		>
			<Fieldset.Legend>
				{ __( 'Checkout logo', 'woocommerce-payments' ) }
			</Fieldset.Legend>
			<Stack direction="column" gap="sm">
				{ pending && (
					<PendingFile
						pending={ pending }
						rowRef={ pendingRowRef }
						removeRef={ pendingRemoveRef }
						onRetry={ () => retry( pending.file ) }
						onRemove={ () => removePending( pending ) }
					/>
				) }
				<FormFileUpload
					accept=".png,.jpg,.jpeg,image/png,image/jpeg"
					onChange={ ( { currentTarget } ) => {
						chooseFiles( Array.from( currentTarget.files ?? [] ) );
						// Clear the input, so choosing the same file again fires another change.
						currentTarget.value = '';
					} }
					render={ ( { openFileDialog } ) => (
						<Stack
							direction="row"
							align="flex-start"
							gap="xs"
							className="wcpay-store-logo__surface"
						>
							<Button
								ref={ chooseRef }
								variant="unstyled"
								className="wcpay-store-logo__choose"
								aria-describedby={
									error
										? `${ descriptionId } ${ errorId }`
										: descriptionId
								}
								onClick={ openFileDialog }
							>
								{ logoId ? (
									<>
										{ /* The name starts with the action. The rest comes from the visible text. */ }
										<VisuallyHidden render={ <span /> }>
											{ __(
												'Replace',
												'woocommerce-payments'
											) }
										</VisuallyHidden>
										<Stack
											render={ <span /> }
											direction="row"
											align="flex-start"
											gap="md"
											className="wcpay-store-logo__summary"
										>
											<Thumbnail
												src={ getFileUrl( logoId ) }
											/>
											<span className="wcpay-store-logo__text">
												<Text className="wcpay-store-logo__name">
													<bdi>{ logoName }</bdi>
												</Text>
												<FileDetails
													type={ details?.type }
													size={ details?.size }
													status={
														uploadedId === logoId
															? __(
																	'Uploaded',
																	'woocommerce-payments'
																)
															: undefined
													}
												/>
											</span>
										</Stack>
									</>
								) : (
									<Stack
										render={ <span /> }
										direction="row"
										align="center"
										gap="sm"
									>
										<span className="wcpay-store-logo__prompt-icon">
											<Icon icon={ plus } />
										</span>
										<Text className="wcpay-store-logo__prompt">
											{ __(
												'Add a logo',
												'woocommerce-payments'
											) }
										</Text>
									</Stack>
								) }
							</Button>
							{ logoId && (
								<IconButton
									className="wcpay-store-logo__remove"
									icon={ closeSmall }
									label={
										details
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
				/>
			</Stack>
			<DropZone
				label={ __(
					'Drop to upload as the checkout logo',
					'woocommerce-payments'
				) }
				onFilesDrop={ chooseFiles }
			/>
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
			{ /* The live region stays mounted, so a new message is announced. */ }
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
