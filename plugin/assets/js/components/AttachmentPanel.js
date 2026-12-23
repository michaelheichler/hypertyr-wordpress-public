/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { Spinner } from '@wordpress/components';
import {
	RESULT_REPLACED,
	errorCode,
	fetchAttachment,
	refreshAttachment,
	retryAttachmentStep,
} from '../lib/api';
import HypertyrLogo from './HypertyrLogo';
import PanelBody from './PanelBody';
import PanelNotices from './PanelNotices';
import { waitingForCheck } from '../lib/checkQueue';

const POLL_MS = 4000;
const MAX_DECLARATION_POLLS = 30;

const isRunning = ( data ) =>
	waitingForCheck( data?.test ) ||
	data?.label?.watermark === 'pending' ||
	!! data?.queued_label_job;

function useAccept( id, setData ) {
	const version = useRef( null );
	return useCallback(
		( next ) => {
			const previous = version.current;
			version.current = { id, value: next.render_version };
			setData( next );
			if (
				previous?.id === id &&
				next.render_version &&
				previous.value !== next.render_version
			) {
				document.dispatchEvent(
					new CustomEvent( 'hypertyr:image-changed', {
						detail: { id, version: next.render_version },
					} )
				);
			}
		},
		[ id, setData ]
	);
}

function useAttachmentView( id ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const request = useRef( 0 );
	const accept = useAccept( id, setData );
	const read = useCallback(
		( fetch, onError ) => {
			const sequence = ++request.current;
			return fetch( id ).then(
				( next ) => {
					if ( sequence === request.current ) {
						accept( next );
					}
				},
				( failure ) => {
					if ( sequence === request.current ) {
						onError?.( failure );
					}
				}
			);
		},
		[ accept, id ]
	);
	const load = useCallback(
		() =>
			read( fetchAttachment, ( failure ) => setError( failure.message ) ),
		[ read ]
	);
	const invalidate = useCallback( () => {
		request.current++;
	}, [] );
	useEffect( () => {
		setError( '' );
		load();
		return invalidate;
	}, [ id, invalidate, load ] );
	const onChange = ( next ) => {
		if ( next ) {
			request.current++;
			accept( next );
		} else {
			load();
		}
	};
	return { data, error, setError, read, onChange };
}

function useRefreshWhile( running, declarationPending, read ) {
	useEffect( () => {
		if ( ! running && ! declarationPending ) {
			return undefined;
		}
		const fetch = running ? refreshAttachment : fetchAttachment;
		let pending = false;
		let polls = 0;
		const timer = window.setInterval( () => {
			if ( ! pending ) {
				pending = true;
				if ( ! running && ++polls >= MAX_DECLARATION_POLLS ) {
					window.clearInterval( timer );
				}
				read( fetch ).finally( () => {
					pending = false;
				} );
			}
		}, POLL_MS );
		return () => window.clearInterval( timer );
	}, [ running, declarationPending, read ] );
}

function useStepRetry( id, failure, onChange, setError ) {
	const [ retrying, setRetrying ] = useState( false );
	const retry = async () => {
		setRetrying( true );
		setError( '' );
		try {
			onChange(
				await retryAttachmentStep(
					id,
					failure?.check_id ?? null,
					...( failure?.restart_token
						? [ failure.restart_token ]
						: [] )
				)
			);
		} catch ( error ) {
			setError( error?.message || '' );
			if ( RESULT_REPLACED === errorCode( error ) ) {
				onChange( null );
			}
		} finally {
			setRetrying( false );
		}
	};
	return [ retrying, retry ];
}

export default function AttachmentPanel( { id, showBrand = true } ) {
	const { data, error, setError, read, onChange } = useAttachmentView( id );
	const [ retrying, onRetryStep ] = useStepRetry(
		id,
		data?.step_failure,
		onChange,
		setError
	);
	useRefreshWhile( isRunning( data ), data?.declaration_pending, read );

	return (
		<div className="hypertyr-panel">
			{ showBrand && (
				<div className="hypertyr-panel__band">
					<HypertyrLogo className="hypertyr-panel__logo" />
				</div>
			) }
			{ ! data && ! error && <Spinner /> }
			<PanelNotices
				data={ data }
				error={ error }
				retrying={ retrying }
				onRetry={ onRetryStep }
			/>
			{ data && (
				<PanelBody id={ id } data={ data } onChange={ onChange } />
			) }
		</div>
	);
}
