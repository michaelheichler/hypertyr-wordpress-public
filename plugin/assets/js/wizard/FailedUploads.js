/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { UPLOAD } from './step';

export default function FailedUploads( { uploads } ) {
	const failed = uploads.filter( ( item ) => item.status === UPLOAD.failed );
	if ( ! failed.length ) {
		return null;
	}
	return (
		<section
			className="hypertyr-wizard__failed"
			aria-label={ __( 'Failed uploads', 'hypertyr' ) }
		>
			<p className="hypertyr-wizard__failed-title">
				{ __( 'Upload failed', 'hypertyr' ) }
			</p>
			<ul role="alert">
				{ failed.map( ( item ) => (
					<li key={ item.key }>
						<strong>{ item.name }</strong> { item.error }
					</li>
				) ) }
			</ul>
		</section>
	);
}
