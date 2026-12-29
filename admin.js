/* Enhance the server-rendered inbox and receipts. Forms and all references work without JS. */
( function () {
	'use strict';
	const wrap = document.querySelector( '.wrap.lfg' );
	if ( ! wrap ) {
		return;
	}
	const pane = wrap.querySelector( '.lfg-inbox' );
	if ( pane ) {
		const filters = pane.querySelector( '.lfg-filters' );
		const table = pane.querySelector( '.lfg-quotes' );
		if ( filters && table ) {
			const rows = Array.from( table.querySelectorAll( 'tbody tr' ) );
			filters.hidden = false;
			filters.querySelectorAll( 'button' ).forEach( function ( button ) {
				button.addEventListener( 'click', function () {
					filters.querySelector( '[aria-pressed="true"]' ).setAttribute( 'aria-pressed', 'false' );
					button.setAttribute( 'aria-pressed', 'true' );
					rows.forEach( function ( row ) {
						row.hidden = button.dataset.filter !== 'all' && row.dataset.status !== button.dataset.filter;
					} );
					table.hidden = rows.every( ( row ) => row.hidden );
					pane.querySelector( '.lfg-none' ).hidden = ! table.hidden;
				} );
			} );
		}
	}
	if ( ! navigator.clipboard || ! navigator.clipboard.writeText ) {
		return;
	}
	const feedback = wrap.querySelector( '.lfg-feedback' );
	let dismiss;
	function notify( message ) {
		if ( ! feedback || ! message ) {
			return;
		}
		feedback.textContent = message;
		clearTimeout( dismiss );
		dismiss = setTimeout( () => { feedback.textContent = ''; }, 3500 );
	}
	wrap.querySelectorAll( '.lfg-copy' ).forEach( function ( button ) {
		button.hidden = false;
		button.addEventListener( 'click', async function () {
			const code = button.parentElement.querySelector( 'code' );
			try {
				await navigator.clipboard.writeText( code.textContent );
				notify( feedback && feedback.dataset.ok );
			} catch {
				code.closest( 'details' ).open = true;
				window.getSelection().selectAllChildren( code );
				notify( feedback && feedback.dataset.fail );
			}
		} );
	} );
	wrap.querySelectorAll( '.lfg-outlook-link' ).forEach( function ( link ) {
		link.addEventListener( 'click', function () {
			const ref = link.dataset.lfgRef;
			if ( ! ref ) {
				return;
			}
			navigator.clipboard.writeText( ref ).then(
				() => notify( feedback && ( feedback.dataset.outlook || feedback.dataset.ok ) ),
				() => {}
			);
		} );
	} );
}() );
