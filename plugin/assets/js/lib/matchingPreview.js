/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';

const uuid =
	/^[a-f\d]{8}-[a-f\d]{4}-4[a-f\d]{3}-[89ab][a-f\d]{3}-[a-f\d]{12}$/i;

export const reviewAgain = () =>
	__( 'Please refresh the preview before sending.', 'hypertyr' );

export function validPreview( plan ) {
	return (
		typeof plan?.preview_id === 'string' &&
		uuid.test( plan.preview_id ) &&
		plan.stale !== true &&
		plan.dry_run !== false &&
		plan.max_cost === plan.estimated_cost &&
		Number.isSafeInteger( plan.estimated_cost ) &&
		plan.estimated_cost >= 0
	);
}

export function canAfford( plan ) {
	return (
		plan.sufficient_quota === true &&
		Number.isFinite( plan.quota?.remaining ) &&
		plan.quota.remaining >= plan.estimated_cost
	);
}

export function matchingConfirmation( plan, selection ) {
	if (
		! validPreview( plan ) ||
		! canAfford( plan ) ||
		! sameSelection( plan, selection )
	) {
		throw new Error( reviewAgain() );
	}
	return {
		confirm: true,
		preview_id: plan.preview_id,
		max_cost: plan.max_cost,
	};
}

function sameSelection( plan, selection ) {
	if ( ! Array.isArray( selection ) ) {
		return (
			plan.attachment_id === selection &&
			Number.isSafeInteger( plan.compared_count ) &&
			plan.compared_count > 0
		);
	}
	return (
		Array.isArray( plan.eligible_ids ) &&
		selection.length > 0 &&
		selection.length === plan.eligible_ids.length &&
		selection.every( ( id, index ) => id === plan.eligible_ids[ index ] )
	);
}
