/**
 * External dependencies
 */
import React, { useCallback, useEffect, useRef, useState } from 'react';
import { speak } from '@wordpress/a11y';
import { Breadcrumbs, Page } from '@wordpress/admin-ui';
import { Spinner, VisuallyHidden } from '@wordpress/components';
import { useViewportMatch } from '@wordpress/compose';
import { useEntityRecord } from '@wordpress/core-data';
import { useDispatch, useRegistry, useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { __ } from '@wordpress/i18n';
import { useNavigate, useParams } from '@wordpress/route';
import { Button, Notice, Stack } from '@wordpress/ui';
import { useViewConfig } from '@wordpress/views';
import { DataForm, useFormValidity } from 'dataviews-settings-screen';
import type { Field, Form, FormValidity } from 'dataviews-settings-screen';

/**
 * Internal dependencies
 */
import type { Settings } from '../shared';
import { useUnsavedChangesNavigation } from '../unsaved-changes-navigation';
import { getEntityFieldsState } from './entity-fields';
import { Draft, draftStoreName, DraftActions, getChanges } from './draft';
import { getCrumbs, getSubPage, SubPage } from './pages';

const emptyForm: Form = { fields: [] };
const emptyFields: Field< Settings >[] = [];

/**
 * Use REST error messages without assuming requests reject with Error instances.
 */
const getErrorMessage = ( error: unknown, fallback: string ): string =>
	typeof error === 'object' &&
	error !== null &&
	'message' in error &&
	typeof error.message === 'string' &&
	error.message !== ''
		? error.message
		: fallback;

const getFirstValidationError = ( validity: FormValidity ): string | null => {
	if ( ! validity ) {
		return null;
	}
	for ( const fieldValidity of Object.values( validity ) ) {
		if ( ! fieldValidity || typeof fieldValidity !== 'object' ) {
			continue;
		}
		if (
			'children' in fieldValidity &&
			fieldValidity.children &&
			typeof fieldValidity.children === 'object'
		) {
			const nestedError = getFirstValidationError(
				fieldValidity.children as FormValidity
			);
			if ( nestedError ) {
				return nestedError;
			}
		}
		for ( const [ key, result ] of Object.entries( fieldValidity ) ) {
			if ( key === 'children' ) {
				continue;
			}
			if (
				result &&
				typeof result === 'object' &&
				'type' in result &&
				result.type === 'invalid' &&
				'message' in result &&
				typeof result.message === 'string' &&
				result.message !== ''
			) {
				return result.message;
			}
		}
	}
	return null;
};

/**
 * Render and save one sub-page, the same way WooCommerce renders the main page.
 *
 * Each page is its own entity, so Save and Discard only cover this page's fields. Every page reads
 * the same settings record, so this page reloads it when it opens again and has the main page
 * reload it after a save.
 */
function SubPageForm( { page }: { page: SubPage } ) {
	const { kind, recordId } = wcpaySettingsScreenConfig;
	const { name, label } = page;
	const wasLoaded = useSelect(
		( select ) =>
			select( 'core' ).hasFinishedResolution( 'getEntityRecord', [
				kind,
				name,
				recordId,
			] ),
		// Only whether it was loaded when the page opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[]
	);
	const wasSaving = useSelect(
		( select ) =>
			( select( draftStoreName ).getDraft( name ) as Draft ).isSaving,
		// Only whether a save was already running when the page opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[]
	);
	// Skip the reopen reload while a save holds core-data's exclusive record lock; the save will update the record.
	const shouldReloadOnOpen = wasLoaded && ! wasSaving;
	const hadViewConfigError = useSelect(
		( select ) => {
			const core = select( 'core' );
			return Boolean(
				core.getResolutionError( 'getViewConfig', [
					kind,
					name,
					undefined,
				] ) ??
				core.getResolutionError( 'getViewConfig', [ kind, name ] )
			);
		},
		// Only whether the layout failed before reopening the page.
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[]
	);
	const [ isReloading, setIsReloading ] = useState( shouldReloadOnOpen );
	const { invalidateResolution, saveEntityRecord } = useDispatch( 'core' );
	const registry = useRegistry();
	const { record } = useEntityRecord< Settings >( kind, name, recordId );
	const draft: Draft = useSelect(
		( select ) => select( draftStoreName ).getDraft( name ),
		[ name ]
	);
	const {
		editDraft,
		reconcileDraft,
		discardDraft,
		setDraftSaving,
		finishDraftSave,
		setDraftNotice,
	} = useDispatch( draftStoreName ) as unknown as DraftActions;
	const navigate = useNavigate();
	const isNarrow = useViewportMatch( 'medium', '<' );
	const { form } = useViewConfig( { kind, name } );
	// Discarding mounts the fields again, so work a field started, such as an upload, stops with it.
	const [ formKey, setFormKey ] = useState( 0 );
	const { fields, hasFields, hasRecord, loadError } = useSelect(
		( select ) => {
			const core = select( 'core' );
			const editor = select( editorStore );
			const fieldsState = getEntityFieldsState( editor, kind, name );
			const viewConfigError =
				core.getResolutionError( 'getViewConfig', [
					kind,
					name,
					undefined,
				] ) ??
				core.getResolutionError( 'getViewConfig', [ kind, name ] );
			return {
				fields: fieldsState.fields,
				hasFields: fieldsState.hasLoaded,
				hasRecord: core.hasFinishedResolution( 'getEntityRecord', [
					kind,
					name,
					recordId,
				] ),
				loadError:
					core.getResolutionError( 'getEntityRecord', [
						kind,
						name,
						recordId,
					] ) ??
					viewConfigError ??
					fieldsState.error,
			};
		},
		[ kind, name, recordId ]
	);
	useEffect( () => {
		let cancelled = false;
		const coreResolveSelect = (
			registry as unknown as {
				resolveSelect?: ( store: string ) => {
					getEntityRecord?: (
						...args: string[]
					) => Promise< unknown >;
					getViewConfig?: (
						...args: ( string | undefined )[]
					) => Promise< unknown >;
				};
			}
		 ).resolveSelect?.( 'core' );
		if ( shouldReloadOnOpen ) {
			invalidateResolution( 'getEntityRecord', [ kind, name, recordId ] );
			Promise.resolve(
				coreResolveSelect?.getEntityRecord?.( kind, name, recordId )
			)
				.catch( () => undefined )
				.finally( () => {
					if ( ! cancelled ) {
						setIsReloading( false );
					}
				} );
		}
		if ( hadViewConfigError ) {
			invalidateResolution( 'getViewConfig', [ kind, name, undefined ] );
			invalidateResolution( 'getViewConfig', [ kind, name ] );
			Promise.resolve(
				coreResolveSelect?.getViewConfig?.( kind, name, undefined )
			).catch( () => undefined );
		}
		return () => {
			cancelled = true;
		};
		// Only when the page opens, after subscriptions attach so reload starts reliably on Back/reopen.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );
	// The record is `false` until it loads. Validate without fields until then, so their getters never read it.
	const savedRecord = ( record as Settings | false ) || undefined;
	const data = savedRecord && { ...savedRecord, ...draft.edits };
	const changes = savedRecord ? getChanges( draft.edits, savedRecord ) : {};
	const hasEdits = Object.keys( changes ).length > 0;
	const isBusy = draft.isSaving;
	// The message belongs to the page, so one that arrives after the page closed shows when it opens again.
	const { notice } = draft;
	// The draft keeps only edits that differ from the saved record, except during a save, which is
	// about to change it. This applies the rule again whenever the record or the save changes, such
	// as after a save that succeeds or fails, or a reload.
	useEffect( () => {
		if ( savedRecord && ! isBusy ) {
			reconcileDraft( name, savedRecord );
		}
	}, [ savedRecord, isBusy, name, reconcileDraft ] );
	const { validity, isValid } = useFormValidity(
		data ?? {},
		data ? fields : emptyFields,
		form ?? emptyForm
	);
	const discardChanges = () => {
		discardDraft( name );
		setFormKey( ( key ) => key + 1 );
	};
	// A field can call this long after it rendered, such as when an upload finishes, so it reads the
	// saved record as it is now.
	const editSettings = ( edits: Settings ) => {
		const current = registry
			.select( 'core' )
			.getEntityRecord( kind, name, recordId ) as Settings | undefined;
		if ( current ) {
			editDraft( name, edits, current );
		}
	};
	const saveSettings = async () => {
		if ( isBusy || ! hasEdits || ! isValid ) {
			return;
		}
		const rollback = window.wcpaySettingsScreen?.beforeSave?.[ name ]?.(
			data ?? {},
			changes
		);
		setDraftSaving( name, true );
		try {
			// A copy of the changes: edits made during the save stay in the draft.
			await saveEntityRecord(
				kind,
				name,
				{ id: recordId, ...changes },
				{ throwOnError: true }
			);
			window.wcpaySettingsScreen?.afterSave?.[ name ]?.(
				data ?? {},
				changes
			);
			invalidateResolution( 'getEntityRecord', [
				kind,
				recordId,
				recordId,
			] );
			setDraftNotice( name, {
				status: 'success',
				message: __( 'Settings saved.', 'woocommerce-payments' ),
			} );
			finishDraftSave( name, changes );
		} catch ( error ) {
			rollback?.();
			setDraftNotice( name, {
				status: 'error',
				message: getErrorMessage(
					error,
					__( 'Unable to save settings.', 'woocommerce-payments' )
				),
			} );
			setDraftSaving( name, false );
		}
		// The page may have closed during the save, so apply the draft's rule here too, with the
		// saved record as it is now.
		const current = registry
			.select( 'core' )
			.getEntityRecord( kind, name, recordId ) as Settings | undefined;
		if ( current ) {
			reconcileDraft( name, current );
		}
	};
	const contentRef = useRef< HTMLDivElement >( null );
	useEffect( () => {
		contentRef.current?.focus();
	}, [] );

	const {
		handleLinkClick: handleBreadcrumbClickCapture,
		dialog: unsavedChangesDialog,
	} = useUnsavedChangesNavigation( {
		hasEdits: () => hasEdits,
		isSaving: () => isBusy,
		onDiscard: discardChanges,
		navigate,
		guardExternalLinks: true,
	} );
	const hasLoadError = !! loadError;
	const isReady =
		! isReloading &&
		! hasLoadError &&
		hasRecord &&
		!! data &&
		!! form &&
		hasFields;
	// Notice.List announces only the notices added after it mounts, so notices wait for the list.
	// A load error that is already cached when the page opens is then announced too.
	const [ hasNoticeList, setHasNoticeList ] = useState( false );
	const noticeListRef = useCallback( ( list: HTMLDivElement | null ) => {
		setHasNoticeList( !! list );
	}, [] );
	const showLoadError = hasNoticeList && hasLoadError;
	const showNotice = hasNoticeList && !! notice;
	const validationError =
		isReady && hasEdits && ! isValid
			? getFirstValidationError( validity )
			: null;
	const showValidationError = hasNoticeList && !! validationError;
	const formActions = (
		<Stack direction="row" gap="sm" justify="end">
			<Button
				variant="outline"
				size="compact"
				disabled={ isBusy || ! hasEdits }
				onClick={ () => {
					discardChanges();
					speak(
						__( 'Changes discarded.', 'woocommerce-payments' ),
						'polite'
					);
				} }
			>
				{ __( 'Discard changes', 'woocommerce-payments' ) }
			</Button>
			<Button
				variant="solid"
				size="compact"
				loading={ isBusy }
				disabled={ isBusy || ! hasEdits || ! isValid }
				onClick={ () => void saveSettings() }
			>
				{ __( 'Save changes', 'woocommerce-payments' ) }
			</Button>
		</Stack>
	);
	return (
		<>
			<Page
				ariaLabel={ label }
				breadcrumbs={
					<div onClickCapture={ handleBreadcrumbClickCapture }>
						<Breadcrumbs
							items={ getCrumbs( page, window.location.href ) }
						/>
					</div>
				}
				showSidebarToggle={ false }
				hasPadding
				// The Page header doesn't wrap its actions, so they move below the form on small screens.
				actions={ isReady && ! isNarrow ? formActions : undefined }
			>
				<Stack
					ref={ contentRef }
					tabIndex={ -1 }
					direction="column"
					// The list stays mounted to announce notices, so the gap only applies while one shows.
					gap={
						showLoadError || showNotice || showValidationError
							? 'lg'
							: undefined
					}
					className="wcpay-settings-screen__subpage"
				>
					<Notice.List ref={ noticeListRef }>
						{ showLoadError && (
							<Notice.Root intent="error" politeness="assertive">
								<Notice.Description>
									{ getErrorMessage(
										loadError,
										__(
											'Unable to load settings.',
											'woocommerce-payments'
										)
									) }
								</Notice.Description>
							</Notice.Root>
						) }
						{ showValidationError && (
							<Notice.Root intent="error" politeness="polite">
								<Notice.Description>
									{ validationError }
								</Notice.Description>
							</Notice.Root>
						) }
						{ showNotice && (
							<Notice.Root
								intent={ notice.status }
								politeness={
									notice.status === 'error'
										? 'assertive'
										: 'polite'
								}
							>
								<Notice.Description>
									{ notice.message }
								</Notice.Description>
								<Notice.CloseIconButton
									onClick={ () => {
										setDraftNotice( name, undefined );
										contentRef.current?.focus();
									} }
								/>
							</Notice.Root>
						) }
					</Notice.List>
					{ ! hasLoadError && (
						<Stack direction="column" gap="lg">
							{ ! isReady && (
								<Stack
									direction="row"
									justify="center"
									role="status"
								>
									<Spinner />
									<VisuallyHidden>
										{ __(
											'Loading settings…',
											'woocommerce-payments'
										) }
									</VisuallyHidden>
								</Stack>
							) }
							{ isReady && (
								<DataForm
									key={ formKey }
									data={ data }
									fields={ fields }
									form={ form }
									validity={ validity }
									onChange={ editSettings }
								/>
							) }
							{ isReady && isNarrow && formActions }
						</Stack>
					) }
				</Stack>
			</Page>
			{ unsavedChangesDialog }
		</>
	);
}

/**
 * Show the WooPayments sub-page whose path matches the route.
 */
function SubPageStage() {
	const { subpage }: { subpage?: string } = useParams( { strict: false } );
	const page = getSubPage( subpage );
	return page ? <SubPageForm key={ page.name } page={ page } /> : null;
}

export const stage = SubPageStage;
