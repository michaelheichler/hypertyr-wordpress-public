/* SPDX-License-Identifier: GPL-2.0-or-later */
import { config, element } from './frontend/dom';
import factsFor from './frontend/facts';
import { imageOf, metaOf, mountOverlay, triggerOf } from './frontend/overlay';
import { place } from './frontend/place';
import { close, isOutside, show } from './frontend/popover';

const TRIGGER_SELECTOR = '.hypertyr-badge-btn, .hypertyr-hit';
const PREFETCH_DELAY_MS = 80;

let toastTimer = null;
let prefetchTimer = null;

const notifyProtected = ( settings ) => {
	const text =
		settings.protection === 'blocked'
			? settings.strings?.blocked_toast ||
			  settings.strings?.protected_toast
			: settings.strings?.protected_toast;
	if ( ! text ) {
		return;
	}
	let toast = document.querySelector( '.hypertyr-toast' );
	if ( ! toast ) {
		toast = element( 'div', 'hypertyr-toast' );
		toast.setAttribute( 'role', 'status' );
		toast.setAttribute( 'aria-live', 'polite' );
		document.body.append( toast );
	}
	toast.textContent = text;
	toast.hidden = false;
	clearTimeout( toastTimer );
	toastTimer = window.setTimeout( () => {
		toast.hidden = true;
	}, 3400 );
};

const parseBoxes = ( raw ) => {
	if ( ! raw ) {
		return null;
	}
	try {
		return JSON.parse( raw );
	} catch {
		return null;
	}
};

const wireLegacyHits = () => {
	const legacy = [ ...document.querySelectorAll( '.hypertyr-hit' ) ];
	if ( ! legacy.length ) {
		return;
	}
	const fits = [];
	const reflow = () => fits.forEach( ( fit ) => fit() );
	const observer =
		'ResizeObserver' in window ? new window.ResizeObserver( reflow ) : null;
	if ( ! observer ) {
		window.addEventListener( 'resize', reflow );
	}
	legacy.forEach( ( trigger ) => {
		trigger.setAttribute( 'aria-expanded', 'false' );
		const image = imageOf( trigger );
		const renditions = parseBoxes( trigger.dataset.renditionBoxes );
		const fit = () => place( trigger, renditions );
		fits.push( fit );
		if ( image ) {
			image.addEventListener( 'load', fit );
			observer?.observe( image );
			observer?.observe( trigger.closest( '.hypertyr-figure' ) );
		}
		fit();
	} );
};

const schedulePrefetch = ( settings, trigger ) => {
	const meta = metaOf( trigger );
	if ( ! meta || ! meta.id ) {
		return;
	}
	clearTimeout( prefetchTimer );
	prefetchTimer = window.setTimeout( () => {
		factsFor(
			settings.rest,
			meta.id,
			meta.renderVersion,
			settings.facts_version
		);
	}, PREFETCH_DELAY_MS );
};

const mediaUrl = ( source ) => {
	if ( ! source ) {
		return null;
	}
	try {
		const url = new URL( source, document.baseURI );
		if ( ! [ 'http:', 'https:' ].includes( url.protocol ) ) {
			return null;
		}
		url.hash = '';
		url.searchParams.delete( 'hv' );
		return url.href;
	} catch {
		return null;
	}
};

// Match URLs because a File block can have a separate download button.
const linkedTrigger = ( link ) => {
	const url = mediaUrl( link.href );
	if ( ! url ) {
		return null;
	}
	const images = document.querySelectorAll(
		'img[data-hypertyr], .hypertyr-figure img'
	);
	for ( const image of images ) {
		if (
			url === mediaUrl( image.src ) ||
			url === mediaUrl( image.currentSrc )
		) {
			const trigger = triggerOf( image );
			if ( trigger ) {
				return trigger;
			}
		}
	}
	return null;
};

const mediaTrigger = ( event ) => {
	const target = event.target;
	if ( event.type !== 'click' ) {
		return target?.tagName === 'IMG' ? triggerOf( target ) : null;
	}
	const link = target?.closest?.( 'a[href]' );
	if (
		! link ||
		( ! link.hasAttribute( 'download' ) &&
			! /\.(?:jpe?g|png|webp|avif|gif|heic)$/i.test( link.pathname ) )
	) {
		return null;
	}
	const image =
		target.tagName === 'IMG' ? target : link.querySelector( 'img' );
	return triggerOf( image ) ?? linkedTrigger( link );
};

const init = () => {
	const settings = config();
	if ( ! settings ) {
		return;
	}
	mountOverlay();
	wireLegacyHits();

	const protect =
		settings.protection === 'credited' || settings.protection === 'blocked';
	const interceptMedia = ( event ) => {
		const trigger = mediaTrigger( event );
		if ( ! trigger ) {
			return false;
		}
		event.preventDefault();
		notifyProtected( settings );
		show( settings, trigger );
		return true;
	};

	// Delegate clicks because AJAX adds images late and <a> links navigate.
	document.addEventListener( 'click', ( event ) => {
		const trigger = event.target?.closest?.( TRIGGER_SELECTOR );
		if ( trigger ) {
			event.preventDefault();
			event.stopPropagation();
			show( settings, trigger );
			return;
		}
		if ( protect && interceptMedia( event ) ) {
			return;
		}
		if ( isOutside( event.target ) ) {
			close( { restoreFocus: false } );
		}
	} );

	if ( protect ) {
		document.addEventListener( 'contextmenu', interceptMedia );
		document.addEventListener( 'dragstart', interceptMedia );
	}

	// Debounced hover/focus prefetch so clicking an expanded badge opens the popover instantaneously.
	const onIntent = ( event ) => {
		const trigger = event.target?.closest?.( '.hypertyr-badge-btn' );
		if ( trigger ) {
			schedulePrefetch( settings, trigger );
		}
	};
	document.addEventListener( 'pointerover', onIntent );
	document.addEventListener( 'focusin', onIntent );
	document.addEventListener( 'pointerout', ( event ) => {
		if ( event.target?.closest?.( '.hypertyr-badge-btn' ) ) {
			clearTimeout( prefetchTimer );
		}
	} );

	document.addEventListener( 'keydown', ( event ) => {
		if ( event.key === 'Escape' ) {
			close( { restoreFocus: true } );
		}
	} );
};

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
