/* SPDX-License-Identifier: GPL-2.0-or-later */
const QUIET_ZONE = 4;
const NS = 'http://www.w3.org/2000/svg';

export const qrPath = ( rows ) =>
	rows
		.flatMap( ( row, y ) =>
			[ ...row ].map( ( bit, x ) =>
				bit === '1'
					? `M${ x + QUIET_ZONE } ${ y + QUIET_ZONE }h1v1h-1z`
					: ''
			)
		)
		.join( '' );

export const qrSvg = ( rows, label ) => {
	const size = rows.length + 2 * QUIET_ZONE;
	const svg = document.createElementNS( NS, 'svg' );
	svg.setAttribute( 'viewBox', `0 0 ${ size } ${ size }` );
	svg.setAttribute( 'role', 'img' );
	svg.setAttribute( 'aria-label', label );
	svg.setAttribute( 'shape-rendering', 'crispEdges' );
	const path = document.createElementNS( NS, 'path' );
	path.setAttribute( 'd', qrPath( rows ) );
	svg.append( path );
	return svg;
};
