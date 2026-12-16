/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';
import StepFailureNotice from './StepFailureNotice';

const queuedText = ( job ) =>
	'remove' === job
		? __( 'The Label is in the queue for removal.', 'hypertyr' )
		: __( 'The Label is in the queue.', 'hypertyr' );

export default function PanelNotices( { data, error, retrying, onRetry } ) {
	const failure = data?.step_failure;
	const queued = data?.queued_label_job;
	return (
		<>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ data?.declaration_pending && failure?.kind !== 'watermark' && (
				<p role="status">
					{ __( 'The C2PA signature is missing.', 'hypertyr' ) }
				</p>
			) }
			<StepFailureNotice
				failure={ failure }
				retrying={ retrying }
				onRetry={ onRetry }
			/>
			{ queued && (
				<Notice status="info" isDismissible={ false }>
					<p>{ queuedText( queued ) }</p>
				</Notice>
			) }
		</>
	);
}
