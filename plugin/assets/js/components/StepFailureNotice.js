/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { Button, Notice } from '@wordpress/components';

export default function StepFailureNotice( { failure, retrying, onRetry } ) {
	if ( ! failure ) {
		return null;
	}
	return (
		<Notice status="warning" isDismissible={ false }>
			<p>{ failure.message }</p>
			{ failure.retryable && (
				<Button
					variant="secondary"
					isBusy={ retrying }
					disabled={ retrying }
					onClick={ onRetry }
					__next40pxDefaultSize
				>
					{ __( 'Try again', 'hypertyr' ) }
				</Button>
			) }
		</Notice>
	);
}
