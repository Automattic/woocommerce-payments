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
 * Read an entity's server-registered fields (merged with their script module parts) and their
 * resolution state from the editor store.
 */
export function getEntityFieldsState(
	editorSelectors: unknown,
	kind: string,
	name: string
): {
	fields: Field< Settings >[];
	hasLoaded: boolean;
	error: unknown;
} {
	const selectors = unlock< EntityFieldSelectors >( editorSelectors );
	return {
		fields: selectors.getEntityFields( kind, name ),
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
