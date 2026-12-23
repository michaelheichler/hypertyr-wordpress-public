/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { formatIsoOrEpoch } from '../settings/connectionTriad';
import { canAfford, reviewAgain, validPreview } from '../lib/matchingPreview';

export function useMatchingFocus( plan, busy, queued ) {
	const container = useRef( null );
	const previous = useRef( { plan, busy, queued } );
	useEffect( () => {
		const last = previous.current;
		if ( busy ) {
			previous.current.busy = true;
			return;
		}
		if ( last.plan !== plan || last.busy || last.queued !== queued ) {
			container.current
				?.querySelector( plan ? '[role="group"]' : 'button' )
				?.focus();
		}
		previous.current = { plan, busy, queued };
	}, [ plan, busy, queued ] );
	return container;
}

export function useMatchingRequest() {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const pending = useRef( false );
	const run = async ( request, onSuccess, invalidate ) => {
		if ( pending.current ) {
			return;
		}
		pending.current = true;
		setBusy( true );
		setError( '' );
		try {
			const result = await request();
			onSuccess?.( result );
		} catch ( failure ) {
			const limit = failure?.code === 'hypertyr_batch_limit_exceeded';
			if (
				invalidate &&
				( limit ||
					failure?.data?.status === 409 ||
					failure?.code === 'hypertyr_preview_required' ||
					failure?.code === 'hypertyr_plan_changed' )
			) {
				invalidate();
				setError(
					limit
						? __(
								'Choose a smaller selection within the batch limit.',
								'hypertyr'
							)
						: reviewAgain()
				);
				return;
			}
			setError(
				failure?.message ||
					__( 'Could not complete the matching request.', 'hypertyr' )
			);
		} finally {
			pending.current = false;
			setBusy( false );
		}
	};
	return { busy, error, run, setError };
}

function QuotaSummary( { plan, priced, enough } ) {
	const cost = plan.estimated_cost;
	const remaining = plan.quota?.remaining;
	const reset = formatIsoOrEpoch( plan.quota?.reset_at );
	return (
		<>
			<p>
				{ sprintf(
					/* translators: Keep %s because it shows the estimated cost or the unavailable message. */
					__( 'Estimated quota cost: %s', 'hypertyr' ),
					priced ? cost : __( 'Unavailable', 'hypertyr' )
				) }
				<br />
				{ sprintf(
					/* translators: Keep %s because it shows the remaining quota or the unavailable message. */
					__( 'Remaining quota: %s', 'hypertyr' ),
					remaining ?? __( 'Unavailable', 'hypertyr' )
				) }
				{ reset && (
					<>
						<br />
						{ sprintf(
							/* translators: Keep %s because it shows the date when the quota resets. */
							__( 'Quota resets: %s', 'hypertyr' ),
							reset
						) }
					</>
				) }
			</p>
			{ priced && ! enough && (
				<p>
					{ __( 'Insufficient quota for this request.', 'hypertyr' ) }
				</p>
			) }
		</>
	);
}

export default function MatchingPlan( {
	plan,
	busy,
	onConfirm,
	onCancel,
	cancelLabel,
	details,
	children,
} ) {
	const cost = plan.estimated_cost;
	const priced = Number.isSafeInteger( cost ) && cost >= 0;
	const enough = canAfford( plan );
	const current = validPreview( plan );
	return (
		<div
			aria-busy={ busy }
			role="group"
			tabIndex={ -1 }
			aria-label={ __( 'Image matching', 'hypertyr' ) }
		>
			<div role="status">
				{ children }
				{ onConfirm && (
					<QuotaSummary
						plan={ plan }
						priced={ priced }
						enough={ enough }
					/>
				) }
			</div>
			{ details }
			{ onConfirm && ! current && <p role="alert">{ reviewAgain() }</p> }
			<Button
				type="button"
				variant="primary"
				disabled={ busy || ! current || ! enough || ! onConfirm }
				isBusy={ busy }
				onClick={ onConfirm }
			>
				{ __( 'Confirm and send to hypertyr', 'hypertyr' ) }
			</Button>{ ' ' }
			<Button
				type="button"
				variant="tertiary"
				disabled={ busy }
				onClick={ onCancel }
				aria-label={ cancelLabel }
			>
				{ __( 'Cancel', 'hypertyr' ) }
			</Button>
		</div>
	);
}
