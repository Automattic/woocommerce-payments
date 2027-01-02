/**
 * External dependencies
 */
import React, { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { closeSmall, file as fileIcon, plus } from '@wordpress/icons';
import {
	Icon,
	IconButton,
	Progress,
	Stack,
	Text,
	VisuallyHidden,
} from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { getFileUrl } from 'wcpay/utils';
import { formatFileSize, isolate, LogoDetails } from './store-logo-utils';

const useObjectUrl = ( file: File ) => {
	const [ url, setUrl ] = useState< string >();
	useEffect( () => {
		const objectUrl = URL.createObjectURL( file );
		// The effect owns the object URL so cleanup can revoke it on change or unmount.
		// eslint-disable-next-line react-hooks/set-state-in-effect
		setUrl( objectUrl );
		return () => URL.revokeObjectURL( objectUrl );
	}, [ file ] );
	return url;
};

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
					{ /* Keep the space outside the hidden dot so the accessible name stays separated. */ }
					{ index > 0 && (
						<>
							<span aria-hidden="true"> ·</span>{ ' ' }
						</>
					) }
					{ part }
				</React.Fragment>
			) ) }
		</Text>
	);
};

export const UploadingRow = ( {
	file,
	rowRef,
	onCancel,
}: {
	file: File;
	rowRef: React.Ref< HTMLDivElement >;
	onCancel: () => void;
} ) => {
	const previewUrl = useObjectUrl( file );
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
				<Text className="wcpay-store-logo__name wcpay-store-logo__weak">
					<bdi>{ file.name }</bdi>
				</Text>
				<Progress.Root
					className="wcpay-store-logo__progress"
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
			</div>
			<IconButton
				className="wcpay-store-logo__remove"
				icon={ closeSmall }
				label={ sprintf(
					/* translators: %s: The name of the file being uploaded. */
					__( 'Cancel upload of %s', 'woocommerce-payments' ),
					isolate( file.name )
				) }
				variant="minimal"
				tone="neutral"
				size="small"
				onClick={ onCancel }
			/>
		</Stack>
	);
};

export const LogoPickerContent = ( {
	logoId,
	details,
	isJustUploaded,
}: {
	logoId: string;
	details?: LogoDetails;
	isJustUploaded: boolean;
} ) => {
	if ( ! logoId ) {
		return (
			<Stack render={ <span /> } direction="row" align="center" gap="sm">
				<span className="wcpay-store-logo__prompt-icon">
					<Icon icon={ plus } />
				</span>
				<Text className="wcpay-store-logo__prompt">
					{ __( 'Add a logo', 'woocommerce-payments' ) }
				</Text>
			</Stack>
		);
	}

	const logoName =
		details?.name ?? __( 'Current logo', 'woocommerce-payments' );
	const hasDetails = Boolean(
		details?.type || details?.size !== undefined || isJustUploaded
	);

	return (
		<>
			<VisuallyHidden render={ <span /> }>
				{ __( 'Replace', 'woocommerce-payments' ) }
			</VisuallyHidden>
			<Stack
				render={ <span /> }
				direction="row"
				align={ hasDetails ? 'flex-start' : 'center' }
				gap="md"
				className="wcpay-store-logo__summary"
			>
				<Thumbnail src={ getFileUrl( logoId ) } />
				<span className="wcpay-store-logo__text">
					<Text className="wcpay-store-logo__name">
						<bdi>{ logoName }</bdi>
					</Text>
					<FileDetails
						type={ details?.type }
						size={ details?.size }
						status={
							isJustUploaded
								? __( 'Uploaded', 'woocommerce-payments' )
								: undefined
						}
					/>
				</span>
			</Stack>
		</>
	);
};
