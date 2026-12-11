document.addEventListener( 'DOMContentLoaded', () => {
	const multibancoInstructionsContainer = document.getElementById(
		'wc-payment-gateway-multibanco-instructions-container'
	);

	if ( multibancoInstructionsContainer ) {
		// Most receipts have no Multibanco instructions, so the color code and the library it needs load only
		// here. Until they have, and if they can't, the stylesheet's default colors apply.
		import(
			/* webpackChunkName: "multibanco-colors" */ './multibanco-colors'
		)
			.then( ( { applyThemeColors } ) =>
				applyThemeColors( multibancoInstructionsContainer )
			)
			.catch( () => {} );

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
