/* SPDX-License-Identifier: GPL-2.0-or-later */
import { element } from './dom';
import {
	OWN_ROOTS,
	badgeBox,
	hidesBadge,
	isOnScreen,
	uncovered,
	viewportSize,
} from './cover';
import { versionSource } from '../lib/imageVersion';
import { badgeDimensions, DEFAULT_BADGE_PX } from '../lib/badgeSize';

const LAYER_ID = 'hypertyr-badge-layer';
const IMAGE_SELECTOR = 'img[data-hypertyr]';
const LEGACY_TRIGGER_SELECTOR = '.hypertyr-badge-btn, .hypertyr-hit';
const MIN_BOX_PX = 24;
const CLIP_OVERFLOWS = new Set( [ 'hidden', 'clip', 'scroll', 'auto' ] );

const imageToSlot = new WeakMap();
const slotToImage = new WeakMap();
const triggerToImage = new WeakMap();
const trackedImages = new Set();

let layerEl = null;
let rafId = 0;
let fullPass = false;
let resizeObserver = null;
let intersectionObserver = null;
let mutationObserver = null;
let mounted = false;

const ensureLayer = () => {
	if ( layerEl && layerEl.isConnected ) {
		return layerEl;
	}
	let existing = document.getElementById( LAYER_ID );
	if ( ! existing ) {
		existing = element( 'div', 'hypertyr-badge-layer' );
		existing.id = LAYER_ID;
		document.body.append( existing );
	}
	layerEl = existing;
	return layerEl;
};

const isLegacyWrapped = ( img ) => !! img.closest( '.hypertyr-figure' );

const isInsideFixed = ( node ) => {
	let parent = node?.parentElement;
	while (
		parent &&
		parent !== document.body &&
		parent !== document.documentElement
	) {
		const pos = window.getComputedStyle( parent ).position;
		if ( pos === 'fixed' ) {
			return true;
		}
		parent = parent.parentElement;
	}
	return false;
};

const clippedRect = ( img, imgRect ) => {
	let left = imgRect.left;
	let top = imgRect.top;
	let right = imgRect.right;
	let bottom = imgRect.bottom;
	let parent = img.parentElement;
	while (
		parent &&
		parent !== document.body &&
		parent !== document.documentElement
	) {
		const style = window.getComputedStyle( parent );
		const ox = style.overflowX || style.overflow;
		const oy = style.overflowY || style.overflow;
		if ( CLIP_OVERFLOWS.has( ox ) || CLIP_OVERFLOWS.has( oy ) ) {
			const box = parent.getBoundingClientRect();
			if ( CLIP_OVERFLOWS.has( ox ) ) {
				left = Math.max( left, box.left );
				right = Math.min( right, box.right );
			}
			if ( CLIP_OVERFLOWS.has( oy ) ) {
				top = Math.max( top, box.top );
				bottom = Math.min( bottom, box.bottom );
			}
		}
		parent = parent.parentElement;
	}
	return {
		left,
		top,
		right,
		bottom,
		width: Math.max( 0, right - left ),
		height: Math.max( 0, bottom - top ),
	};
};

const badgeSize = ( slot, width ) => {
	const button = slot.querySelector( '.hypertyr-badge-btn' );
	const height = button?.style.getPropertyValue( '--hypertyr-badge-h' );
	return badgeDimensions( width, parseFloat( height ) || DEFAULT_BADGE_PX );
};

// Because a positioned body would narrow the clip, the layer spans the page.
const spanPage = ( layer ) => {
	const shift = layer.getBoundingClientRect().left + window.scrollX;
	if ( Math.abs( shift ) > 0.5 ) {
		const left = parseFloat( layer.style.left ) || 0;
		layer.style.left = `${ left - shift }px`;
	}
	layer.style.width = `${ document.documentElement.clientWidth }px`;
};

const isVisuallyHidden = ( img ) => {
	const style = window.getComputedStyle( img );
	if (
		style.display === 'none' ||
		style.visibility === 'hidden' ||
		style.visibility === 'collapse'
	) {
		return true;
	}
	const opacity = parseFloat( style.opacity );
	return Number.isFinite( opacity ) && opacity <= 0.01;
};

