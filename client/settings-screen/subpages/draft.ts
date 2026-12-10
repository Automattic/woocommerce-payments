/**
 * External dependencies
 */
import { useSyncExternalStore } from 'react';
import isEqual from 'lodash/isEqual';

type Settings = Record< string, unknown >;

/** A sub-page's unsaved edits, and whether a save of them is under way. */
export type Draft = {
	edits: Settings;
	isSaving: boolean;
};

const emptyDraft: Draft = { edits: {}, isSaving: false };

/*
 * Each sub-page keeps its draft here, apart from the saved record, as the WordPress Design System
 * "Settings Page" pattern does. A save sends a copy, and edits made meanwhile stay in the draft, so
 * they remain unsaved changes, even one back to an earlier value. The drafts last until the screen
 * is closed, so leaving a sub-page and opening it again keeps its edits and its save state.
 */
const drafts = new Map< string, Draft >();
const listeners = new Set< () => void >();

const setDraft = ( page: string, draft: Draft ) => {
	drafts.set( page, draft );
	listeners.forEach( ( listener ) => listener() );
};

const subscribe = ( listener: () => void ) => {
	listeners.add( listener );
	return () => listeners.delete( listener );
};

/**
 * Returns a sub-page's draft, and renders again when it changes.
 *
 * @param page The sub-page's entity name.
 */
export const useDraft = ( page: string ) =>
	useSyncExternalStore( subscribe, () => drafts.get( page ) ?? emptyDraft );

/**
 * Returns the edits that differ from the saved record.
 *
 * @param edits  The draft's edits.
 * @param record The saved record.
 */
export const getChanges = ( edits: Settings, record: Settings ) =>
	Object.fromEntries(
		Object.entries( edits ).filter(
			( [ key, value ] ) => ! isEqual( value, record[ key ] )
		)
	);

/**
 * Adds edits to a sub-page's draft.
 *
 * @param page  The sub-page's entity name.
 * @param edits The edits.
 */
export const editDraft = ( page: string, edits: Settings ) => {
	const draft = drafts.get( page ) ?? emptyDraft;
	setDraft( page, { ...draft, edits: { ...draft.edits, ...edits } } );
};

/**
 * Drops a sub-page's edits.
 *
 * @param page The sub-page's entity name.
 */
export const discardDraft = ( page: string ) => {
	const draft = drafts.get( page ) ?? emptyDraft;
	setDraft( page, { ...draft, edits: {} } );
};

/**
 * Saves a copy of a sub-page's changes. When the save succeeds, the edits it saved leave the draft,
 * and edits made during the save stay. When it fails, the draft keeps everything.
 *
 * @param page    The sub-page's entity name.
 * @param changes The changes to save.
 * @param save    Saves the changes.
 */
export const saveDraft = async (
	page: string,
	changes: Settings,
	save: ( changes: Settings ) => Promise< unknown >
) => {
	setDraft( page, {
		...( drafts.get( page ) ?? emptyDraft ),
		isSaving: true,
	} );
	try {
		await save( changes );
		const { edits } = drafts.get( page ) ?? emptyDraft;
		setDraft( page, {
			isSaving: false,
			edits: Object.fromEntries(
				Object.entries( edits ).filter(
					( [ key, value ] ) =>
						! ( key in changes ) ||
						! isEqual( value, changes[ key ] )
				)
			),
		} );
	} catch ( error ) {
		setDraft( page, {
			...( drafts.get( page ) ?? emptyDraft ),
			isSaving: false,
		} );
		throw error;
	}
};
