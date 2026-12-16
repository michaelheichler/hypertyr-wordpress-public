/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { chooseUploader } from '../lib/api';

export const UPLOADER_CHANGED = 'hypertyr:uploader-changed';

// Because the choice persists, one explicit button makes it and no switch flips it in passing.
export default function UploaderSwitch( { core } ) {
	const [ busy, setBusy ] = useState( false );
	const [ failed, setFailed ] = useState( false );

	const choose = async () => {
		setBusy( true );
		setFailed( false );
		try {
			const saved = await chooseUploader( ! core );
			document.dispatchEvent(
				new window.CustomEvent( UPLOADER_CHANGED, {
					detail: { core: saved.core },
				} )
			);
		} catch {
			setFailed( true );
		} finally {
			setBusy( false );
		}
	};

	return (
		<div className="hypertyr-uploader-switch">
			<Button
				variant="secondary"
				className="hypertyr-uploader-switch__action"
				aria-describedby="hypertyr-core-uploader-help"
				isBusy={ busy }
				disabled={ busy }
				onClick={ choose }
				__next40pxDefaultSize
			>
				{ core
					? __( 'Use Upload Wizard', 'hypertyr' )
					: __( 'Use WordPress uploader', 'hypertyr' ) }
			</Button>
			<p
				id="hypertyr-core-uploader-help"
				className="hypertyr-uploader-switch__help"
			>
				{ __(
					'The WordPress uploader suits banners, logos and other site assets. These images stay Unlabelled and get no reminder. The choice stays saved for this account.',
					'hypertyr'
				) }
			</p>
			{ failed && (
				<p className="hypertyr-uploader-switch__error" role="alert">
					{ __(
						'The choice could not be saved, so the previous choice stays.',
						'hypertyr'
					) }
				</p>
			) }
		</div>
	);
}
