/* SPDX-License-Identifier: GPL-2.0-or-later */
const WHOLE = { left: 0, top: 0, width: 100, height: 100 };

const KEYWORDS = { left: 0, top: 0, center: 50, right: 100, bottom: 100 };

const scaleOf = ( fit, natural, shown ) => {
	const across = shown.width / natural.width;
	const down = shown.height / natural.height;
	switch ( fit ) {
		case 'cover':
			return Math.max( across, down );
		case 'contain':
			return Math.min( across, down );
		case 'none':
			return 1;
		case 'scale-down':
			return Math.min( 1, across, down );
		default:
			return null;
	}
};

const offsetOf = ( token, free ) => {
	if ( token in KEYWORDS ) {
		return ( free * KEYWORDS[ token ] ) / 100;
	}
	const value = parseFloat( token );
	if ( ! Number.isFinite( value ) ) {
		return free / 2;
	}
	return token.endsWith( '%' ) ? ( free * value ) / 100 : value;
};

const axesOf = ( position ) => {
	const tokens = ( position || '' ).trim().split( /\s+/ ).filter( Boolean );
	const [ first = 'center', second = 'center' ] = tokens;
	return first === 'top' ||
		first === 'bottom' ||
		second === 'left' ||
		second === 'right'
		? [ second, first ]
		: [ first, second ];
};

export const visibleWindow = ( natural, shown, fit, position ) => {
	if ( ! natural?.width || ! natural?.height ) {
		return WHOLE;
	}
	const scale = scaleOf( fit, natural, shown );
	if ( ! scale ) {
		return WHOLE;
	}
	const content = {
		width: natural.width * scale,
		height: natural.height * scale,
	};
	const [ across, down ] = axesOf( position );
	const left = offsetOf( across, shown.width - content.width );
	const top = offsetOf( down, shown.height - content.height );
	return {
		left: ( -left / content.width ) * 100,
		top: ( -top / content.height ) * 100,
		width: ( shown.width / content.width ) * 100,
		height: ( shown.height / content.height ) * 100,
	};
};
