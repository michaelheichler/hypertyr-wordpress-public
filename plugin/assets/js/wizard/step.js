/* SPDX-License-Identifier: GPL-2.0-or-later */
export const STEP = {
	select: 'select',
	upload: 'upload',
	decide: 'decide',
	done: 'done',
};

export const UPLOAD = {
	queued: 'queued',
	uploading: 'uploading',
	done: 'done',
	failed: 'failed',
};

const inFlight = ( upload ) =>
	upload.status === UPLOAD.queued || upload.status === UPLOAD.uploading;

const notYetRead = ( upload, session ) =>
	upload.status === UPLOAD.done &&
	upload.session === session?.id &&
	! session.images.some( ( image ) => image.id === upload.id );

// Because the host selects this batch, never older images of the session.
export const settledUploads = ( uploads, session ) => {
	if ( uploads.some( inFlight ) ) {
		return [];
	}
	const ids = uploads
		.filter( ( upload ) => upload.status === UPLOAD.done )
		.map( ( upload ) => upload.id );
	const outcomes = new Map(
		( session?.images ?? [] ).map( ( image ) => [
			image.id,
			image.outcome,
		] )
	);
	const settled = ids.every( ( id ) => Boolean( outcomes.get( id ) ) );
	return ids.length && settled ? ids : [];
};

export const stepOf = ( uploads, session ) =>
	uploads.some(
		( upload ) => inFlight( upload ) || notYetRead( upload, session )
	)
		? STEP.upload
		: ( session?.step ?? STEP.select );
