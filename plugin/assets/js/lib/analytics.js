/* SPDX-License-Identifier: GPL-2.0-or-later */
import { boot, subscribe } from './boot';

const SESSION_KEY = 'hypertyr_analytics_session';
const FLUSH_MS = 15000;
const MAX_BATCH = 50;
const TRACK = /^[a-z0-9_.-]{1,64}$/;

const BROWSERS = [
	[ 'edge', /Edg\/(\d+)/ ],
	[ 'opera', /OPR\/(\d+)/ ],
	[ 'firefox', /Firefox\/(\d+)/ ],
	[ 'chrome', /Chrome\/(\d+)/ ],
	[ 'safari', /Version\/(\d+).*Safari/ ],
];

const SYSTEMS = [
	[ 'ios', /iPhone|iPad|iPod/ ],
	[ 'android', /Android/ ],
	[ 'chromeos', /CrOS/ ],
	[ 'windows', /Windows/ ],
	[ 'macos', /Mac OS X|Macintosh/ ],
	[ 'linux', /Linux/ ],
];

export const browserOf = ( agent ) => {
	for ( const [ name, pattern ] of BROWSERS ) {
		const match = agent.match( pattern );
		if ( match ) {
			return { browser: name, browser_major: Number( match[ 1 ] ) };
		}
	}
	return { browser: 'other', browser_major: 0 };
};

export const systemOf = ( agent ) =>
	SYSTEMS.find( ( [ , pattern ] ) => pattern.test( agent ) )?.[ 0 ] ??
	'other';

export const deviceOf = ( agent, width ) => {
	if (
		/iPad|Tablet/.test( agent ) ||
		( /Android/.test( agent ) && ! /Mobile/.test( agent ) )
	) {
		return 'tablet';
	}
	return /Mobi|iPhone/.test( agent ) || width < 600 ? 'mobile' : 'desktop';
};

// Because the backend needs only coarse facts, no raw user agent leaves.
export const clientInfo = ( nav, win ) => {
	const agent = nav.userAgent ?? '';
	const width = win.innerWidth ?? 0;
	return {
		...browserOf( agent ),
		os: systemOf( agent ),
		device: deviceOf( agent, width ),
		viewport_width: width,
		pixel_ratio: win.devicePixelRatio ?? 1,
		language: nav.language ?? '',
		color_scheme: win.matchMedia?.( '(prefers-color-scheme: dark)' ).matches
			? 'dark'
			: 'light',
		touch: ( nav.maxTouchPoints ?? 0 ) > 0,
	};
};

export const trackTarget = ( element ) => {
	const name = element?.closest?.( '[data-hypertyr-track]' )?.dataset
		.hypertyrTrack;
	return name && TRACK.test( name ) ? name : null;
};

const randomSession = () =>
	Array.from(
		window.crypto.getRandomValues( new Uint8Array( 8 ) ),
		( byte ) => byte.toString( 16 ).padStart( 2, '0' )
	).join( '' );

const storedSession = () => {
	try {
		return JSON.parse( window.sessionStorage.getItem( SESSION_KEY ) );
	} catch {
		return null;
	}
};

const storeSession = ( session ) => {
	try {
		window.sessionStorage.setItem( SESSION_KEY, JSON.stringify( session ) );
	} catch {}
};

export function createTracker( { screen, send, now = () => Date.now() } ) {
	let queue = [];
	let session = storedSession();
	let ended = false;
	const fresh = ! session?.id;
	const restart = () => {
		session = { id: randomSession(), started: now() };
		storeSession( session );
		ended = false;
		queue.push( { type: 'session_start', props: { screen } } );
	};
	const push = ( type, props = {} ) => {
		if ( ended ) {
			restart();
		}
		queue.push( { type, props: { screen, ...props } } );
		if ( queue.length >= MAX_BATCH ) {
			flush();
		}
	};
	const flush = () => {
		if ( ! queue.length ) {
			return;
		}
		const events = queue;
		queue = [];
		send( { session: session.id, events } );
	};
	const end = () => {
		if ( ended ) {
			return;
		}
		push( 'session_end', {
			duration_s: Math.round( ( now() - session.started ) / 1000 ),
		} );
		flush();
		ended = true;
		storeSession( null );
	};
	if ( fresh ) {
		restart();
	}
	push( 'screen_view' );
	return { push, flush, end, session: () => session.id };
}

const beacon = ( endpoint ) => ( body ) => {
	const payload = JSON.stringify( {
		...body,
		client: clientInfo( window.navigator, window ),
	} );
	const blob = new window.Blob( [ payload ], { type: 'application/json' } );
	if ( window.navigator.sendBeacon?.( endpoint, blob ) ) {
		return;
	}
	window
		.fetch( endpoint, {
			method: 'POST',
			body: payload,
			credentials: 'same-origin',
			keepalive: true,
			headers: { 'Content-Type': 'application/json' },
		} )
		.catch( () => undefined );
};

let active = null;
let started = false;

// Because consent may change on the settings page, the tracker follows it.
export default function startTracking( screen ) {
	if ( started ) {
		return;
	}
	started = true;
	const begin = ( state ) => {
		if (
			active ||
			! state.analytics?.interaction ||
			! state.analytics?.endpoint
		) {
			return;
		}
		const tracker = createTracker( {
			screen,
			send: beacon( state.analytics.endpoint ),
		} );
		const onClick = ( event ) => {
			const target = trackTarget( event.target );
			if ( target ) {
				tracker.push( 'ui_click', { target } );
			}
		};
		const onHide = () => {
			if ( document.visibilityState === 'hidden' ) {
				tracker.end();
			}
		};
		const timer = window.setInterval( tracker.flush, FLUSH_MS );
		document.addEventListener( 'click', onClick, true );
		document.addEventListener( 'visibilitychange', onHide );
		active = () => {
			window.clearInterval( timer );
			document.removeEventListener( 'click', onClick, true );
			document.removeEventListener( 'visibilitychange', onHide );
			active = null;
		};
	};
	begin( boot() );
	subscribe( ( state ) => {
		if ( ! state.analytics?.interaction && active ) {
			active();
			return;
		}
		begin( state );
	} );
}
