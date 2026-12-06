/**
 * Clear text announced outside the mounted tree between notice tests.
 * WordPress reuses these regions for subsequent announcements.
 */
export default function clearWordPressAnnouncements() {
	document
		.querySelectorAll( '.a11y-speak-region' )
		.forEach( ( region ) => ( region.textContent = '' ) );
	document
		.getElementById( 'a11y-speak-intro-text' )
		?.setAttribute( 'hidden', '' );
}
