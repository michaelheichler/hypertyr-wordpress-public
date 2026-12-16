/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { useMatchingRequest } from '../components/MatchingPlan';
import { cancelFingerprints, fingerprintImages } from '../lib/api';
import { validPreview } from '../lib/matchingPreview';

export const DEFAULT_BATCH_LIMIT = 25;

export function pickImages( onSelect ) {
	const frame = window.wp.media( {
		title: __( 'Select images for matching', 'hypertyr' ),
		library: { type: 'image' },
		multiple: true,
		button: { text: __( 'Use selection', 'hypertyr' ) },
	} );
	frame.on( 'select', () => {
		const selection = frame.state().get( 'selection' );
		onSelect( selection.toArray().map( ( model ) => model.id ) );
	} );
	frame.open();
}

function useQueue( run, setError ) {
	const [ queued, setQueued ] = useState( [] );
	const [ status, setStatus ] = useState( '' );
	const [ excluded, setExcluded ] = useState( [] );
	const add = ( { queued_ids: ids, excluded: skipped = [] } ) => {
		setExcluded( skipped );
		if ( ids.length ) {
			setQueued( ( batches ) => [ ...batches, ids ] );
		} else {
			setStatus( __( 'No images were queued.', 'hypertyr' ) );
		}
	};
	const cancel = ( ids ) => {
		setExcluded( [] );
		setStatus( '' );
		run(
			() => cancelFingerprints( ids ),
			( result ) => {
				setExcluded( result.excluded ?? [] );
				setQueued( ( batches ) =>
					batches.filter( ( batch ) => batch !== ids )
				);
				if ( result?.excluded?.length ) {
					setError(
						__( 'Some images could not be cancelled.', 'hypertyr' )
					);
					return;
				}
				setStatus(
					__(
						'Cancellation requested for queued images.',
						'hypertyr'
					)
				);
			}
		);
	};
	return { queued, status, setStatus, add, cancel, excluded, setExcluded };
}

function batchPreview( preview, ids ) {
	const eligible = preview?.eligible_ids;
	const excluded = new Set(
		preview?.excluded?.map( ( item ) => item.attachment_id )
	);
	if (
		! Array.isArray( eligible ) ||
		new Set( eligible ).size !== eligible.length ||
		! eligible.every(
			( id ) =>
				Number.isSafeInteger( id ) &&
				id > 0 &&
				ids.includes( id ) &&
				! excluded.has( id )
		)
	) {
		throw new Error( __( 'Review the selection again.', 'hypertyr' ) );
	}
	return { ...preview, eligible_ids: [ ...eligible ] };
}

export default function useFingerprintBatch( batchLimit ) {
	const [ plan, setPlan ] = useState( null );
	const { busy, error, run, setError } = useMatchingRequest();
	const { queued, status, setStatus, add, cancel, excluded, setExcluded } =
		useQueue( run, setError );
	const reset = () => {
		setError( '' );
		setPlan( null );
	};
	const discard = () => {
		reset();
		if ( validPreview( plan ) ) {
			run( () => cancelFingerprints( undefined, plan.preview_id ) );
		}
	};
	const review = ( ids ) => {
		setStatus( '' );
		reset();
		setExcluded( [] );
		if ( ! ids.length ) {
			setError( __( 'Select at least one image.', 'hypertyr' ) );
			return;
		}
		if ( ids.length > batchLimit ) {
			setError(
				__(
					'Choose a smaller selection within the batch limit.',
					'hypertyr'
				)
			);
			return;
		}
		run(
			() => fingerprintImages( ids ),
			( preview ) => setPlan( batchPreview( preview, ids ) ),
			reset
		);
	};
	const confirm = () =>
		run(
			() => fingerprintImages( plan.eligible_ids, plan ),
			( result ) => {
				setPlan( null );
				add( result );
			},
			reset
		);
	return {
		plan,
		excluded,
		queued,
		busy,
		error,
		status,
		review,
		confirm,
		discard,
		cancel,
	};
}
