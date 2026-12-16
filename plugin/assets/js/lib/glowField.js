/* SPDX-License-Identifier: GPL-2.0-or-later */
const GLOW = 'is-glowing';

const reducedMotion = () =>
	window.matchMedia?.( '(prefers-reduced-motion: reduce)' )?.matches ?? false;

export function glowField( id ) {
	const field = document.getElementById( id );
	if ( ! field ) {
		return false;
	}
	field.scrollIntoView( {
		behavior: reducedMotion() ? 'auto' : 'smooth',
		block: 'center',
	} );
	field.focus( { preventScroll: true } );
	const box = field.closest( '.hypertyr-suggest__box' ) ?? field;
	box.classList.remove( GLOW );
	// Because a removed and re-added class restarts the animation only after reflow.
	box.getBoundingClientRect();
	box.classList.add( GLOW );
	box.addEventListener( 'animationend', () => box.classList.remove( GLOW ), {
		once: true,
	} );
	return true;
}
