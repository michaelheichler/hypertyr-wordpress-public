/* SPDX-License-Identifier: GPL-2.0-or-later */
import { Button } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import MatchingPlan, { useMatchingFocus } from '../components/MatchingPlan';
import { reviewAgain } from '../lib/matchingPreview';
import {
	excludedImages,
	excludedImageReason,
	selectedImages,
} from '../lib/matchingText';
import useFingerprintBatch, {
	DEFAULT_BATCH_LIMIT,
	pickImages,
} from './useFingerprintBatch';

const exclusionReasons = {
	not_found: __( 'Image not found', 'hypertyr' ),
	permission_denied: __( 'No editing permission', 'hypertyr' ),
	unsupported_format: __( 'Unsupported image format', 'hypertyr' ),
	missing_file: __( 'File missing', 'hypertyr' ),
	already_fingerprinted: __( 'Fingerprint already available', 'hypertyr' ),
};

function Exclusions( { excluded = [] } ) {
	if ( ! excluded.length ) {
		return null;
	}
	return (
		<details open>
			<summary>{ excludedImages( excluded.length ) }</summary>
			<ul>
				{ excluded.map( ( item ) => (
					<li key={ item.attachment_id }>
						{ excludedImageReason(
							item.attachment_id,
							exclusionReasons[ item.reason ] ??
								__( 'Unavailable', 'hypertyr' )
						) }
					</li>
				) ) }
			</ul>
		</details>
	);
}

function BatchSummary( { plan } ) {
	const { eligible_ids: eligible } = plan;
	return (
		<>
			<p>
				{ selectedImages( plan.selected_count ) }
				<br />
				{ eligible.length
					? sprintf(
							/* translators: Keep %s because a batch can contain several attachment numbers. */
							__( 'Eligible image IDs: %s', 'hypertyr' ),
							eligible.join( ', ' )
						)
					: __(
							'No eligible images. Choose other images from the Media Library.',
							'hypertyr'
						) }
			</p>
			{ eligible.length > 0 && (
				<p>
					{ __(
						'Only eligible images will be sent to hypertyr to create fingerprints for matching.',
						'hypertyr'
					) }
				</p>
			) }
		</>
	);
}

function BatchPicker( { busy, review } ) {
	if ( typeof window.wp?.media !== 'function' ) {
		return (
			<p>
				{ __(
					'The Media Library selector is unavailable.',
					'hypertyr'
				) }
			</p>
		);
	}
	return (
		<Button
			type="button"
			variant="secondary"
			disabled={ busy }
			isBusy={ busy }
			onClick={ () => pickImages( review ) }
		>
			{ __( 'Select images for matching', 'hypertyr' ) }
		</Button>
	);
}

function BatchReview( { batch, batchLimit } ) {
	const { busy, plan, queued, error, status } = batch;
	const focus = useMatchingFocus( plan, busy, queued );
	const [ reviewLimit, setReviewLimit ] = useState( batchLimit );
	const review = ( ids ) => {
		setReviewLimit( batchLimit );
		batch.review( ids );
	};
	const overLimit = plan && plan.selected_count > batchLimit;
	const [ invalidated, setInvalidated ] = useState( false );
	const needsReview =
		plan && ( overLimit || batchLimit < reviewLimit || invalidated );
	useEffect( () => {
		setInvalidated( Boolean( needsReview ) );
		if ( plan ) {
			setReviewLimit( batchLimit );
		}
	}, [ plan, needsReview, batchLimit ] );
	return (
		<>
			{ needsReview && (
				<p role="alert">
					{ overLimit &&
						__(
							'Choose a smaller selection within the batch limit.',
							'hypertyr'
						) }{ ' ' }
					{ reviewAgain() }
				</p>
			) }
			{ error && <p role="alert">{ error }</p> }
			{ status && <p role="status">{ status }</p> }
			<div ref={ focus }>
				{ plan ? (
					<MatchingPlan
						plan={ plan }
						busy={ busy }
						onConfirm={
							plan.eligible_ids.length &&
							! needsReview &&
							plan.selected_count <= batchLimit
								? batch.confirm
								: undefined
						}
						onCancel={ batch.discard }
						cancelLabel={ __( 'Cancel batch review', 'hypertyr' ) }
						details={ <Exclusions excluded={ plan.excluded } /> }
					>
						<BatchSummary plan={ plan } />
					</MatchingPlan>
				) : (
					<BatchPicker busy={ busy } review={ review } />
				) }
			</div>
		</>
	);
}

export default function FingerprintBatch( {
	batchLimit = DEFAULT_BATCH_LIMIT,
	children,
} ) {
	const batch = useFingerprintBatch( batchLimit );
	const { busy, queued, excluded } = batch;
	return (
		<div className="hypertyr-feature-block hypertyr-feature-block--divided hypertyr-matching">
			<h3 className="hypertyr-feature-block__title">
				{ __( 'Image matching', 'hypertyr' ) }
			</h3>
			<p className="hypertyr-muted">
				{ sprintf(
					/* translators: Keep %d because the server limits the number of images per batch. */
					__(
						'Select up to %d images from the Media Library for matching.',
						'hypertyr'
					),
					batchLimit
				) }
			</p>
			<BatchReview batch={ batch } batchLimit={ batchLimit } />
			<Exclusions excluded={ excluded } />
			{ queued.map( ( ids, index ) => (
				<div key={ index }>
					<p role="status">
						{ sprintf(
							/* translators: Keep %s because a batch can contain several attachment numbers. */
							__( 'Queued image IDs: %s', 'hypertyr' ),
							ids.join( ', ' )
						) }
					</p>
					<Button
						type="button"
						variant="tertiary"
						disabled={ busy }
						onClick={ () => batch.cancel( ids ) }
						aria-label={ sprintf(
							/* translators: %1$d identifies the batch because %2$s can list the same image IDs in several batches. */
							__(
								'Cancel queued images in batch %1$d (IDs %2$s)',
								'hypertyr'
							),
							index + 1,
							ids.join( ', ' )
						) }
					>
						{ __( 'Cancel queued images', 'hypertyr' ) }
					</Button>
				</div>
			) ) }
			{ children }
		</div>
	);
}
