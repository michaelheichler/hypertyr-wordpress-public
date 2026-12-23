/* SPDX-License-Identifier: GPL-2.0-or-later */
export const PILL = 'pill';

const STEP_NAME = /-hbadge(-?\d+)(m?)-\d+x\d+\.[a-z0-9]+$/i;
const MARK = 'm';

// Because the signed index and mark flag name a step, never its position.
export const stepKey = ( file ) => {
	const match = STEP_NAME.exec( file ?? '' );
	return match ? `${ match[ 1 ] }${ match[ 2 ] }` : null;
};

export const isTwinKey = ( key ) => key?.endsWith( MARK ) ?? false;

export const wordKey = ( key ) =>
	isTwinKey( key ) ? key.slice( 0, -MARK.length ) : key;

// Because only small word steps carry a mark twin, larger renditions lack some.
export const ladderStep = ( ladder, key ) =>
	( ladder ?? [] ).find( ( step ) => stepKey( step.file ) === key ) ??
	( ladder ?? [] ).find(
		( step ) => stepKey( step.file ) === wordKey( key )
	);

// Because plain permalinks carry the Badge route in rest_route, not the path.
const routeOf = ( url ) => {
	try {
		return new URL( url, document.baseURI ).searchParams.get(
			'rest_route'
		);
	} catch {
		return null;
	}
};

const isRoute = ( url ) =>
	routeOf( url ) !== null || /\/wp-json\//.test( url ?? '' );

export const fileOf = ( url ) => {
	try {
		const route = routeOf( url );
		if ( route !== null ) {
			return route.split( '/' ).pop();
		}
		const { pathname } = new URL( url, document.baseURI );
		return decodeURIComponent( pathname.split( '/' ).pop() );
	} catch {
		return '';
	}
};

const renamed = ( url, name ) => {
	if ( isRoute( url ) ) {
		return null;
	}
	const parsed = new URL( url, document.baseURI );
	const folder = parsed.pathname.slice(
		0,
		parsed.pathname.lastIndexOf( '/' ) + 1
	);
	parsed.pathname = folder + encodeURIComponent( name );
	return parsed.href;
};

const sourcesOf = ( renditions ) => {
	const sources = {};
	Object.entries( renditions ).forEach( ( [ file, entry ] ) => {
		sources[ file ] = { file, key: PILL };
		( entry?.ladder ?? [] ).forEach( ( step ) => {
			sources[ step.file ] = { file, key: stepKey( step.file ) };
		} );
	} );
	return sources;
};

// Because a step without a stored file yet answers at its Badge route URL.
const stepUrl = ( url, step ) =>
	step ? ( step.url ?? renamed( url, step.file ) ) : null;

const urlAt = ( url, renditions, source, key ) =>
	key === PILL
		? renamed( url, source.file )
		: stepUrl( url, ladderStep( renditions[ source.file ]?.ladder, key ) );

const mapSrcset = ( srcset, renditions, key ) => {
	const sources = sourcesOf( renditions );
	return srcset
		.split( ',' )
		.map( ( candidate ) => candidate.trim().split( /\s+/ ) )
		.filter( ( [ url ] ) => url )
		.flatMap( ( [ url, ...descriptor ] ) => {
			const source = sources[ fileOf( url ) ];
			const next = source && urlAt( url, renditions, source, key );
			return next ? [ [ next, ...descriptor ].join( ' ' ) ] : [];
		} )
		.join( ', ' );
};

const srcFile = ( image ) => fileOf( image.getAttribute( 'src' ) ?? '' );

export const entryFor = ( renditions, name ) => {
	const source = sourcesOf( renditions )[ name ];
	return source ? renditions[ source.file ] : undefined;
};

export const stepShown = ( image, renditions ) =>
	sourcesOf( renditions )[ srcFile( image ) ]?.key ?? PILL;

const srcAt = ( image, renditions, key ) => {
	const src = image.getAttribute( 'src' );
	const source = sourcesOf( renditions )[ fileOf( src ) ];
	const ladder = renditions[ source?.file ]?.ladder ?? [];
	const last = key === PILL ? null : ladder[ ladder.length - 1 ];
	const next =
		source &&
		( urlAt( src, renditions, source, key ) ?? stepUrl( src, last ) );
	return next || src;
};

const toStep = ( image, renditions, key ) => {
	const src = image.getAttribute( 'src' );
	const srcset = image.getAttribute( 'srcset' );
	if ( stepShown( image, renditions ) === PILL ) {
		image.dataset.hypertyrSrc = src;
		if ( srcset !== null ) {
			image.dataset.hypertyrSrcset = srcset;
		}
	}
	image.setAttribute( 'src', srcAt( image, renditions, key ) );
	if ( srcset !== null ) {
		image.setAttribute( 'srcset', mapSrcset( srcset, renditions, key ) );
	}
};

const toPills = ( image, renditions ) => {
	const { hypertyrSrc, hypertyrSrcset } = image.dataset;
	delete image.dataset.hypertyrSrc;
	delete image.dataset.hypertyrSrcset;
	if ( hypertyrSrc !== undefined ) {
		image.setAttribute( 'src', hypertyrSrc );
		if ( hypertyrSrcset !== undefined ) {
			image.setAttribute( 'srcset', hypertyrSrcset );
		}
		return;
	}
	const srcset = image.getAttribute( 'srcset' );
	image.setAttribute( 'src', srcAt( image, renditions, PILL ) );
	if ( srcset !== null ) {
		image.setAttribute( 'srcset', mapSrcset( srcset, renditions, PILL ) );
	}
};

export const showStep = ( image, renditions, key ) => {
	if ( key === stepShown( image, renditions ) ) {
		return;
	}
	if ( key === PILL ) {
		toPills( image, renditions );
	} else {
		toStep( image, renditions, key );
	}
};
