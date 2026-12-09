/**
 * Internal dependencies
 */
import {
	getAddToCartButtonElement,
	getProductId,
	getQuantity,
	isIAPIBlock,
	getIAPIVariationId,
	getIAPIVariationAttributes,
	getClassicVariationAttributes,
	isAddToCartBlocked,
	isVariationUnavailable,
} from '../wc-product-page-selectors';

// Mirrors the rendered IAPI variation selectors: one attribute group per
// `…-variation-selector-attribute` element, with the attribute name in
// `data-wp-context` and the chosen value on the checked pill / the <select>.
const attributeGroup = ( name, optionsHtml ) =>
	`<div class="wp-block-woocommerce-add-to-cart-with-options-variation-selector-attribute" data-wp-context='${ JSON.stringify(
		{ name }
	) }'>${ optionsHtml }</div>`;

const pill = ( value, checked ) =>
	`<button role="radio" value="${ value }" aria-checked="${
		checked ? 'true' : 'false'
	}">${ value }</button>`;

describe( 'wc-product-page-selectors', () => {
	let productPage;

	beforeEach( () => {
		productPage = document.createElement( 'div' );
		document.body.appendChild( productPage );
	} );

	afterEach( () => {
		productPage.remove();
	} );

	describe( 'getAddToCartButtonElement', () => {
		it( 'returns the classic add-to-cart button', () => {
			productPage.innerHTML =
				'<button class="single_add_to_cart_button">Add to cart</button>';
			expect( getAddToCartButtonElement() ).toBe(
				productPage.querySelector( '.single_add_to_cart_button' )
			);
		} );

		it( 'returns the new block submit button', () => {
			productPage.innerHTML =
				'<div class="wp-block-add-to-cart-with-options"><button type="submit">Add to cart</button></div>';
			expect( getAddToCartButtonElement() ).toBe(
				productPage.querySelector( 'button[type="submit"]' )
			);
		} );

		it( 'prefers classic button when both exist', () => {
			productPage.innerHTML = [
				'<button class="single_add_to_cart_button" value="10">Add to cart</button>',
				'<div class="wp-block-add-to-cart-with-options"><button type="submit">Add to cart</button></div>',
			].join( '' );
			expect( getAddToCartButtonElement().classList ).toContain(
				'single_add_to_cart_button'
			);
		} );

		it( 'returns null when neither exists', () => {
			expect( getAddToCartButtonElement() ).toBeNull();
		} );
	} );

	describe( 'getProductId', () => {
		it( 'returns product ID from classic button value', () => {
			productPage.innerHTML =
				'<button class="single_add_to_cart_button" value="42">Add to cart</button>';
			expect( getProductId() ).toBe( '42' );
		} );

		it( 'returns parent product ID for a classic variable product', () => {
			// Variable products render the add-to-cart button with no value
			// attribute; the parent ID lives in a hidden input in the form.
			productPage.innerHTML = [
				'<form class="variations_form cart">',
				'  <input type="hidden" name="product_id" value="55" />',
				'  <input type="hidden" name="variation_id" class="variation_id" value="0" />',
				'  <button type="submit" class="single_add_to_cart_button">Add to cart</button>',
				'</form>',
			].join( '' );
			expect( getProductId() ).toBe( '55' );
		} );

		it( 'prefers the classic button value when it is set', () => {
			productPage.innerHTML = [
				'<form class="cart">',
				'  <input type="hidden" name="product_id" value="55" />',
				'  <button type="submit" class="single_add_to_cart_button" value="42">Add to cart</button>',
				'</form>',
			].join( '' );
			expect( getProductId() ).toBe( '42' );
		} );

		it( 'returns product ID from new block hidden input', () => {
			productPage.innerHTML =
				'<div class="wp-block-add-to-cart-with-options"><input type="hidden" name="add-to-cart" value="99" /></div>';
			expect( getProductId() ).toBe( '99' );
		} );

		it( 'returns undefined when neither element exists', () => {
			expect( getProductId() ).toBeUndefined();
		} );

		it( 'does not match add-to-cart input outside the new block', () => {
			productPage.innerHTML =
				'<input type="hidden" name="add-to-cart" value="77" />';
			expect( getProductId() ).toBeUndefined();
		} );
	} );

	describe( 'getQuantity', () => {
		it( 'returns the quantity input value', () => {
			productPage.innerHTML =
				'<div class="quantity"><input class="qty" value="3" /></div>';
			expect( getQuantity() ).toBe( 3 );
		} );

		it( 'preserves a decimal quantity for fractional-unit stores', () => {
			productPage.innerHTML =
				'<div class="quantity"><input class="qty" value="0.25" /></div>';

			expect( getQuantity() ).toBe( 0.25 );
		} );

		it( 'defaults to 1 when no quantity input exists', () => {
			expect( getQuantity() ).toBe( 1 );
		} );

		it( 'defaults to 1 when quantity input has invalid value', () => {
			productPage.innerHTML =
				'<div class="quantity"><input class="qty" value="" /></div>';
			expect( getQuantity() ).toBe( 1 );
		} );
	} );

	describe( 'isIAPIBlock', () => {
		it( 'returns true when the IAPI block form is present', () => {
			productPage.innerHTML =
				'<form class="wp-block-add-to-cart-with-options"></form>';
			expect( isIAPIBlock() ).toBe( true );
		} );

		it( 'returns false when only the classic form is present', () => {
			productPage.innerHTML =
				'<form class="variations_form cart"></form>';
			expect( isIAPIBlock() ).toBe( false );
		} );

		it( 'returns false when no form is present', () => {
			expect( isIAPIBlock() ).toBe( false );
		} );
	} );

	describe( 'getIAPIVariationId', () => {
		it( 'returns variation ID from the IAPI block hidden input', () => {
			productPage.innerHTML = [
				'<form class="wp-block-add-to-cart-with-options">',
				'  <input type="hidden" name="variation_id" value="263" />',
				'</form>',
			].join( '' );
			expect( getIAPIVariationId() ).toBe( 263 );
		} );

		it( 'returns null when variation_id is empty', () => {
			productPage.innerHTML = [
				'<form class="wp-block-add-to-cart-with-options">',
				'  <input type="hidden" name="variation_id" value="" />',
				'</form>',
			].join( '' );
			expect( getIAPIVariationId() ).toBeNull();
		} );

		it( 'returns null when variation_id is 0', () => {
			productPage.innerHTML = [
				'<form class="wp-block-add-to-cart-with-options">',
				'  <input type="hidden" name="variation_id" value="0" />',
				'</form>',
			].join( '' );
			expect( getIAPIVariationId() ).toBeNull();
		} );

		it( 'returns null when no variation input exists', () => {
			expect( getIAPIVariationId() ).toBeNull();
		} );

		it( 'prefers the IAPI block input over the classic input', () => {
			productPage.innerHTML = [
				'<form class="wp-block-add-to-cart-with-options">',
				'  <input type="hidden" name="variation_id" value="500" />',
				'</form>',
				'<input type="hidden" class="variation_id" name="variation_id" value="42" />',
			].join( '' );
			expect( getIAPIVariationId() ).toBe( 500 );
		} );
	} );

	describe( 'getIAPIVariationAttributes', () => {
		it( 'reads the checked pill value from each attribute group', () => {
			productPage.innerHTML = [
				'<form class="wp-block-add-to-cart-with-options">',
				attributeGroup(
					'Flavor',
					pill( 'unflavored', false ) + pill( 'orange-flavor', true )
				),
				attributeGroup(
					'Size',
					pill( 'medium', true ) + pill( 'small', false )
				),
				'</form>',
			].join( '' );

			expect( getIAPIVariationAttributes() ).toEqual( [
				{ attribute: 'Flavor', value: 'orange-flavor' },
				{ attribute: 'Size', value: 'medium' },
			] );
		} );

		it( 'reads the value from a dropdown (select) attribute group', () => {
			productPage.innerHTML = [
				'<form class="wp-block-add-to-cart-with-options">',
				attributeGroup(
					'Flavor',
					'<select><option value="">Choose</option><option value="orange-flavor" selected>Orange</option></select>'
				),
				'</form>',
			].join( '' );

			expect( getIAPIVariationAttributes() ).toEqual( [
				{ attribute: 'Flavor', value: 'orange-flavor' },
			] );
		} );

		it( 'skips groups with no selection', () => {
			productPage.innerHTML = [
				'<form class="wp-block-add-to-cart-with-options">',
				attributeGroup(
					'Flavor',
					pill( 'orange-flavor', true ) + pill( 'unflavored', false )
				),
				attributeGroup(
					'Size',
					pill( 'medium', false ) + pill( 'small', false )
				),
				'</form>',
			].join( '' );

			expect( getIAPIVariationAttributes() ).toEqual( [
				{ attribute: 'Flavor', value: 'orange-flavor' },
			] );
		} );

		it( 'returns an empty array when there are no attribute groups', () => {
			productPage.innerHTML =
				'<form class="wp-block-add-to-cart-with-options"></form>';
			expect( getIAPIVariationAttributes() ).toEqual( [] );
		} );

		it( 'reads label-valued custom attributes verbatim', () => {
			// Custom (non-taxonomy) attributes use the label as the value,
			// special characters and all — these must round-trip unchanged.
			productPage.innerHTML = [
				'<form class="wp-block-add-to-cart-with-options">',
				attributeGroup(
					'棒球',
					pill( 'Baseball ⚾️', true ) + pill( 'Soccer ⚽️', false )
				),
				'</form>',
			].join( '' );

			expect( getIAPIVariationAttributes() ).toEqual( [
				{ attribute: '棒球', value: 'Baseball ⚾️' },
			] );
		} );
	} );

	describe( 'getClassicVariationAttributes', () => {
		it( 'reads label and slug pairs from the classic variations form', () => {
			productPage.innerHTML = [
				'<form class="variations_form">',
				'  <table class="variations"><tbody>',
				'    <tr><th><label for="pa_color">Color</label></th>',
				'    <td><select data-attribute_name="attribute_pa_color">',
				'      <option value="blue" selected>Blue</option>',
				'    </select></td></tr>',
				'  </tbody></table>',
				'</form>',
			].join( '' );

			expect( getClassicVariationAttributes() ).toEqual( [
				{ attribute: 'Color', value: 'blue' },
				{ attribute: 'attribute_pa_color', value: 'blue' },
			] );
		} );

		it( 'returns an empty array when there is no classic form', () => {
			productPage.innerHTML =
				'<form class="wp-block-add-to-cart-with-options"></form>';
			expect( getClassicVariationAttributes() ).toEqual( [] );
		} );
	} );

	describe( 'isAddToCartBlocked', () => {
		it( 'is true when the IAPI block form is invalid', () => {
			productPage.innerHTML =
				'<form class="wp-block-add-to-cart-with-options is-invalid"></form>';
			expect( isAddToCartBlocked() ).toBe( true );
		} );

		it( 'is false when the IAPI block form is valid', () => {
			productPage.innerHTML =
				'<form class="wp-block-add-to-cart-with-options"></form>';
			expect( isAddToCartBlocked() ).toBe( false );
		} );

		it( 'is true when the classic add-to-cart button is disabled', () => {
			productPage.innerHTML =
				'<button class="single_add_to_cart_button disabled">Add</button>';
			expect( isAddToCartBlocked() ).toBe( true );
		} );

		it( 'is false when the classic add-to-cart button is enabled', () => {
			productPage.innerHTML =
				'<button class="single_add_to_cart_button">Add</button>';
			expect( isAddToCartBlocked() ).toBe( false );
		} );
	} );

	describe( 'isVariationUnavailable', () => {
		it( 'is true for an unavailable classic combination', () => {
			productPage.innerHTML =
				'<button class="single_add_to_cart_button disabled wc-variation-is-unavailable">Add</button>';
			expect( isVariationUnavailable() ).toBe( true );
		} );

		it( 'is false for a classic button that is merely disabled', () => {
			productPage.innerHTML =
				'<button class="single_add_to_cart_button disabled">Add</button>';
			expect( isVariationUnavailable() ).toBe( false );
		} );

		it( 'is always false for the IAPI block (no unavailable sub-state)', () => {
			productPage.innerHTML =
				'<form class="wp-block-add-to-cart-with-options is-invalid"></form>';
			expect( isVariationUnavailable() ).toBe( false );
		} );
	} );
} );