const synthesizeFallbackButton = ( img ) => {
	const btn = element( 'button', 'hypertyr-badge-btn' );
	btn.type = 'button';
	btn.dataset.tone = img.dataset.hypertyrTone || 'declared';
	btn.dataset.scheme = img.dataset.hypertyrScheme || 'dark';
	btn.dataset.checked = img.dataset.hypertyrChecked || '0';
	const title = img.dataset.hypertyrTitle || 'Image provenance';
	btn.dataset.title = title;
	const height = parseInt( img.dataset.hypertyrH, 10 ) || DEFAULT_BADGE_PX;
	btn.style.setProperty( '--hypertyr-badge-h', `${ height }px` );
	btn.setAttribute( 'aria-haspopup', 'dialog' );
	btn.setAttribute( 'aria-expanded', 'false' );
	btn.setAttribute( 'aria-label', title );
	const shell = element( 'span', 'hypertyr-badge-shell' );
	const medal = element( 'span', 'hypertyr-badge-medal' );
	medal.textContent = title.slice( 0, 2 );
	shell.append( medal );
	btn.append( shell );
	return btn;
};

const cloneBadgeFor = ( layer, img ) => {
	const id = img.dataset.hypertyr;
	const tpl = layer.querySelector( `template[data-hypertyr-tpl="${ id }"]` );
	if ( tpl?.content?.firstElementChild ) {
		return tpl.content.firstElementChild.cloneNode( true );
	}
	return synthesizeFallbackButton( img );
};

const positionSlot = ( img, slot, origin ) => {
	if ( ! img.isConnected ) {
		slot.remove();
		trackedImages.delete( img );
		imageToSlot.delete( img );
		return;
	}

	const rect = img.getBoundingClientRect();
	if (
		rect.width < MIN_BOX_PX ||
		rect.height < MIN_BOX_PX ||
		isVisuallyHidden( img )
	) {
		slot.hidden = true;
		return;
	}

	const corner = slot.dataset.corner || 'br';
	const size = badgeSize( slot, rect.width );
	const badge = badgeBox( rect, corner, size );
	const visible = uncovered( img, clippedRect( img, rect ), badge );
	if ( visible.width < MIN_BOX_PX || visible.height < MIN_BOX_PX ) {
		slot.hidden = true;
		return;
	}

	const fixed = isInsideFixed( img );
	slot.hidden = false;
	slot.inert = hidesBadge( badge, visible );
	if ( fixed ) {
		slot.dataset.fixed = '1';
		slot.style.left = `${ rect.left }px`;
		slot.style.top = `${ rect.top }px`;
	} else {
		delete slot.dataset.fixed;
		slot.style.left = `${ rect.left - origin.left }px`;
		slot.style.top = `${ rect.top - origin.top }px`;
	}
	slot.style.width = `${ rect.width }px`;
	slot.style.height = `${ rect.height }px`;

	const clipTop = Math.max( 0, visible.top - rect.top );
	const clipRight = Math.max( 0, rect.right - visible.right );
	const clipBottom = Math.max( 0, rect.bottom - visible.bottom );
	const clipLeft = Math.max( 0, visible.left - rect.left );
	if (
		clipTop > 0.5 ||
		clipRight > 0.5 ||
		clipBottom > 0.5 ||
		clipLeft > 0.5
	) {
		slot.style.clipPath = `inset(${ clipTop }px ${ clipRight }px ${ clipBottom }px ${ clipLeft }px)`;
	} else {
		slot.style.clipPath = '';
	}
	if ( size.tile ) {
		slot.dataset.tile = size.tile;
	} else {
		delete slot.dataset.tile;
	}
};

