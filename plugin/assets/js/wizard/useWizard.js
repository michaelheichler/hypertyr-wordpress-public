/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	decideWizard,
	endSettledWizard,
	endWizard,
	fetchWizard,
	startWizard,
} from '../lib/api';
import { boot } from '../lib/boot';
import { STEP, UPLOAD, settledUploads, stepOf } from './step';
import { addToBatch, clearBatch, resumes } from './batch';
import { onArrival } from './channel';
import uploadFile from './uploadFile';

const POLL_MS = 1500;

const isImage = ( file ) => /^image\//.test( file.type );

const queued = ( file, index ) => ( {
	key: `${ Date.now() }-${ index }-${ file.name }`,
	file,
	name: file.name,
	preview: isImage( file ) ? window.URL.createObjectURL( file ) : '',
	progress: 0,
	status: UPLOAD.queued,
	error: '',
	id: 0,
	session: '',
} );

const tooLarge = ( file ) =>
	boot().uploadMax > 0 && file.size > boot().uploadMax;

function useUploads() {
	const [ uploads, setUploads ] = useState( [] );
	const patch = useCallback(
		( key, change ) =>
			setUploads( ( list ) =>
				list.map( ( item ) =>
					item.key === key ? { ...item, ...change } : item
				)
			),
		[]
	);
	const clear = useCallback( () => {
		setUploads( ( list ) => {
			list.forEach(
				( item ) =>
					item.preview && window.URL.revokeObjectURL( item.preview )
			);
			return [];
		} );
	}, [] );
	useEffect( () => () => clear(), [ clear ] );
	return { uploads, setUploads, patch, clear };
}

// Because answers arrive out of order, only the newest one counts.
function useSessionRead( setFailure ) {
	const [ read, setRead ] = useState( null );
	const issued = useRef( 0 );
	const applied = useRef( 0 );
	const pending = useRef( null );
	const track = useCallback( async ( request ) => {
		issued.current += 1;
		const ticket = issued.current;
		const next = await request();
		if ( ticket > applied.current ) {
			applied.current = ticket;
			setRead( next );
		}
		return next;
	}, [] );
	const refresh = useCallback( () => {
		pending.current ??= track( fetchWizard )
			.catch( () => undefined )
			.finally( () => {
				pending.current = null;
			} );
		return pending.current;
	}, [ track ] );
	useEffect( () => {
		track( fetchWizard ).catch( ( error ) => setFailure( error.message ) );
	}, [ track, setFailure ] );
	return { read, track, refresh };
}

function usePolling( active, refresh ) {
	useEffect( () => {
		if ( ! active ) {
			return undefined;
		}
		let timer = 0;
		let stopped = false;
		const tick = () =>
			refresh().finally( () => {
				if ( ! stopped ) {
					timer = window.setTimeout( tick, POLL_MS );
				}
			} );
		timer = window.setTimeout( tick, POLL_MS );
		return () => {
			stopped = true;
			window.clearTimeout( timer );
		};
	}, [ active, refresh ] );
}

async function uploadOne( item, sessionId, patch, onUploaded ) {
	if ( tooLarge( item.file ) ) {
		patch( item.key, {
			status: UPLOAD.failed,
			error: __( 'The file exceeds the upload limit.', 'hypertyr' ),
		} );
		return;
	}
	patch( item.key, { status: UPLOAD.uploading, session: sessionId } );
	try {
		const media = await uploadFile( item.file, sessionId, ( share ) =>
			patch( item.key, { progress: share } )
		);
		addToBatch( media.id );
		patch( item.key, { status: UPLOAD.done, progress: 1, id: media.id } );
		onUploaded( media.id );
	} catch ( error ) {
		patch( item.key, { status: UPLOAD.failed, error: error.message } );
	}
}

function useSettled( uploads, session, host ) {
	const settled = settledUploads( uploads, session ).join( ',' );
	useEffect( () => {
		if ( settled ) {
			host.current?.onSettled?.( settled.split( ',' ).map( Number ) );
		}
	}, [ settled, host ] );
}

function useEntryPoints( select, refresh, inbox ) {
	const latestSelect = useRef( select );
	latestSelect.current = select;
	useEffect(
		() => inbox?.listen( ( files ) => latestSelect.current( files ) ),
		[ inbox ]
	);
	useEffect( () => onArrival( refresh ), [ refresh ] );
}

const waitsForWork = ( step, session ) =>
	step === STEP.upload ||
	( step === STEP.decide && session?.counts.checking > 0 );

export default function useWizard( hostOptions ) {
	const host = useRef( hostOptions );
	host.current = hostOptions;
	const [ failure, setFailure ] = useState( '' );
	const [ applying, setApplying ] = useState( 0 );
	const { uploads, setUploads, patch, clear } = useUploads();
	const { read, track, refresh } = useSessionRead( setFailure );
	const step = stepOf( uploads, read?.session );
	usePolling( waitsForWork( step, read?.session ), refresh );
	useSettled( uploads, read?.session, host );
	const uploaded = ( id ) => host.current?.onUploaded?.( id );

	const select = async ( files ) => {
		const items = Array.from( files ).map( queued );
		if ( ! items.length ) {
			return;
		}
		setFailure( '' );
		clear();
		setUploads( items );
		try {
			const started = await track( startWizard );
			for ( const item of items ) {
				await uploadOne( item, started.session.id, patch, uploaded );
			}
		} catch ( error ) {
			setFailure( error.message );
			items.forEach( ( item ) =>
				patch( item.key, { status: UPLOAD.failed } )
			);
		}
	};

	const decide = async ( decisions ) => {
		for ( const decision of decisions ) {
			setApplying( decision.id );
			try {
				await track( () => decideWizard( [ decision ] ) );
			} catch ( error ) {
				setFailure( error.message );
			}
		}
		setApplying( 0 );
	};

	// Because images of an earlier batch may still wait for the Wizard Pin.
	const restart = async () => {
		clear();
		setFailure( '' );
		try {
			if ( resumes() ) {
				await track( endWizard );
				return;
			}
			clearBatch();
			await track( endSettledWizard );
		} catch ( error ) {
			setFailure( error.message );
		}
	};

	useEntryPoints( select, refresh, hostOptions?.inbox );

	return {
		read,
		step,
		uploads,
		failure,
		applying,
		select,
		decide,
		restart,
	};
}
