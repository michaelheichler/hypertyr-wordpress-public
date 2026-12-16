/* SPDX-License-Identifier: GPL-2.0-or-later */
import { boot } from '../lib/boot';
import { wizardActive } from './active';
import { addToBatch } from './batch';
import { announceArrival, requestDialog } from './channel';

const MEDIA_ROUTE = /^\/wp\/v2\/media(?:\?|$)/;
const WIZARD_ROUTE = /^\/hypertyr\/v1\/wizard(?:\?|$)/;

// Because the block editor may upload a drop one file after the other.
const BATCH_GAP_MS = 3000;

const labelable = ( mime ) =>
	( boot().uploadWizard?.mimes ?? [] ).includes( mime );

const withSession = ( path, sessionId ) =>
	`${ path }${
		path.includes( '?' ) ? '&' : '?'
	}hypertyr_wizard=${ encodeURIComponent( sessionId ) }`;

const isLabelableUpload = ( { method = 'GET', path = '', body } ) =>
	method.toUpperCase() === 'POST' &&
	MEDIA_ROUTE.test( path ) &&
	body instanceof window.FormData &&
	labelable( body.get( 'file' )?.type );

const endsSession = ( { method = 'GET', path = '', headers = {} } ) =>
	( headers[ 'X-HTTP-Method-Override' ] ?? method ).toUpperCase() ===
		'DELETE' && WIZARD_ROUTE.test( path );

// Because parallel uploads of one drop must land in one wizard session.
export function joinCoreUploads( startSession ) {
	let batch = null;

	const enter = () => {
		batch ??= {
			session: startSession()
				.then( ( read ) => read?.session?.id ?? null )
				.catch( () => null ),
			pending: 0,
			opened: false,
		};
		batch.pending += 1;
		return batch;
	};

	const leave = ( current ) => {
		current.pending -= 1;
		if ( current.pending > 0 ) {
			return;
		}
		window.setTimeout( () => {
			if ( batch === current && current.pending === 0 ) {
				batch = null;
			}
		}, BATCH_GAP_MS );
	};

	const arrived = ( current, media ) => {
		if ( ! labelable( media?.mime_type ) ) {
			return;
		}
		addToBatch( media.id );
		if ( ! current.opened ) {
			current.opened = true;
			requestDialog( null );
		}
		announceArrival();
	};

	return async ( options, next ) => {
		if ( endsSession( options ) ) {
			batch = null;
		}
		if ( ! wizardActive() || ! isLabelableUpload( options ) ) {
			return next( options );
		}
		const current = enter();
		try {
			const sessionId = await current.session;
			if ( ! sessionId ) {
				return await next( options );
			}
			const media = await next( {
				...options,
				path: withSession( options.path, sessionId ),
			} );
			arrived( current, media );
			return media;
		} finally {
			leave( current );
		}
	};
}
