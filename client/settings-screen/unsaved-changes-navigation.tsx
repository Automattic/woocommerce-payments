/**
 * External dependencies
 */
import React, { useEffect, useRef, useState } from 'react';
import { Button } from '@wordpress/components';
import { dispatch, select } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { AlertDialog } from '@wordpress/ui';

type PendingNavigation =
	{ type: 'route'; to: string } | { type: 'external'; href: string };

/**
 * Returns the in-app router path when `href` points to the WooPayments settings screen or one of
 * its sub-pages, or `null` for external/classic URLs.
 */
export const getInAppSettingsPath = (
	href: string,
	recordId: string,
	baseUrl: string = window.location.href
): string | null => {
	try {
		const target = new URL( href, baseUrl );
		const current = new URL( baseUrl );
		if ( target.origin !== current.origin ) {
			return null;
		}
		const path = target.searchParams.get( 'p' );
		if ( ! path ) {
			return null;
		}
		const prefix = `/settings/payments/${ recordId }`;
		if ( path === prefix || path.startsWith( `${ prefix }/` ) ) {
			return path;
		}
	} catch {
		return null;
	}
	return null;
};

const isModifiedClick = ( event: React.MouseEvent ): boolean =>
	event.metaKey ||
	event.ctrlKey ||
	event.shiftKey ||
	event.altKey ||
	event.button !== 0;

const getClickedAnchor = (
	event: React.MouseEvent
): HTMLAnchorElement | null => {
	if ( isModifiedClick( event ) ) {
		return null;
	}
	const anchor = ( event.target as HTMLElement | null )?.closest(
		'a[href]'
	) as HTMLAnchorElement | null;
	if ( ! anchor || anchor.target === '_blank' ) {
		return null;
	}
	return anchor;
};

/**
 * Prompts before navigation or tab close when the current page has unsaved edits, following
 * Gutenberg's Save & Submit "Unsaved changes on exit" pattern.
 */
