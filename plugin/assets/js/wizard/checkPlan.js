/* SPDX-License-Identifier: GPL-2.0-or-later */
import { CHECK } from '../lib/labels';

const FAILED = 'failed';

const fallbackKind = ( image ) => {
	const kind = image.attempt?.kind ?? image.preselected ?? '';
	return image.choices.includes( kind ) ? kind : '';
};

const canCheck = ( checks, image ) => !! checks?.offered && !! image.checkable;

export const wantedKind = ( picks, image, checks ) => {
	if ( picks[ image.id ] !== undefined ) {
		return picks[ image.id ];
	}
	return checks?.preset === true && canCheck( checks, image )
		? CHECK
		: fallbackKind( image );
};

// Because the server refuses Checks beyond the Quota, the client caps them too.
export const planChecks = ( images, picks, checks ) => {
	const remaining = checks?.remaining ?? null;
	const wanted = images.filter(
		( image ) =>
			canCheck( checks, image ) &&
			wantedKind( picks, image, checks ) === CHECK
	);
	const granted = new Set(
		( remaining === null ? wanted : wanted.slice( 0, remaining ) ).map(
			( image ) => image.id
		)
	);
	return { granted, wanted: wanted.length, remaining };
};

export const chosenKind = ( picks, image, checks, plan ) => {
	const wanted = wantedKind( picks, image, checks );
	if ( wanted === CHECK ) {
		return plan.granted.has( image.id ) ? CHECK : fallbackKind( image );
	}
	return image.choices.includes( wanted ) ? wanted : '';
};

// Because a failed Check keeps its card, the image shows why none runs again.
export const checkCard = ( image, checks, plan ) => {
	if ( ! image.checkable ) {
		return image.check === FAILED
			? { available: false, usedUp: false, reason: null, failed: true }
			: null;
	}
	if ( ! checks?.offered ) {
		return {
			available: false,
			usedUp: false,
			reason: checks?.reason,
			service: checks?.service,
		};
	}
	const full =
		plan.remaining !== null &&
		plan.granted.size >= Math.floor( plan.remaining );
	const available = plan.granted.has( image.id ) || ! full;
	return { available, usedUp: ! available, reason: null };
};
