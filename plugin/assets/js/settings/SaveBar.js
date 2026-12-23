/* SPDX-License-Identifier: GPL-2.0-or-later */
import { createInterpolateElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';

export const SAVE = {
	idle: 'idle',
	dirty: 'dirty',
	saving: 'saving',
	saved: 'saved',
	error: 'error',
};

export const canSave = ( status ) =>
	status === SAVE.dirty || status === SAVE.error;

export default function SaveBar( {
	status,
	onSave,
	onDiscard,
	label,
	savedText,
	errorTitle,
} ) {
	const isError = status === SAVE.error;
	return (
		<div className="hypertyr-savebar-wrap">
			<div className="hypertyr-savebar">
				<Button
					variant="primary"
					onClick={ () => onSave() }
					isBusy={ status === SAVE.saving }
					disabled={ ! canSave( status ) }
					__next40pxDefaultSize
				>
					{ isError ? __( 'Retry save', 'hypertyr' ) : label }
				</Button>
				{ isError && typeof onDiscard === 'function' && (
					<Button
						variant="secondary"
						onClick={ () => onDiscard() }
						__next40pxDefaultSize
					>
						{ __( 'Discard changes', 'hypertyr' ) }
					</Button>
				) }
				<span
					className={
						isError ? 'hypertyr-savebar__error' : 'hypertyr-muted'
					}
					role="status"
				>
					{ status === SAVE.saved && savedText }
					{ isError &&
						createInterpolateElement(
							/* translators: Keep <title/> because it names the settings that failed to save. */
							__(
								'<title/> Saving did not complete. Retry saving or reload the page to see which settings apply.',
								'hypertyr'
							),
							{
								title: (
									<strong>
										{ errorTitle ??
											__(
												'Could not save settings',
												'hypertyr'
											) }
									</strong>
								),
							}
						) }
				</span>
			</div>
		</div>
	);
}
