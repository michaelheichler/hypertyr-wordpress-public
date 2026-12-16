/* SPDX-License-Identifier: GPL-2.0-or-later */
import card, { errorCard, loadingCard } from './card';
import { element } from './dom';
import factsFor from './facts';
import { icon } from './icons';
import { imageOf, metaOf, syncRenderVersion } from './overlay';

const PORTAL_ID = 'hypertyr-popover-root';
const GUTTER = 8;
const SHEET_QUERY = '(max-width: 480px)';
const SHEET_HEIGHT_SHARE = 0.82;

let open = null;
let pending = 0;
let rafId = 0;

const portalRoot = () => {
	let root = document.getElementById( PORTAL_ID );
	if ( ! root ) {
		root = element( 'div' );
		root.id = PORTAL_ID;
		document.body.append( root );
	}
	return root;
};

const stopReposition = () => {
	if ( rafId ) {
		window.cancelAnimationFrame( rafId );
		rafId = 0;
	}
	if ( open?.onViewport ) {
		window.removeEventListener( 'resize', open.onViewport );
		window.removeEventListener( 'scroll', open.onViewport, true );
		window.visualViewport?.removeEventListener( 'resize', open.onViewport );
		window.visualViewport?.removeEventListener( 'scroll', open.onViewport );
	}
};

export const close = ( { restoreFocus = true } = {} ) => {
	pending += 1;
	if ( ! open ) {
		return;
	}
	stopReposition();
	const { pop, trigger } = open;
	open = null;
	pop.remove();
	trigger.setAttribute( 'aria-expanded', 'false' );
	if ( restoreFocus && trigger.isConnected ) {
		trigger.focus( { preventScroll: true } );
	}
};

export const isOutside = ( target ) => {
	if ( ! open ) {
		return false;
	}
	if ( open.pop.contains( target ) || open.trigger.contains( target ) ) {
		return false;
	}
	const img = imageOf( open.trigger );
	if ( img && ( img === target || img.contains( target ) ) ) {
		return false;
	}
	return ! open.trigger.closest( '.hypertyr-figure' )?.contains( target );
};

// Because overflow widens a phone's layout viewport, clamp to the visible one.
const visibleArea = () => {
	const view = window.visualViewport;
	if ( view ) {
		return {
			left: view.offsetLeft,
			top: view.offsetTop,
			width: view.width,
			height: view.height,
		};
	}
	const root = document.documentElement;
	return {
		left: 0,
		top: 0,
		width: root.clientWidth || window.innerWidth,
		height: root.clientHeight || window.innerHeight,
	};
};

const intoViewport = ( start, size, origin, extent ) =>
	Math.min(
		Math.max( origin + GUTTER, start ),
		Math.max( origin + GUTTER, origin + extent - size - GUTTER )
	);

const isSheet = () => !! window.matchMedia?.( SHEET_QUERY ).matches;

const placeSheet = ( pop, area ) => {
	pop.style.setProperty(
		'--hypertyr-sheet-left',
		`${ area.left + GUTTER }px`
	);
	pop.style.setProperty(
		'--hypertyr-sheet-width',
		`${ Math.max( 0, area.width - 2 * GUTTER ) }px`
	);
	pop.style.setProperty(
		'--hypertyr-sheet-max-height',
		`${ Math.max( 0, area.height * SHEET_HEIGHT_SHARE ) }px`
	);
	const top =
		area.top + Math.max( GUTTER, area.height - pop.offsetHeight - GUTTER );
	pop.style.setProperty( '--hypertyr-sheet-top', `${ top }px` );
	pop.style.setProperty( '--hypertyr-sheet-bottom', 'auto' );
	pop.dataset.side = 'sheet';
};

