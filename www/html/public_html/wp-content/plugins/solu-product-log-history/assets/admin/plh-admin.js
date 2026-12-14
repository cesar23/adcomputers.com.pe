/**
 * JS del historial (sin jQuery).
 *
 * 1. Botón "Ver detalle": muestra/oculta la fila de detalle que está debajo.
 * 2. data-plh-confirm: pide confirmación antes de enviar formularios peligrosos
 *    (borrar registros).
 * 3. Pantalla "Borrar registros": activa solo los selectores del modo elegido
 *    (un mes / rango / todo). Sin JS todo sigue funcionando.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( e ) {
		// 1. Mostrar / ocultar detalle.
		var toggle = e.target.closest( '.plh-toggle' );
		if ( toggle ) {
			e.preventDefault();
			var detail = document.getElementById( toggle.getAttribute( 'aria-controls' ) );
			if ( ! detail ) {
				return;
			}
			var open = toggle.getAttribute( 'aria-expanded' ) === 'true';
			toggle.setAttribute( 'aria-expanded', open ? 'false' : 'true' );
			toggle.textContent = open ? 'Ver detalle' : 'Ocultar detalle';
			detail.hidden = open;
			var row = toggle.closest( 'tr' );
			if ( row ) {
				row.classList.toggle( 'plh-open', ! open );
			}
			return;
		}

		// 2. Confirmaciones.
		var confirmBtn = e.target.closest( '[data-plh-confirm]' );
		if ( confirmBtn && ! window.confirm( confirmBtn.getAttribute( 'data-plh-confirm' ) ) ) {
			e.preventDefault();
		}
	} );

	// 3. Modo de borrado.
	function syncModes() {
		var checked = document.querySelector( '.plh-mode input[name="mode"]:checked' );
		if ( ! checked ) {
			return;
		}
		document.querySelectorAll( '.plh-mode-fields' ).forEach( function ( box ) {
			var active = box.getAttribute( 'data-plh-mode' ) === checked.value;
			box.classList.toggle( 'plh-inactive', ! active );
			box.querySelectorAll( 'select' ).forEach( function ( sel ) {
				sel.disabled = ! active;
			} );
		} );
	}
	document.addEventListener( 'change', function ( e ) {
		if ( e.target.matches( '.plh-mode input[name="mode"]' ) ) {
			syncModes();
		}
	} );
	syncModes();
	document.addEventListener( 'DOMContentLoaded', syncModes );
} )();
