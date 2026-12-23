/**
 * Capture the WordPress live regions before a notice test and return a teardown
 * function that restores their incoming messages and intro visibility.
 */
export default function preserveWordPressAnnouncements() {
	const announcements = Array.from(
		document.querySelectorAll( '.a11y-speak-region' ),
		( region ) => ( { region, message: region.textContent } )
	);
	const intro = document.getElementById( 'a11y-speak-intro-text' );
	const introHidden = intro?.getAttribute( 'hidden' ) ?? null;

	return () => {
		for ( const { region, message } of announcements ) {
			if ( region.textContent !== message ) {
				region.textContent = message;
			}
		}
		if ( intro && intro.getAttribute( 'hidden' ) !== introHidden ) {
			if ( introHidden === null ) {
				intro.removeAttribute( 'hidden' );
			} else {
				intro.setAttribute( 'hidden', introHidden );
			}
		}
	};
}