const place = ( pop, trigger ) => {
	const meta = metaOf( trigger );
	if ( ! meta?.frame ) {
		return;
	}
	const area = visibleArea();
	pop.style.setProperty(
		'--hypertyr-view-width',
		`${ Math.max( 0, area.width - 2 * GUTTER ) }px`
	);
	pop.style.setProperty(
		'--hypertyr-view-height',
		`${ Math.max( 0, area.height - 2 * GUTTER ) }px`
	);
	if ( isSheet() ) {
		placeSheet( pop, area );
		return;
	}
	const hit = trigger.getBoundingClientRect();
	const frame = meta.frame.getBoundingClientRect();
	const below = hit.top - frame.top < frame.height / 2;
	const width = pop.offsetWidth;
	const height = pop.offsetHeight;
	const left = intoViewport( hit.left, width, area.left, area.width );
	const top = intoViewport(
		below ? hit.bottom + GUTTER : hit.top - GUTTER - height,
		height,
		area.top,
		area.height
	);
	pop.dataset.side = below ? 'below' : 'above';
	pop.style.left = `${ left }px`;
	pop.style.top = `${ top }px`;
	pop.style.bottom = '';
};

const closeButton = ( config ) => {
	const shut = element( 'button', 'hypertyr-pop__close' );
	shut.type = 'button';
	shut.setAttribute( 'aria-label', config.strings?.close ?? 'Close' );
	shut.append( icon( 'close' ) );
	shut.addEventListener( 'click', () => close( { restoreFocus: true } ) );
	return shut;
};

const wireDrawers = ( pop, trigger ) => {
	pop.querySelectorAll( 'details.hypertyr-drawer' ).forEach( ( detail ) => {
		detail.addEventListener( 'toggle', () => {
			if ( detail.open && typeof detail.scrollIntoView === 'function' ) {
				window.requestAnimationFrame( () => {
					detail.scrollIntoView( {
						block: 'nearest',
						behavior: 'smooth',
					} );
				} );
			}
			place( pop, trigger );
		} );
	} );
};

const updateRender = ( id, version ) => {
	syncRenderVersion( id, version );
};

const mountDialog = ( config, trigger, id, content ) => {
	const titleId = `hypertyr-pop-${ id }`;
	const pop = element( 'div', 'hypertyr-pop' );
	pop.setAttribute( 'role', 'dialog' );
	pop.setAttribute( 'aria-labelledby', titleId );
	pop.append( content );
	portalRoot().append( pop );
	place( pop, trigger );
	trigger.setAttribute( 'aria-expanded', 'true' );
	const onViewport = () => {
		if ( rafId ) {
			return;
		}
		rafId = window.requestAnimationFrame( () => {
			rafId = 0;
			if ( open?.pop === pop && trigger.isConnected ) {
				place( pop, trigger );
			}
		} );
	};
	window.addEventListener( 'resize', onViewport );
	window.addEventListener( 'scroll', onViewport, true );
	window.visualViewport?.addEventListener( 'resize', onViewport );
	window.visualViewport?.addEventListener( 'scroll', onViewport );
	open = { pop, trigger, onViewport };
	return pop;
};

export const show = async ( config, trigger ) => {
	if ( open?.trigger === trigger ) {
		close( { restoreFocus: true } );
		return;
	}
	close( { restoreFocus: false } );
	const request = pending;
	const meta = metaOf( trigger );
	if ( ! meta || ! meta.id ) {
		return;
	}
	const id = meta.id;
	const titleId = `hypertyr-pop-${ id }`;
	const initialTitle = trigger.dataset.title || '';

	const shutLoading = closeButton( config );
	const pop = mountDialog(
		config,
		trigger,
		id,
		loadingCard( initialTitle, config, titleId, shutLoading )
	);
	shutLoading.focus( { preventScroll: true } );

	const data = await factsFor(
		config.rest,
		id,
		meta.renderVersion,
		config.facts_version
	);

	// Because facts load async, a newer click or a close wins over this response.
	if ( request !== pending || ! meta.isConnected() || open?.pop !== pop ) {
		return;
	}

	if ( ! data ) {
		const shutError = closeButton( config );
		pop.replaceChildren(
			errorCard( initialTitle, config, titleId, shutError, () => {
				close( { restoreFocus: false } );
				show( config, trigger );
			} )
		);
		place( pop, trigger );
		shutError.focus( { preventScroll: true } );
		return;
	}

	updateRender( id, data.render_version );
	const shut = closeButton( config );
	pop.replaceChildren( card( data, config, titleId, shut ) );
	wireDrawers( pop, trigger );
	place( pop, trigger );
	shut.focus( { preventScroll: true } );
};
