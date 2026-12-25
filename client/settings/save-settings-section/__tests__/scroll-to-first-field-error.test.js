/**
 * Internal dependencies
 */
import scrollToFirstFieldError from '../scroll-to-first-field-error';

describe( 'scrollToFirstFieldError()', () => {
	let fixture;

	beforeEach( () => {
		jest.spyOn( window, 'matchMedia' ).mockReturnValue( {
			matches: false,
		} );
		fixture = document.createElement( 'div' );
		document.body.appendChild( fixture );
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		fixture.remove();
	} );

	it( 'scrolls to and focuses the input for the first field in details', () => {
		fixture.innerHTML =
			'<input id="account-business-support-phone-input" /><input id="account-business-name-input" />';
		const element = document.getElementById(
			'account-business-support-phone-input'
		);
		element.scrollIntoView = jest.fn();
		const focus = jest.spyOn( element, 'focus' );

		const secondElement = document.getElementById(
			'account-business-name-input'
		);
		secondElement.scrollIntoView = jest.fn();
		const secondFocus = jest.spyOn( secondElement, 'focus' );

		scrollToFirstFieldError( {
			account_business_support_phone: {
				code: 'wcpay_failed_to_update_stripe_account',
				message: 'Invalid phone number.',
				data: null,
			},
			account_business_name: { message: 'Invalid name.' },
		} );

		expect( element.scrollIntoView ).toHaveBeenCalledWith( {
			behavior: 'smooth',
			block: 'center',
		} );
		expect( focus ).toHaveBeenCalledWith( { preventScroll: true } );
		expect( element ).toHaveFocus();
		expect( secondElement.scrollIntoView ).not.toHaveBeenCalled();
		expect( secondFocus ).not.toHaveBeenCalled();
	} );

	it( 'uses reduced motion when prefers-reduced-motion is set', () => {
		window.matchMedia.mockImplementation( ( query ) => ( {
			matches: query === '(prefers-reduced-motion: reduce)',
		} ) );
		fixture.innerHTML =
			'<input id="account-business-support-phone-input" />';
		const element = document.getElementById(
			'account-business-support-phone-input'
		);
		element.scrollIntoView = jest.fn();
		element.focus = jest.fn();

		scrollToFirstFieldError( {
			account_business_support_phone: { message: 'Invalid.' },
		} );

		expect( element.scrollIntoView ).toHaveBeenCalledWith( {
			behavior: 'auto',
			block: 'center',
		} );
	} );

	it( 'falls back to the hyphenated convention for any field key', () => {
		fixture.innerHTML = '<input id="account-business-name-input" />';
		const element = document.getElementById(
			'account-business-name-input'
		);
		element.scrollIntoView = jest.fn();
		element.focus = jest.fn();

		scrollToFirstFieldError( {
			account_business_name: { message: 'Invalid name.' },
		} );

		expect( element.scrollIntoView ).toHaveBeenCalledWith( {
			behavior: 'smooth',
			block: 'center',
		} );
		expect( element.focus ).toHaveBeenCalledWith( { preventScroll: true } );
	} );

	it.each( [ undefined, null, 'oops', {} ] )(
		'no-ops on %p details',
		( details ) => {
			expect( () => scrollToFirstFieldError( details ) ).not.toThrow();
		}
	);

	it( 'no-ops when no matching element exists in the DOM', () => {
		expect( () =>
			scrollToFirstFieldError( {
				account_business_support_phone: { message: 'Invalid.' },
			} )
		).not.toThrow();
	} );
} );
