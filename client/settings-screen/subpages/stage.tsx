/**
 * External dependencies
 */
import React, { useCallback, useEffect, useRef, useState } from 'react';
import { speak } from '@wordpress/a11y';
import { Breadcrumbs, Page } from '@wordpress/admin-ui';
import { useViewportMatch } from '@wordpress/compose';
import { useEntityRecord } from '@wordpress/core-data';
import { useDispatch, useRegistry, useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { __ } from '@wordpress/i18n';
import { useNavigate, useParams } from '@wordpress/route';
import { Button, Notice, Spinner, Stack, VisuallyHidden } from '@wordpress/ui';
import { useViewConfig } from '@wordpress/views';
import { DataForm, useFormValidity } from 'dataviews-settings-screen';
import type { Field, Form, FormValidity } from 'dataviews-settings-screen';

/**
 * Internal dependencies
 */
import type { Settings } from '../shared';
import { useUnsavedChangesNavigation } from '../unsaved-changes-navigation';
import { getEntityFieldsState } from './entity-fields';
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
	const [ isReloading, setIsReloading ] = useState( wasLoaded );
	const { invalidateResolution } = useDispatch( 'core' );
	const registry = useRegistry();
	const { record, editedRecord, hasEdits, edit, save } =
		useEntityRecord< Settings >( kind, name, recordId );
	const navigate = useNavigate();
	const isNarrow = useViewportMatch( 'medium', '<' );
	const { form } = useViewConfig( { kind, name } );
	const [ notice, setNotice ] = useState< {
		status: 'success' | 'error';
		message: string;
	} >();
	const [ pendingTasks, setPendingTasks ] = useState( 0 );
	const isFieldBusy = pendingTasks > 0;
	const [ formKey, setFormKey ] = useState( 0 );
	useEffect( () => {
		const screen = window.wcpaySettingsScreen;
		if ( ! screen ) {
			return;
		}
		const setSubpageBusy = ( busy: boolean ) =>
			setPendingTasks( ( count ) =>
				Math.max( 0, count + ( busy ? 1 : -1 ) )
			);
		screen.setSubpageBusy = setSubpageBusy;
		return () => {
			if ( screen.setSubpageBusy === setSubpageBusy ) {
				delete screen.setSubpageBusy;
			}
		};
	}, [] );
	const { fields, hasFields, hasRecord, isSaving, loadError } = useSelect(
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
				isSaving: core.isSavingEntityRecord( kind, name, recordId ),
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
		if ( wasLoaded ) {
			void invalidateResolution( 'getEntityRecord', [
				kind,
				name,
				recordId,
			] );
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
			void invalidateResolution( 'getViewConfig', [
				kind,
				name,
				undefined,
			] );
			void invalidateResolution( 'getViewConfig', [ kind, name ] );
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
	const data = ( editedRecord as Settings | false ) || undefined;
	const { validity, isValid } = useFormValidity(
		data ?? {},
		data ? fields : emptyFields,
		form ?? emptyForm
	);
	const discardChanges = () => {
		if ( record ) {
			edit( record );
		}
		setNotice( undefined );
		setFormKey( ( key ) => key + 1 );
	};
	const saveSettings = async () => {
		if ( isSaving || isFieldBusy || ! hasEdits || ! isValid ) {
			return;
		}
		setNotice( undefined );
		const coreSelectors = registry.select( 'core' ) as
			| {
					getEntityRecordNonTransientEdits?: (
						...args: string[]
					) => Settings;
					getEntityRecordEdits?: ( ...args: string[] ) => Settings;
			  }
			| undefined;
		const pendingEdits =
			coreSelectors?.getEntityRecordNonTransientEdits?.(
				kind,
				name,
				recordId
			) ??
			coreSelectors?.getEntityRecordEdits?.( kind, name, recordId ) ??
			{};
		const rollback = window.wcpaySettingsScreen?.beforeSave?.[ name ]?.(
			data ?? {},
			pendingEdits
		);
		try {
			await save();
			window.wcpaySettingsScreen?.afterSave?.[ name ]?.(
				data ?? {},
				pendingEdits
			);
			void invalidateResolution( 'getEntityRecord', [
				kind,
				recordId,
				recordId,
			] );
			setNotice( {
				status: 'success',
				message: __( 'Settings saved.', 'woocommerce-payments' ),
			} );
		} catch ( error ) {
			rollback?.();
			setNotice( {
				status: 'error',
				message: getErrorMessage(
					error,
					__( 'Unable to save settings.', 'woocommerce-payments' )
				),
			} );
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
		hasEdits: () => hasEdits || isFieldBusy,
		isSaving: () => isSaving,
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
	// Wait for the status region to mount so screen readers announce loading.
	const showLoading = hasNoticeList && ! hasLoadError && ! isReady;
	const formActions = (
		<Stack direction="row" gap="sm" justify="end">
			<Button
				variant="outline"
				size="compact"
				disabled={ isSaving || ! hasEdits }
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
				loading={ isSaving }
				disabled={ isSaving || isFieldBusy || ! hasEdits || ! isValid }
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
										setNotice( undefined );
										contentRef.current?.focus();
									} }
								/>
							</Notice.Root>
						) }
					</Notice.List>
					<VisuallyHidden role="status">
						{ showLoading &&
							__( 'Loading settings…', 'woocommerce-payments' ) }
					</VisuallyHidden>
					{ ! hasLoadError && (
						<Stack direction="column" gap="lg">
							{ ! isReady && (
								<Stack direction="row" justify="center">
									<Spinner />
								</Stack>
							) }
							{ isReady && (
								<DataForm
									key={ formKey }
									data={ data }
									fields={ fields }
									form={ form }
									validity={ validity }
									onChange={ ( edits ) => {
										if ( ! isSaving ) {
											setNotice( undefined );
											edit( edits );
										}
									} }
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
