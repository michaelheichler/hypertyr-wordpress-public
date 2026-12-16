/* SPDX-License-Identifier: GPL-2.0-or-later */
import {
	ARTWORK_BLEED,
	MARGIN_SHARE,
	MEDAL_MARGIN_SHARE,
	pillPasses,
} from './chooser';
import { keepWhole, naturalOf, viewOf } from './frame';
import { askedDiameter, pickStep } from './ladder';
import {
	entryFor,
	fileOf,
	ladderStep,
	PILL,
	showStep,
	stepKey,
	stepShown,
} from './twins';

// Because the markup already shows the twins there, the pill never flips back.
const CROPPED_GALLERY = '.wp-block-gallery.is-cropped';
// Because a shifted object position leaves sub-pixel rounding at the edge.
const EDGE_SLACK = 0.5;

const sourceName = ( image ) => fileOf( image.currentSrc || image.src );

const boxOf = ( hit ) => {
	const parts = ( hit.dataset.box ?? '' ).split( ',' ).map( Number );
	if ( parts.length !== 4 || ! parts.every( Number.isFinite ) ) {
		return null;
	}
	const [ left, top, width, height ] = parts;
	return { left, top, width, height };
};

const CAPSULE_SIDES = [ 'left', 'top', 'width', 'height' ];

// Because an edge-cut reframe scales ring and capsule alike, the ratio holds.
const capsuleInRing = ( capsule, ring ) => {
	if ( ! Array.isArray( capsule ) || ! Array.isArray( ring ) ) {
		return null;
	}
	const [ left, top, width, height ] = capsule;
	const [ ringLeft, ringTop, ringWidth, ringHeight ] = ring;
	if ( ! ringWidth || ! ringHeight ) {
		return null;
	}
	return [
		( ( left - ringLeft ) / ringWidth ) * 100,
		( ( top - ringTop ) / ringHeight ) * 100,
		( width / ringWidth ) * 100,
		( height / ringHeight ) * 100,
	];
};

const syncCapsule = ( ring, capsule ) =>
	CAPSULE_SIDES.forEach( ( side, index ) => {
		const name = `--hypertyr-capsule-${ side }`;
		if ( capsule ) {
			ring.style.setProperty( name, `${ capsule[ index ] }%` );
		} else {
			ring.style.removeProperty( name );
		}
	} );

const syncRings = ( hit, rings, capsules ) => {
	if ( ! Array.isArray( rings ) ) {
		return;
	}
	const shown = Array.from( hit.querySelectorAll( '.hypertyr-hit__ring' ) );
	shown.slice( rings.length ).forEach( ( ring ) => ring.remove() );
	rings.forEach( ( [ left, top, width, height ], index ) => {
		let ring = shown[ index ];
		if ( ! ring ) {
			ring = hit.ownerDocument.createElement( 'span' );
			ring.className = 'hypertyr-hit__ring';
			hit.appendChild( ring );
		}
		Object.assign( ring.style, {
			left: `${ left }%`,
			top: `${ top }%`,
			width: `${ width }%`,
			height: `${ height }%`,
		} );
		syncCapsule( ring, capsules[ index ] ?? null );
	} );
};

const overlaps = ( start, size, span ) => start < span && start + size > 0;

const overhangs = ( start, size, span ) =>
	start < -EDGE_SLACK || start + size > span + EDGE_SLACK;

const clip = ( start, size, span ) => {
	const from = Math.max( start, 0 );
	return { start: from, size: Math.min( start + size, span ) - from };
};

const tuck = ( start, size, span ) => {
	const fit = Math.min( size, span );
	return { start: Math.min( Math.max( start, 0 ), span - fit ), size: fit };
};

const pillOnImage = ( image, shown, box ) => {
	const view = viewOf( image, shown );
	return {
		left: ( ( box.left - view.left ) / view.width ) * shown.width,
		top: ( ( box.top - view.top ) / view.height ) * shown.height,
		width: ( box.width / view.width ) * shown.width,
		height: ( box.height / view.height ) * shown.height,
	};
};

const reframe = ( rings, pill, across, down ) =>
	rings.map( ( [ left, top, width, height ] ) => [
		( ( pill.left + ( pill.width * left ) / 100 - across.start ) /
			across.size ) *
			100,
		( ( pill.top + ( pill.height * top ) / 100 - down.start ) /
			down.size ) *
			100,
		( pill.width * width ) / across.size,
		( pill.height * height ) / down.size,
	] );

