/**
 * External dependencies
 */
import { __dangerousOptInToUnstableAPIsOnlyForCoreModules } from '@wordpress/private-apis';
import type { Field } from 'dataviews-settings-screen';

/**
 * Internal dependencies
 */
import type { Settings } from '../shared';

// The editor's field registry is private until the Field Collection API is public.
const { unlock } = __dangerousOptInToUnstableAPIsOnlyForCoreModules(
	'I acknowledge private features are not for use in themes or plugins and doing so will break in the next version of WordPress.',
	'@wordpress/routes'
);

interface EntityFieldSelectors {
	getEntityFields: ( kind: string, name: string ) => Field< Settings >[];
	hasFinishedResolution: ( selector: string, args: unknown[] ) => boolean;
	getResolutionError: ( selector: string, args: unknown[] ) => unknown;
}

/**
 * Read an entity's server-registered fields (merged with their script module parts) from the editor store.
 */
export function getEntityFields(
	editorSelectors: unknown,
	kind: string,
	name: string
): Field< Settings >[] {
	return unlock< EntityFieldSelectors >( editorSelectors ).getEntityFields(
		kind,
		name
	);
}

/**
 * Whether the editor has finished loading an entity's fields, and any resolution error.
 */
export function getEntityFieldsStatus(
	editorSelectors: unknown,
	kind: string,
	name: string
): { hasLoaded: boolean; error: unknown } {
	const selectors = editorSelectors as EntityFieldSelectors;
	return {
		hasLoaded: selectors.hasFinishedResolution( 'getEntityFields', [
			kind,
			name,
		] ),
		error: selectors.getResolutionError( 'getEntityFields', [
			kind,
			name,
		] ),
	};
}