export const repositionAll = ( onScreenOnly = false ) => {
	if ( ! trackedImages.size ) {
		return;
	}
	const layer = ensureLayer();
	if ( ! onScreenOnly ) {
		spanPage( layer );
	}
	const origin = layer.getBoundingClientRect();
	const view = onScreenOnly ? viewportSize() : null;
	trackedImages.forEach( ( img ) => {
		const slot = imageToSlot.get( img );
		if ( slot && ( ! view || isOnScreen( img, view ) ) ) {
			positionSlot( img, slot, origin );
		}
	} );
};

const schedule = ( full ) => {
	fullPass = fullPass || full;
	if ( rafId ) {
		return;
	}
	rafId = window.requestAnimationFrame( () => {
		rafId = 0;
		const onScreenOnly = ! fullPass;
		fullPass = false;
		repositionAll( onScreenOnly );
	} );
};

export const scheduleReposition = () => schedule( true );

// Because page scroll moves images under pinned headers, only their clip changes.
const onScroll = ( event ) => {
	const page =
		event.target === document || event.target === document.documentElement;
	schedule( ! page );
};

// Because a bar can close without moving content, its toggle re-runs the clip.
const onMutations = ( records ) => {
	let added = false;
	let toggled = false;
	records.forEach( ( record ) => {
		if ( record.type === 'attributes' ) {
			toggled = toggled || ! record.target.closest?.( OWN_ROOTS );
			return;
		}
		record.addedNodes.forEach( ( node ) => {
			if ( node.nodeType === 1 && node.id !== LAYER_ID ) {
				scanRoot( node );
				added = true;
			}
		} );
		added = added || record.removedNodes.length > 0;
	} );
	if ( added || toggled ) {
		schedule( added );
	}
};

const attachImage = ( img ) => {
	if ( ! img || isLegacyWrapped( img ) || imageToSlot.has( img ) ) {
		return;
	}
	const id = img.dataset.hypertyr;
	if ( ! id ) {
		return;
	}
	const layer = ensureLayer();
	const slot = element( 'div', 'hypertyr-badge-slot' );
	slot.dataset.hypertyr = id;
	slot.dataset.corner = img.dataset.corner || 'br';
	if ( img.dataset.renderVersion ) {
		slot.dataset.renderVersion = img.dataset.renderVersion;
	}
	if ( img.dataset.hypertyrKey ) {
		slot.dataset.hypertyrFor = img.dataset.hypertyrKey;
	}
	slot.hidden = true;

	const button = cloneBadgeFor( layer, img );
	if ( img.dataset.hypertyrOpacity ) {
		button.style.setProperty(
			'--hypertyr-badge-opacity',
			img.dataset.hypertyrOpacity
		);
	}
	slot.append( button );
	layer.append( slot );

	imageToSlot.set( img, slot );
	slotToImage.set( slot, img );
	triggerToImage.set( button, img );
	trackedImages.add( img );

	resizeObserver?.observe( img );
	intersectionObserver?.observe( img );
};

const scanRoot = ( root ) => {
	if ( ! root ) {
		return;
	}
	if ( root.nodeType === 1 && root.matches?.( IMAGE_SELECTOR ) ) {
		attachImage( root );
	}
	root.querySelectorAll?.( IMAGE_SELECTOR ).forEach( attachImage );
};

export const imageOf = ( trigger ) => {
	if ( ! trigger ) {
		return null;
	}
	const direct = triggerToImage.get( trigger );
	if ( direct ) {
		return direct;
	}
	const slot = trigger.closest?.( '.hypertyr-badge-slot' );
	if ( slot && slotToImage.has( slot ) ) {
		return slotToImage.get( slot );
	}
	return (
		trigger.closest?.( '.hypertyr-figure' )?.querySelector( 'img' ) ?? null
	);
};

export const triggerOf = ( img ) => {
	if ( ! img ) {
		return null;
	}
	const slot = imageToSlot.get( img );
	if ( slot ) {
		return slot.querySelector( '.hypertyr-badge-btn' );
	}
	return (
		img
			.closest?.( '.hypertyr-figure' )
			?.querySelector( LEGACY_TRIGGER_SELECTOR ) ?? null
	);
};

