/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useState } from '@wordpress/element';
import { Button, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { matchImage } from '../lib/api';
import { reviewAgain } from '../lib/matchingPreview';
import { excludedImages } from '../lib/matchingText';
import MatchingPlan, {
	useMatchingFocus,
	useMatchingRequest,
} from './MatchingPlan';

function MatchingStatus( { snapshot } ) {
	const result = snapshot.matches?.length
		? __( 'Showing saved matches.', 'hypertyr' )
		: __( 'No matches found.', 'hypertyr' );
	return (
		<p role="status">
			{ snapshot.fingerprint_ready
				? sprintf(
						/* translators: Keep %d because it shows the number of indexed images. */
						__(
							'Fingerprint ready · Indexed images: %d',
							'hypertyr'
						),
						snapshot.indexed_candidates_count
					)
				: sprintf(
						/* translators: Keep %d because it shows the number of indexed images. */
						__(
							'No fingerprint yet · Indexed images: %d',
							'hypertyr'
						),
						snapshot.indexed_candidates_count
					) }
			{ snapshot.stale && (
				<>
					<br />
					{ __( 'Saved matches may be out of date.', 'hypertyr' ) }
				</>
			) }
			{ snapshot.cached && ! snapshot.stale && (
				<>
					<br />
					{ snapshot.compared_count === 0
						? __( 'No images were compared.', 'hypertyr' )
						: result }
				</>
			) }
		</p>
	);
}

function ComparisonSummary( { plan, canCompare } ) {
	const description = plan.fingerprint_needed
		? __(
				'hypertyr will receive this image to create a fingerprint and compare it with indexed fingerprints.',
				'hypertyr'
			)
		: __(
				'hypertyr will compare saved fingerprints. If the fingerprint expires, hypertyr may receive this image to replace it.',
				'hypertyr'
			);
	return (
		<>
			<p>
				{ sprintf(
					/* translators: Keep %d because it shows the number of images to compare. */
					__( 'Images to compare: %d', 'hypertyr' ),
					plan.compared_count
				) }
			</p>
			<p>
				{ ! canCompare
					? __(
							'No images are available for comparison. Add fingerprints in Settings first.',
							'hypertyr'
						)
					: description }
			</p>
			{ plan.excluded?.length > 0 && (
				<p>{ excludedImages( plan.excluded.length ) }</p>
			) }
		</>
	);
}

export default function ImageMatching( { id, snapshot, onResult } ) {
	const [ plan, setPlan ] = useState( null );
	const { busy, error, run, setError } = useMatchingRequest();
	const focus = useMatchingFocus( plan, busy );
	const discard = () => setPlan( null );
	const review = () =>
		run(
			() => matchImage( id ),
			( preview ) => {
				if ( preview?.attachment_id !== id ) {
					throw new Error( reviewAgain() );
				}
				setPlan( { ...preview } );
			},
			discard
		);
	const canCompare =
		Number.isInteger( plan?.compared_count ) && plan.compared_count > 0;
	const confirm = () =>
		run(
			() => matchImage( id, plan ),
			( result ) => {
				discard();
				onResult( { ...snapshot, ...result } );
			},
			discard
		);
	return (
		<Notice
			status="info"
			isDismissible={ false }
			className="hypertyr-duplicates"
		>
			<strong>{ __( 'Image matching', 'hypertyr' ) }</strong>
			<MatchingStatus snapshot={ snapshot } />
			{ error && <p role="alert">{ error }</p> }
			<div ref={ focus }>
				{ plan ? (
					<MatchingPlan
						plan={ plan }
						busy={ busy }
						onConfirm={ canCompare ? confirm : undefined }
						cancelLabel={ sprintf(
							/* translators: %d identifies the attachment because several reviews can appear on one page. */
							__( 'Cancel matching for image #%d', 'hypertyr' ),
							id
						) }
						onCancel={ () => {
							discard();
							setError( '' );
						} }
					>
						<ComparisonSummary
							plan={ plan }
							canCompare={ canCompare }
						/>
					</MatchingPlan>
				) : (
					<Button
						type="button"
						variant="secondary"
						disabled={ busy }
						isBusy={ busy }
						onClick={ review }
					>
						{ __( 'Preview image matching', 'hypertyr' ) }
					</Button>
				) }
			</div>
		</Notice>
	);
}
