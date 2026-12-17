/**
 * Reads a computed color. Browsers report computed sRGB colors as `rgb(r, g, b)` or `rgba(r, g, b, a)`, which
 * is all this page needs to read, so it does not load a color library on every receipt.
 *
 * @param {string} color A computed color.
 * @return {{channels: string, alpha: number}|null} The three channels as written and the alpha, or null for a
 *                                                   color in another form, such as `oklch()`.
 */
const parseComputedColor = ( color ) => {
	const match = color.match(
		/^rgba?\(\s*([\d.]+\s*,\s*[\d.]+\s*,\s*[\d.]+)\s*(?:,\s*([\d.]+)\s*)?\)$/
	);
	if ( ! match ) {
		return null;
	}
	return {
		channels: match[ 1 ],
		alpha: match[ 2 ] === undefined ? 1 : Number( match[ 2 ] ),
	};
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
				if ( parseComputedColor( backgroundColor )?.alpha !== 0 ) {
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

		const textColor = parseComputedColor( computedTextColor );

		// Set the CSS variables on the container
		multibancoInstructionsContainer.style.setProperty(
			'--woopayments-multibanco-text-color',
			computedTextColor
		);
		// Tint with the text color. The stylesheet's tints stay when it is in a form this page can't read.
		if ( textColor ) {
			multibancoInstructionsContainer.style.setProperty(
				'--woopayments-multibanco-bg-color',
				`rgba(${ textColor.channels }, 0.06)`
			);
			multibancoInstructionsContainer.style.setProperty(
				'--woopayments-multibanco-border-color',
				`rgba(${ textColor.channels }, 0.16)`
			);
		}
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
