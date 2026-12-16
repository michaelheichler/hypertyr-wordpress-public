/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __, _n, sprintf } from '@wordpress/i18n';
import { kindOf } from '../lib/labels';
import StepHeading from './StepHeading';
import { UPLOAD } from './step';

const STATUS = {
	queued: 'is-queued',
	uploading: 'is-uploading',
	inspection: 'is-inspecting',
	ready: 'is-ready',
	unsupported: 'is-unsupported',
	failed: 'is-failed',
};

const statusOf = ( { upload, image } ) => {
	if ( upload?.status === UPLOAD.failed ) {
		return STATUS.failed;
	}
	if ( upload?.status === UPLOAD.queued ) {
		return STATUS.queued;
	}
	if ( upload && upload.status !== UPLOAD.done ) {
		return STATUS.uploading;
	}
	if ( ! image || image.inspection === 'pending' ) {
		return STATUS.inspection;
	}
	return image.labelable ? STATUS.ready : STATUS.unsupported;
};

const statusText = ( status ) =>
	( {
		[ STATUS.queued ]: __( 'Queued', 'hypertyr' ),
		[ STATUS.uploading ]: __( 'Uploading', 'hypertyr' ),
		[ STATUS.inspection ]: __( 'Inspection', 'hypertyr' ),
		[ STATUS.ready ]: __( 'Ready', 'hypertyr' ),
		[ STATUS.unsupported ]: __( 'No Label support', 'hypertyr' ),
		[ STATUS.failed ]: __( 'Upload failed', 'hypertyr' ),
	} )[ status ];

const percentOf = ( row, status ) => {
	if ( status === STATUS.uploading || status === STATUS.queued ) {
		return Math.round( ( row.upload?.progress ?? 0 ) * 100 );
	}
	return status === STATUS.inspection ? undefined : 100;
};

const rowsOf = ( uploads, images ) => [
	...uploads.map( ( upload ) => ( {
		key: upload.key,
		name: upload.name,
		preview: upload.preview,
		upload,
		image: images.find( ( image ) => image.id === upload.id ),
	} ) ),
	...images
		.filter(
			( image ) => ! uploads.some( ( upload ) => upload.id === image.id )
		)
		.map( ( image ) => ( {
			key: `image-${ image.id }`,
			name: image.title,
			preview: image.thumb,
			image,
		} ) ),
];

const preselectedText = ( kind, source ) =>
	source
		? sprintf(
				/* translators:because order varies, %1$s Label, %2$s C2PA source */
				__( 'C2PA names %2$s, so %1$s is preselected.', 'hypertyr' ),
				kind.title,
				source
		  )
		: sprintf(
				/* translators:because word order varies, %s holds the Label name */
				__( 'The embedded provenance preselects %s.', 'hypertyr' ),
				kind.title
		  );

function Detail( { row, status } ) {
	if ( status === STATUS.failed ) {
		return <span>{ row.upload.error }</span>;
	}
	const kind = kindOf( row.image?.preselected );
	if ( status !== STATUS.ready || ! kind ) {
		return null;
	}
	return <span>{ preselectedText( kind, row.image.source ) }</span>;
}

function UploadRow( { row } ) {
	const status = statusOf( row );
	const percent = percentOf( row, status );
	const preview = row.image?.thumb || row.preview;
	return (
		<li className={ `hypertyr-wizard-file ${ status }` }>
			<span className="hypertyr-wizard-file__thumb">
				{ preview && <img src={ preview } alt="" /> }
			</span>
			<span className="hypertyr-wizard-file__body">
				<span className="hypertyr-wizard-file__name">{ row.name }</span>
				<span
					className="hypertyr-meter"
					role="progressbar"
					aria-label={ row.name }
					aria-valuemin={ 0 }
					aria-valuemax={ 100 }
					aria-valuenow={ percent }
					aria-valuetext={ statusText( status ) }
				>
					<span
						className="hypertyr-meter__fill"
						style={ { width: `${ percent ?? 100 }%` } }
					/>
				</span>
				<span className="hypertyr-wizard-file__status">
					<strong>{ statusText( status ) }</strong>
					{ status === STATUS.uploading && ` ${ percent }%` }{ ' ' }
					<Detail row={ row } status={ status } />
				</span>
			</span>
		</li>
	);
}

export default function UploadStep( { uploads, images, headingRef } ) {
	const rows = rowsOf( uploads, images );
	const arrived = rows.filter( ( row ) => !! row.image ).length;
	return (
		<>
			<StepHeading ref={ headingRef }>
				{ __( 'Uploading and inspecting', 'hypertyr' ) }
			</StepHeading>
			<p className="hypertyr-wizard__lede" aria-live="polite">
				{ sprintf(
					/* translators:because plural forms vary, %1$d holds uploaded, %2$d all files */
					_n(
						'The Upload Wizard has uploaded %1$d of %2$d file.',
						'The Upload Wizard has uploaded %1$d of %2$d files.',
						rows.length,
						'hypertyr'
					),
					arrived,
					rows.length
				) }
			</p>
			<ul
				className="hypertyr-wizard__files"
				aria-label={ __( 'Uploads', 'hypertyr' ) }
			>
				{ rows.map( ( row ) => (
					<UploadRow key={ row.key } row={ row } />
				) ) }
			</ul>
		</>
	);
}
