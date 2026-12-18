/**
 * Settings > Payments > Tax: the rates by country and state grid.
 *
 * Adds and removes rows and taxes, swaps the state field for the country's
 * state list, and shows each row's total rate with the server's formula
 * (wpss_tax_components_rate(): a compound tax is on the price plus the taxes
 * before it). The server validates every row again on save.
 */
( function () {
	'use strict';

	const root = document.querySelector( '[data-wpss-tax-rules]' );
	if ( ! root ) {
		return;
	}

	const rows = root.querySelector( '[data-wpss-tax-rows]' );
	const rowTpl = root.querySelector( '[data-wpss-tax-row-template]' );
	const partTpl = root.querySelector( '[data-wpss-tax-part-template]' );
	const states = JSON.parse( root.dataset.states || '{}' );
	const i18n = window.wpssSettingsTax || {};
	let next = rows.querySelectorAll( '[data-wpss-tax-row]' ).length;

	const fromTemplate = ( tpl, row, part ) => {
		const html = tpl.innerHTML.replace( /__ROW__/g, row ).replace( /__PART__/g, part );
		const box = document.createElement( 'tbody' );
		box.innerHTML = html.trim();
		// The caller inserts the row right away; draw its icons once it is in the page.
		queueMicrotask( () => document.dispatchEvent( new CustomEvent( 'wpss:icons:refresh' ) ) );
		return box.firstElementChild;
	};

	const total = ( row ) => {
		let sum = 0;
		let any = false;
		row.querySelectorAll( '[data-wpss-tax-part]' ).forEach( ( part ) => {
			const value = part.querySelector( '[data-wpss-tax-part-rate]' ).value;
			if ( '' === value || isNaN( value ) ) {
				return;
			}
			any = true;
			const rate = parseFloat( value ) / 100;
			const compound = part.querySelector( '[data-wpss-tax-part-compound]' ).checked;
			sum += compound ? rate * ( 1 + sum ) : rate;
		} );
		row.querySelector( '[data-wpss-tax-total]' ).textContent = any ? Math.round( sum * 1e6 ) / 1e4 + '%' : '';
	};

	const stateField = ( row, country ) => {
		const cell = row.querySelector( '[data-wpss-tax-state-cell]' );
		const old = cell.querySelector( '[data-wpss-tax-state]' );
		const name = old.name;
		let field;
		if ( states[ country ] ) {
			field = document.createElement( 'select' );
			field.add( new Option( i18n.allCountry || 'All of the country', '' ) );
			Object.keys( states[ country ] ).forEach( ( code ) => field.add( new Option( states[ country ][ code ], code ) ) );
			field.setAttribute( 'aria-label', i18n.stateLabel || 'State, or all of the country' );
		} else {
			field = document.createElement( 'input' );
			field.type = 'text';
			field.className = 'small-text';
			field.placeholder = i18n.all || 'All';
			field.pattern = '[A-Za-z0-9]{1,3}';
			field.setAttribute( 'aria-label', i18n.stateCode || 'State code, blank for the whole country' );
		}
		field.name = name;
		field.setAttribute( 'data-wpss-tax-state', '' );
		old.replaceWith( field );
	};

	root.querySelector( '[data-wpss-tax-add-row]' ).addEventListener( 'click', () => {
		const row = fromTemplate( rowTpl, String( next++ ), '0' );
		rows.appendChild( row );
		row.querySelector( '[data-wpss-tax-country]' ).focus();
	} );

	root.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( 'button' );
		if ( ! button ) {
			return;
		}
		const row = button.closest( '[data-wpss-tax-row]' );
		if ( button.hasAttribute( 'data-wpss-tax-remove-row' ) ) {
			row.remove();
		} else if ( button.hasAttribute( 'data-wpss-tax-add-part' ) ) {
			const parts = row.querySelector( '[data-wpss-tax-parts]' );
			const index = parts.querySelectorAll( '[data-wpss-tax-part]' ).length;
			const part = fromTemplate( partTpl, row.dataset.index, String( Date.now() ) );
			// Only a later tax can be charged on top, so show its controls.
			part.querySelector( '.wpss-tax-part__compound' ).hidden = 0 === index;
			part.querySelector( '[data-wpss-tax-remove-part]' ).hidden = 0 === index;
			parts.appendChild( part );
			part.querySelector( 'input' ).focus();
		} else if ( button.hasAttribute( 'data-wpss-tax-remove-part' ) ) {
			button.closest( '[data-wpss-tax-part]' ).remove();
			total( row );
		}
	} );

	root.addEventListener( 'change', ( event ) => {
		const row = event.target.closest( '[data-wpss-tax-row]' );
		if ( ! row ) {
			return;
		}
		if ( event.target.matches( '[data-wpss-tax-country]' ) ) {
			stateField( row, event.target.value );
		}
		total( row );
	} );

	root.addEventListener( 'input', ( event ) => {
		if ( event.target.matches( '[data-wpss-tax-part-rate]' ) ) {
			total( event.target.closest( '[data-wpss-tax-row]' ) );
		}
	} );
}() );
