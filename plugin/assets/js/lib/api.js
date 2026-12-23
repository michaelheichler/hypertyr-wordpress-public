/* SPDX-License-Identifier: GPL-2.0-or-later */
import apiFetch from '@wordpress/api-fetch';
import { matchingConfirmation } from './matchingPreview';
import { scoped } from '../wizard/batch';

const BASE = '/hypertyr/v1';

export const fetchState = () => apiFetch( { path: `${ BASE }/state` } );
export const fetchOverview = () => apiFetch( { path: `${ BASE }/overview` } );
export const fetchSystemStatus = () =>
	apiFetch( { path: `${ BASE }/system-status` } );
export const checkSystemStatus = () =>
	apiFetch( { path: `${ BASE }/system-status/check`, method: 'POST' } );
export const fetchBugReport = () =>
	apiFetch( { path: `${ BASE }/bug-report` } );
export const sendBugReport = ( description, consent ) =>
	apiFetch( {
		path: `${ BASE }/bug-report`,
		method: 'POST',
		data: { description, consent },
	} );
export const connectWithKey = ( key ) =>
	apiFetch( { path: `${ BASE }/connection`, method: 'POST', data: { key } } );
export const disconnect = () =>
	apiFetch( { path: `${ BASE }/connection`, method: 'DELETE' } );
export const refreshConnection = () =>
	apiFetch( { path: `${ BASE }/connection/refresh`, method: 'POST' } );
export const requestSiteTrustChallenge = () =>
	apiFetch( { path: `${ BASE }/site/trust/challenge`, method: 'POST' } );
export const verifySiteTrust = () =>
	apiFetch( { path: `${ BASE }/site/trust/verify`, method: 'POST' } );
export const fetchSiteNotifications = () =>
	apiFetch( { path: `${ BASE }/site/notifications` } );
export const saveSiteNotifications = ( payload ) =>
	apiFetch( {
		path: `${ BASE }/site/notifications`,
		method: 'POST',
		data: payload,
	} );
export const saveSettings = ( settings ) =>
	apiFetch( { path: `${ BASE }/settings`, method: 'POST', data: settings } );
export const removeAllLabels = () =>
	apiFetch( { path: `${ BASE }/labels/remove-all`, method: 'POST' } );
export const fetchQuota = () => apiFetch( { path: `${ BASE }/quota` } );
export const chooseUploader = ( core ) =>
	apiFetch( { path: `${ BASE }/uploader`, method: 'POST', data: { core } } );

export const fetchAttachment = ( id ) =>
	apiFetch( { path: `${ BASE }/attachments/${ id }` } );
const duplicatePath = ( id ) => `${ BASE }/attachments/${ id }/duplicates`;
const fingerprintPath = `${ BASE }/matching/fingerprints`;
export const fetchDuplicates = ( id ) =>
	apiFetch( { path: duplicatePath( id ) } );
export const matchImage = ( id, plan ) =>
	apiFetch( {
		path: duplicatePath( id ),
		method: 'POST',
		data: {
			allow_target_upload: true,
			...( plan === undefined
				? { dry_run: true }
				: matchingConfirmation( plan, id ) ),
		},
	} );
export const fingerprintImages = ( ids, plan ) =>
	apiFetch( {
		path: fingerprintPath,
		method: 'POST',
		data: {
			attachment_ids: ids,
			mode: 'async',
			...( plan === undefined
				? { dry_run: true }
				: matchingConfirmation( plan, ids ) ),
		},
	} );
export const cancelFingerprints = ( ids, previewId ) =>
	apiFetch( {
		path: fingerprintPath,
		method: 'DELETE',
		data: {
			...( ids && { attachment_ids: ids } ),
			...( previewId && { preview_id: previewId } ),
		},
	} );
export const refreshAttachment = ( id ) =>
	apiFetch( {
		path: `${ BASE }/attachments/${ id }/refresh`,
		method: 'POST',
	} );
// Because an attachment-only retry names no Check, its body stays empty.
export const retryAttachmentStep = ( id, checkId = null, restartToken ) => {
	const data = checkId ? { check_id: checkId } : {};
	if ( restartToken ) {
		data.restart_token = restartToken;
	}
	return apiFetch( {
		path: `${ BASE }/attachments/${ id }/retry`,
		method: 'POST',
		...( checkId || restartToken ? { data } : {} ),
	} );
};
export const setLabel = ( id, kind, keepMislabel, checkId ) =>
	apiFetch( {
		path: `${ BASE }/attachments/${ id }/label`,
		method: 'POST',
		data: {
			kind,
			keep_mislabel: keepMislabel,
			check_id: checkId,
		},
	} );
export const saveLabelPanel = ( id, changes ) =>
	apiFetch( {
		path: `${ BASE }/attachments/${ id }/label`,
		method: 'POST',
		data: changes,
	} );
export const setResultLabel = ( id, kind, keepMislabel, checkId ) =>
	apiFetch( {
		path: `${ BASE }/attachments/${ id }/result-label`,
		method: 'POST',
		data: {
			kind,
			keep_mislabel: keepMislabel,
			check_id: checkId,
		},
	} );
export const removeLabel = ( id ) =>
	apiFetch( {
		path: `${ BASE }/attachments/${ id }/label`,
		method: 'DELETE',
	} );
export const fetchCheckPreview = ( id ) =>
	apiFetch( { path: `${ BASE }/attachments/${ id }/check-preview` } );
export const startTest = ( id, decision ) =>
	apiFetch( {
		path: `${ BASE }/attachments/${ id }/test`,
		method: 'POST',
		data: decision,
	} );
export const issueCertificate = ( id, replaceLabel, checkId ) =>
	apiFetch( {
		path: `${ BASE }/attachments/${ id }/certificate`,
		method: 'POST',
		data: { confirm_conflict: replaceLabel, check_id: checkId },
	} );

export const fetchWizard = () =>
	apiFetch( { path: scoped( `${ BASE }/wizard` ) } );
export const fetchWizardPin = () =>
	apiFetch( { path: `${ BASE }/wizard/pin` } );
export const startWizard = () =>
	apiFetch( { path: scoped( `${ BASE }/wizard` ), method: 'POST' } );
export const endWizard = () =>
	apiFetch( { path: `${ BASE }/wizard`, method: 'DELETE' } );
export const endSettledWizard = () =>
	apiFetch( {
		path: `${ scoped( `${ BASE }/wizard` ) }&settled_only=1`,
		method: 'DELETE',
	} );
export const decideWizard = ( decisions ) =>
	apiFetch( {
		path: scoped( `${ BASE }/wizard/decisions` ),
		method: 'POST',
		data: { decisions },
	} );

export const errorCode = ( error ) =>
	( error?.code ?? '' ).replace( /^hypertyr_/, '' );

export const RESULT_REPLACED = 'result_replaced';

export const toFailure = ( error, kind = '' ) => ( {
	code: errorCode( error ),
	message: error?.message ?? '',
	details: error?.data?.details ?? {},
	kind,
} );