const clipToImage = ( hit, shown, across, down ) => {
	const insets = [
		-down.start,
		across.start + across.size - shown.width,
		down.start + down.size - shown.height,
		-across.start,
	];
	hit.style.setProperty(
		'--hypertyr-cut',
		insets.map( ( inset ) => `${ inset }px` ).join( ' ' )
	);
	hit.dataset.cut = '';
};

const fitPill = ( hit, pill, shown, { rings, capsule } ) => {
	const visible =
		overlaps( pill.left, pill.width, shown.width ) &&
		overlaps( pill.top, pill.height, shown.height );
	const cut =
		! visible ||
		overhangs( pill.left, pill.width, shown.width ) ||
		overhangs( pill.top, pill.height, shown.height );
	const settle = visible ? clip : tuck;
	const across = settle( pill.left, pill.width, shown.width );
	const down = settle( pill.top, pill.height, shown.height );
	delete hit.dataset.cut;
	hit.style.removeProperty( '--hypertyr-cut' );
	if ( cut ) {
		clipToImage( hit, shown, across, down );
	}
	const keepsRings = visible && cut && Array.isArray( rings );
	const capsules = Array.isArray( rings )
		? rings.map( ( ring ) => capsuleInRing( capsule, ring ) )
		: [];
	syncRings(
		hit,
		keepsRings ? reframe( rings, pill, across, down ) : rings,
		capsules
	);
	return { across, down };
};

const measured = ( image, shown ) => {
	const natural = naturalOf( image );
	const view = viewOf( image, shown );
	const content = ( shown.width * 100 ) / view.width;
	return {
		natural,
		content,
		scale: content / natural.width,
		window: {
			width: Math.min( shown.width, content ),
			height: Math.min(
				shown.height,
				( shown.height * 100 ) / view.height
			),
		},
	};
};

// Because the credit capsule carries no word, the pill test reads the pill alone.
const pillPassesIn = ( { natural, scale, window }, entry ) => {
	const pill = entry.pill ?? entry;
	return pillPasses( {
		boxWidth: ( pill.width * natural.width ) / 100,
		boxHeight: ( pill.height * natural.height ) / 100,
		scale,
		windowWidth: window.width,
		windowHeight: window.height,
	} );
};

const FULL_RING = [ 0, 0, 100, 100 ];

// Because both margins scale with the Label box height on screen.
const marginShareOf = ( label, isPill ) => {
	if ( isPill ) {
		return MARGIN_SHARE / ARTWORK_BLEED;
	}
	const [ , , , discHeight ] = label.rings?.[ 0 ] ?? FULL_RING;
	return ( MEDAL_MARGIN_SHARE * discHeight ) / 100;
};

const chosenLabel = ( hit, image, shown, entry, renditions ) => {
	if ( ! image.naturalWidth || ! image.naturalHeight ) {
		return (
			ladderStep( entry.ladder, stepShown( image, renditions ) ) ?? entry
		);
	}
	const view = measured( image, shown );
	const passes =
		! image.closest( CROPPED_GALLERY ) && pillPassesIn( view, entry );
	const label = passes
		? entry
		: entry.ladder[
				pickStep( entry.ladder, view, askedDiameter( hit, view ) )
		  ];
	showStep( image, renditions, passes ? PILL : stepKey( label.file ) );
	keepWhole( image, shown, label, marginShareOf( label, passes ) );
	return label;
};

export const place = ( hit, renditions ) => {
	const figure = hit.closest( '.hypertyr-figure' );
	const image = figure?.querySelector( 'img' );
	if ( ! image ) {
		return;
	}
	const entry = renditions
		? entryFor( renditions, sourceName( image ) )
		: boxOf( hit );
	if ( ! entry ) {
		hit.hidden = !! renditions;
		return;
	}
	const shown = image.getBoundingClientRect();
	if ( ! shown.width || ! shown.height ) {
		return;
	}
	hit.hidden = false;
	const box = entry.ladder?.length
		? chosenLabel( hit, image, shown, entry, renditions )
		: entry;
	const pill = pillOnImage( image, shown, box );
	const { across, down } = fitPill( hit, pill, shown, box );
	const frame = figure.getBoundingClientRect();
	hit.style.left = `${ shown.left - frame.left + across.start }px`;
	hit.style.top = `${ shown.top - frame.top + down.start }px`;
	hit.style.width = `${ across.size }px`;
	hit.style.height = `${ down.size }px`;
};
