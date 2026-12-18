/**
 * Reads the alpha of a computed color. Browsers report computed sRGB colors as `rgb(r, g, b)` or
 * `rgba(r, g, b, a)`, which is all this page needs to read, so it does not load a color library on every receipt.
 *
 * @param {string} color A computed color.
 * @return {number|null} The alpha, or null for a color in another form, such as `oklch()`.
 */
const getComputedColorAlpha = ( color ) => {
	const match = color.match(
		/^rgba?\(\s*[\d.]+\s*,\s*[\d.]+\s*,\s*[\d.]+\s*(?:,\s*([\d.]+)\s*)?\)$/
	);
	if ( ! match ) {
		return null;
	}
	return match[ 1 ] === undefined ? 1 : Number( match[ 1 ] );
};

document.addEventListener( 'DOMContentLoaded', () => {
	const multibancoInstructionsContainer = document.getElementById(
		'wc-payment-gateway-multibanco-instructions-container'
	);

	if ( multibancoInstructionsContainer ) {
		// Get the computed text color
		const computedTextColor = window.getComputedStyle(
			multibancoInstructionsContainer
		).color;

		// Get the parent's background color, accounting for transparency
		const getEffectiveBackgroundColor = ( element ) => {
			let currentElement = element;
			let backgroundColor =
				window.getComputedStyle( currentElement ).backgroundColor;

			// Keep going up the DOM tree until we find a non-transparent background
			while ( currentElement ) {
				// Skip colors with 0 alpha. A color in a form this page can't read counts as solid.
				if ( getComputedColorAlpha( backgroundColor ) !== 0 ) {
					return backgroundColor;
				}
				currentElement = currentElement.parentElement;
				if ( ! currentElement ) {
					return 'rgb(255, 255, 255)'; // Default to white if we reach the root
				}
				backgroundColor =
					window.getComputedStyle( currentElement ).backgroundColor;
			}
			return 'rgb(255, 255, 255)'; // Default to white as fallback
		};

		const parentBgColor = getEffectiveBackgroundColor(
			multibancoInstructionsContainer.parentElement
		);

		// Set the CSS variables on the container
		multibancoInstructionsContainer.style.setProperty(
			'--woopayments-multibanco-text-color',
			computedTextColor
		);
		multibancoInstructionsContainer.style.setProperty(
			'--woopayments-multibanco-card-bg-color',
			parentBgColor
		);

		// Add click handlers for copy buttons
		const copyButtons =
			multibancoInstructionsContainer.querySelectorAll( '.copy-btn' );
		copyButtons.forEach( ( button ) => {
			button.addEventListener( 'click', () => {
				const textToCopy = button.dataset.copyValue;
				if ( textToCopy ) {
					navigator.clipboard
						.writeText( textToCopy )
						.then( () => {
							button.classList.add( 'copied' );
							setTimeout( () => {
								button.classList.remove( 'copied' );
							}, 2000 );
						} )
						.catch( () => {
							// show a prompt with the data-copy-value selected in a field and tell the user to copy it
							prompt(
								`Failed to copy text. Please copy it manually:`,
								textToCopy
							);
						} );
				}
			} );
		} );

		// Add click handler for print button
		const printButton =
			multibancoInstructionsContainer.querySelector( '.print-btn' );
		if ( printButton ) {
			printButton.addEventListener( 'click', () => {
				window.print();
			} );
		}
	}
} );