export const metaOf = ( trigger ) => {
	if ( ! trigger ) {
		return null;
	}
	const img = imageOf( trigger );
	const slot = trigger.closest?.( '.hypertyr-badge-slot' );
	if ( slot && img ) {
		return {
			id: img.dataset.hypertyr || slot.dataset.hypertyr || '',
			renderVersion:
				img.dataset.renderVersion || slot.dataset.renderVersion || '',
			frame: img,
			img,
			slot,
			isConnected: () => img.isConnected && trigger.isConnected,
		};
	}
	const figure = trigger.closest?.( '.hypertyr-figure' );
	if ( figure ) {
		return {
			id: figure.dataset.hypertyr || '',
			renderVersion: figure.dataset.renderVersion || '',
			frame: figure,
			img: figure.querySelector( 'img' ),
			slot: null,
			isConnected: () => figure.isConnected,
		};
	}
	return null;
};

export const syncRenderVersion = ( id, version ) => {
	if ( ! version ) {
		return;
	}
	document.querySelectorAll( IMAGE_SELECTOR ).forEach( ( img ) => {
		if (
			img.dataset.hypertyr !== id ||
			img.dataset.renderVersion === version
		) {
			return;
		}
		img.dataset.renderVersion = version;
		const slot = imageToSlot.get( img );
		if ( slot ) {
			slot.dataset.renderVersion = version;
		}
		versionSource( img, version );
		const picture = img.closest( 'picture' );
		if ( picture ) {
			picture
				.querySelectorAll( 'source[srcset]' )
				.forEach( ( source ) => versionSource( source, version ) );
		}
	} );
	document.querySelectorAll( '.hypertyr-figure' ).forEach( ( figure ) => {
		if (
			figure.dataset.hypertyr !== id ||
			figure.dataset.renderVersion === version
		) {
			return;
		}
		figure.dataset.renderVersion = version;
		figure
			.querySelectorAll( 'img, source[srcset]' )
			.forEach( ( node ) => versionSource( node, version ) );
	} );
};

export const mountOverlay = () => {
	if ( mounted ) {
		scanRoot( document );
		repositionAll();
		return;
	}
	mounted = true;

	if ( 'ResizeObserver' in window ) {
		resizeObserver = new window.ResizeObserver( scheduleReposition );
		resizeObserver.observe( document.documentElement );
	}
	if ( 'IntersectionObserver' in window ) {
		intersectionObserver = new window.IntersectionObserver(
			scheduleReposition,
			{ threshold: [ 0, 0.01, 0.5, 1 ] }
		);
	}
	if ( 'MutationObserver' in window ) {
		mutationObserver = new window.MutationObserver( onMutations );
		mutationObserver.observe( document.body, {
			childList: true,
			subtree: true,
			attributes: true,
			attributeFilter: [ 'hidden', 'class', 'style' ],
		} );
	}

	window.addEventListener( 'resize', scheduleReposition, { passive: true } );
	document.addEventListener( 'scroll', onScroll, {
		capture: true,
		passive: true,
	} );
	document.addEventListener(
		'load',
		( event ) => {
			if ( event.target?.matches?.( IMAGE_SELECTOR ) ) {
				attachImage( event.target );
				scheduleReposition();
			}
		},
		true
	);
	document.addEventListener( 'transitionend', scheduleReposition, true );
	document.addEventListener( 'animationend', scheduleReposition, true );

	scanRoot( document );
	repositionAll();
};

export const unmountOverlayForTest = () => {
	if ( rafId ) {
		window.cancelAnimationFrame( rafId );
		rafId = 0;
	}
	fullPass = false;
	resizeObserver?.disconnect();
	intersectionObserver?.disconnect();
	mutationObserver?.disconnect();
	resizeObserver = null;
	intersectionObserver = null;
	mutationObserver = null;
	trackedImages.forEach( ( img ) => {
		const slot = imageToSlot.get( img );
		slot?.remove();
		imageToSlot.delete( img );
	} );
	trackedImages.clear();
	layerEl = null;
	mounted = false;
};
