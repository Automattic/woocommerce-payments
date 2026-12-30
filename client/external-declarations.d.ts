/**
 * External dependencies declarations
 */

declare module '@wordpress/date' {
	/** Not translated, so that it can go into a request. */
	export function date(
		dateFormat: string,
		dateValue: import( 'moment' ).Moment | Date | string | undefined,
		timezone?: string | boolean
	): string;
	export function dateI18n(
		dateFormat: string,
		dateValue: import( 'moment' ).Moment | Date | string | undefined,
		timezone?: string | boolean
	): string;
}

declare module '@wordpress/dataviews/wp' {
	export * from '@wordpress/dataviews';
}

declare module 'dompurify' {
	/* eslint-disable @typescript-eslint/naming-convention */
	const DOMPurify: {
		sanitize(
			html: string,
			options?: {
				ALLOWED_TAGS: string[];
				ALLOWED_ATTR: string[];
			}
		): string;
	};
	export default DOMPurify;
	/* eslint-enable @typescript-eslint/naming-convention */
}

declare module '@wordpress/editor' {
	export const store: string;
}

declare module '@wordpress/private-apis' {
	export function __dangerousOptInToUnstableAPIsOnlyForCoreModules(
		consent: string,
		moduleName: string
	): {
		unlock: < T >( object: unknown ) => T;
	};
}