export const useUnsavedChangesNavigation = ( {
	hasEdits,
	isSaving = () => false,
	onDiscard,
	onCancel,
	navigate,
	interceptClean = false,
	guardExternalLinks = false,
	navigateExternal = ( href: string ) => window.location.assign( href ),
}: {
	hasEdits: () => boolean;
	isSaving?: () => boolean;
	onDiscard: () => void;
	onCancel?: () => void;
	navigate: ( options: { to: string } ) => void;
	interceptClean?: boolean;
	guardExternalLinks?: boolean;
	navigateExternal?: ( href: string ) => void;
} ) => {
	const [ pendingNavigation, setPendingNavigation ] =
		useState< PendingNavigation | null >( null );
	const hasEditsRef = useRef( hasEdits );
	const isConfirmedLeaveRef = useRef( false );
	const isConfirmingRef = useRef( false );
	const wasOpenRef = useRef( false );
	const onCancelRef = useRef( onCancel );
	const returnFocusRef = useRef< HTMLElement | null >( null );

	useEffect( () => {
		hasEditsRef.current = hasEdits;
		onCancelRef.current = onCancel;
	} );

	// Restore focus after AlertDialog unmounts and clears aria-hidden from the background.
	useEffect( () => {
		const isOpen = pendingNavigation !== null;
		if ( wasOpenRef.current && ! isOpen ) {
			const wasConfirming = isConfirmingRef.current;
			isConfirmingRef.current = false;
			if ( ! wasConfirming ) {
				if ( onCancelRef.current ) {
					onCancelRef.current();
				} else if ( returnFocusRef.current?.isConnected ) {
					returnFocusRef.current.focus();
				}
			}
			returnFocusRef.current = null;
		}
		wasOpenRef.current = isOpen;
	}, [ pendingNavigation ] );

	useEffect( () => {
		const handleBeforeUnload = ( event: BeforeUnloadEvent ) => {
			if ( isConfirmedLeaveRef.current || ! hasEditsRef.current() ) {
				return;
			}
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', handleBeforeUnload );
		return () => {
			window.removeEventListener( 'beforeunload', handleBeforeUnload );
		};
	}, [] );

	const handleLinkClick = ( event: React.MouseEvent ) => {
		const saving = isSaving();
		const dirty = hasEdits();
		if ( ! saving && ! dirty && ! interceptClean ) {
			return;
		}
		const anchor = getClickedAnchor( event );
		if ( ! anchor ) {
			return;
		}
		const path = getInAppSettingsPath(
			anchor.href,
			wcpaySettingsScreenConfig.recordId
		);
		if ( saving ) {
			if ( path || guardExternalLinks ) {
				event.preventDefault();
				event.stopPropagation();
			}
			return;
		}
		if ( path ) {
			event.preventDefault();
			if ( dirty ) {
				event.stopPropagation();
				returnFocusRef.current = anchor;
				setPendingNavigation( { type: 'route', to: path } );
			} else {
				navigate( { to: path } );
			}
			return;
		}
		if ( dirty && guardExternalLinks ) {
			event.preventDefault();
			event.stopPropagation();
			returnFocusRef.current = anchor;
			setPendingNavigation( { type: 'external', href: anchor.href } );
		}
	};

	const dialog = (
		<AlertDialog.Root
			open={ pendingNavigation !== null }
			onOpenChange={ ( open ) => {
				if ( ! open ) {
					setPendingNavigation( null );
				}
			} }
			onConfirm={ () => {
				if ( isSaving() ) {
					return { close: false };
				}
				isConfirmingRef.current = true;
				onDiscard();
				if ( pendingNavigation?.type === 'route' ) {
					navigate( { to: pendingNavigation.to } );
				} else if ( pendingNavigation?.type === 'external' ) {
					isConfirmedLeaveRef.current = true;
					navigateExternal( pendingNavigation.href );
				}
			} }
		>
			<AlertDialog.Popup
				finalFocus={ false }
				intent="irreversible"
				title={ __(
					'Discard unsaved changes?',
					'woocommerce-payments'
				) }
				description={ __(
					'Your changes will be lost if you leave this page.',
					'woocommerce-payments'
				) }
				confirmButtonText={ __(
					'Discard changes',
					'woocommerce-payments'
				) }
				cancelButtonText={ __(
					'Keep editing',
					'woocommerce-payments'
				) }
			/>
		</AlertDialog.Root>
	);

	return { handleLinkClick, dialog };
};

const useFallbackNavigate =
	() =>
	( { to }: { to: string } ) => {
		const url = new URL( window.location.href );
		url.searchParams.set( 'p', to );
		window.location.assign( url.toString() );
	};

/** Navigates from the main settings page to a sub-page via `@wordpress/route`, prompting on unsaved edits. */
export const useMainPageNavigation = () => {
	const useRouteNavigate =
		window.wcpaySettingsScreen?.useNavigate ?? useFallbackNavigate;
	const navigate = useRouteNavigate();
	const { kind, recordId } = wcpaySettingsScreenConfig;

	return useUnsavedChangesNavigation( {
		interceptClean: true,
		navigate,
		isSaving: () =>
			Boolean(
				select( 'core' ).isSavingEntityRecord?.(
					kind,
					recordId,
					recordId
				)
			),
		hasEdits: () =>
			select( 'core' ).hasEditsForEntityRecord(
				kind,
				recordId,
				recordId
			),
		onDiscard: () => {
			const record = select( 'core' ).getEntityRecord(
				kind,
				recordId,
				recordId
			) as Record< string, unknown > | undefined;
			if ( record ) {
				dispatch( 'core' ).editEntityRecord(
					kind,
					recordId,
					recordId,
					record
				);
			}
		},
	} );
};

export const FraudRulesLink = () => {
	const { handleLinkClick, dialog } = useMainPageNavigation();

	return (
		<>
			<Button
				variant="secondary"
				className="wcpay-settings-screen__fraud-rules-link"
				href={ wcpaySettingsScreenConfig.fraudRulesUrl }
				aria-label={ __(
					'Configure advanced fraud protection rules',
					'woocommerce-payments'
				) }
				onClick={ handleLinkClick }
			>
				{ __( 'Configure', 'woocommerce-payments' ) }
			</Button>
			{ dialog }
		</>
	);
};
