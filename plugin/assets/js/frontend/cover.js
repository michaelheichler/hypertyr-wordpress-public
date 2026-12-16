/* SPDX-License-Identifier: GPL-2.0-or-later */
const PINNED_POSITIONS = new Set( [ 'fixed', 'sticky' ] );
export const OWN_ROOTS = '#hypertyr-badge-layer, #hypertyr-popover-root';
const COVER_PASSES = 3;
const PROBE_INSET = 0.5;
const PROBE_STEP = 8;

export const viewportSize = () => {
	const root = document.documentElement;
	return {
		width: root.clientWidth || window.innerWidth,
		height: root.clientHeight || window.innerHeight,
	};
};

export const isOnScreen = ( img, view ) => {
	const rect = img.getBoundingClientRect();
	return rect.bottom > 0 && rect.top < view.height;
};

export const badgeBox = ( rect, corner, size ) => {
	const left = corner.endsWith( 'r' )
		? rect.right - size.inset - size.height
		: rect.left + size.inset;
	const top = corner.startsWith( 'b' )
		? rect.bottom - size.inset - size.height
		: rect.top + size.inset;
	return { left, top, right: left + size.height, bottom: top + size.height };
};

const grow = ( box, node ) => {
	const rect = node.getBoundingClientRect();
	return {
		top: Math.min( box.top, rect.top ),
		bottom: Math.max( box.bottom, rect.bottom ),
	};
};

const inPage = ( node ) =>
	!! node && node !== document.body && node !== document.documentElement;

// Because a click-through wrapper paints nothing, its box must not hide badges.
const pinnedCover = ( hit, img ) => {
	let box = grow( { top: Infinity, bottom: -Infinity }, hit );
	for (
		let current = hit;
		inPage( current );
		current = current.parentElement
	) {
		const style = window.getComputedStyle( current );
		box = style.pointerEvents === 'none' ? box : grow( box, current );
		if ( PINNED_POSITIONS.has( style.position ) ) {
			return current.contains( img ) ? null : box;
		}
	}
	return null;
};

// Because a sticky header may paint below the badge layer, it bounds the badge.
const coverAt = ( x, y, img ) => {
	const hit = document
		.elementsFromPoint( x, y )
		.find( ( node ) => ! node.closest( OWN_ROOTS ) );
	if ( ! hit || hit === img || hit.contains( img ) ) {
		return null;
	}
	return pinnedCover( hit, img );
};

// Because a thin bar can pass between corners, the cross samples every 8 px.
const steps = ( from, to ) => {
	const out = [];
	for ( let at = from + PROBE_INSET; at < to; at += PROBE_STEP ) {
		out.push( at );
	}
	return [ ...out, to - PROBE_INSET ];
};

const probes = ( badge ) => {
	const midX = ( badge.left + badge.right ) / 2;
	const midY = ( badge.top + badge.bottom ) / 2;
	const left = badge.left + PROBE_INSET;
	const right = badge.right - PROBE_INSET;
	const top = badge.top + PROBE_INSET;
	const bottom = badge.bottom - PROBE_INSET;
	return [
		...steps( badge.top, badge.bottom ).map( ( y ) => [ midX, y ] ),
		...steps( badge.left, badge.right ).map( ( x ) => [ x, midY ] ),
		[ left, top ],
		[ right, top ],
		[ left, bottom ],
		[ right, bottom ],
	];
};

export const hidesBadge = ( badge, visible ) =>
	badge.bottom <= visible.top ||
	badge.top >= visible.bottom ||
	badge.right <= visible.left ||
	badge.left >= visible.right;

const isInside = ( [ x, y ], visible, view ) =>
	x >= Math.max( visible.left, 0 ) &&
	x < Math.min( visible.right, view.width ) &&
	y >= Math.max( visible.top, 0 ) &&
	y < Math.min( visible.bottom, view.height );

const coverOnBadge = ( img, badge, visible, view ) => {
	for ( const point of probes( badge ) ) {
		const cover = isInside( point, visible, view )
			? coverAt( point[ 0 ], point[ 1 ], img )
			: null;
		if ( cover ) {
			return cover;
		}
	}
	return null;
};

// Because one clip rect fits one side, the larger on-screen part stays.
const cut = ( visible, cover, view ) => {
	const onScreenTop = Math.max( visible.top, 0 );
	const onScreenBottom = Math.min( visible.bottom, view.height );
	const above = Math.min( cover.top, onScreenBottom ) - onScreenTop;
	const below = onScreenBottom - Math.max( cover.bottom, onScreenTop );
	if ( above <= 0 && below <= 0 ) {
		return { ...visible, bottom: visible.top };
	}
	return below >= above
		? { ...visible, top: Math.max( visible.top, cover.bottom ) }
		: { ...visible, bottom: Math.min( visible.bottom, cover.top ) };
};

export const uncovered = ( img, visible, badge ) => {
	if ( typeof document.elementsFromPoint !== 'function' ) {
		return visible;
	}
	const view = viewportSize();
	let shown = visible;
	for ( let pass = 0; pass < COVER_PASSES; pass++ ) {
		const cover = coverOnBadge( img, badge, shown, view );
		if ( ! cover ) {
			break;
		}
		shown = cut( shown, cover, view );
		if ( shown.bottom <= shown.top ) {
			break;
		}
	}
	return { ...shown, height: Math.max( 0, shown.bottom - shown.top ) };
};
