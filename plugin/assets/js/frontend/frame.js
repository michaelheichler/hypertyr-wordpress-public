/* SPDX-License-Identifier: GPL-2.0-or-later */
import { visibleWindow } from './crop';

const WHOLE_SPAN = 100;
const CENTRED = 50;

export const naturalOf = ( image ) => ( {
	width: image.naturalWidth,
	height: image.naturalHeight,
} );

export const viewOf = ( image, shown ) => {
	const style = window.getComputedStyle( image );
	return visibleWindow(
		naturalOf( image ),
		shown,
		style.objectFit,
		style.objectPosition
	);
};

const settle = ( start, span, from, size, margin ) => {
	if ( span >= WHOLE_SPAN ) {
		return start;
	}
	const nearStart = from + size / 2 < CENTRED;
	const low = nearStart ? from - margin : from;
	const high = nearStart ? from + size : from + size + margin;
	const whole = Math.min( Math.max( start, high - span ), low );
	return Math.min( Math.max( whole, 0 ), WHOLE_SPAN - span );
};

const percentOf = ( start, span ) =>
	Math.abs( WHOLE_SPAN - span ) < 1e-9
		? CENTRED
		: Math.round( ( start / ( WHOLE_SPAN - span ) ) * 100000 ) / 1000;

const restoreAuthorPosition = ( image ) => {
	if ( image.dataset.hypertyrPosition !== undefined ) {
		image.style.objectPosition = image.dataset.hypertyrPosition;
	}
};

export const keepWhole = ( image, shown, label, marginShare ) => {
	restoreAuthorPosition( image );
	const view = viewOf( image, shown );
	if ( view.width >= WHOLE_SPAN && view.height >= WHOLE_SPAN ) {
		return;
	}
	const natural = naturalOf( image );
	const marginDown = marginShare * label.height;
	const marginAcross = ( marginDown * natural.height ) / natural.width;
	const left = settle(
		view.left,
		view.width,
		label.left,
		label.width,
		marginAcross
	);
	const top = settle(
		view.top,
		view.height,
		label.top,
		label.height,
		marginDown
	);
	if ( image.dataset.hypertyrPosition === undefined ) {
		image.dataset.hypertyrPosition = image.style.objectPosition || '';
	}
	image.style.objectPosition = `${ percentOf(
		left,
		view.width
	) }% ${ percentOf( top, view.height ) }%`;
};
