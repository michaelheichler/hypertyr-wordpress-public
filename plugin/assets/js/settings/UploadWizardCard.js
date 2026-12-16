/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { Card, CardBody } from '@wordpress/components';
import SaveBar from './SaveBar';
import Switch from './Switch';
import useSettingsDraft from './useSettingsDraft';

export default function UploadWizardCard() {
	const { settings, status, change, save, reset } = useSettingsDraft( [
		'upload_wizard',
	] );
	return (
		<Card className="hypertyr-card hypertyr-upload-wizard">
			<CardBody>
				<div className="hypertyr-feature-block__head">
					<h2 className="hypertyr-card__title">
						{ __( 'Upload Wizard', 'hypertyr' ) }
					</h2>
					<span className="hypertyr-wizard-tag">
						{ __( 'Shown in Upload Wizard', 'hypertyr' ) }
					</span>
				</div>
				<p className="hypertyr-muted hypertyr-upload-wizard__lede">
					{ __(
						'The Upload Wizard replaces the WordPress uploader and settles the Label of every new image while it uploads.',
						'hypertyr'
					) }
				</p>
				<Switch
					id="hypertyr-upload-wizard"
					label={ __(
						'Upload images through the Upload Wizard',
						'hypertyr'
					) }
					help={ __(
						'Switched off, every upload screen on this site shows the WordPress uploader again. The Label panel in the attachment details keeps working.',
						'hypertyr'
					) }
					checked={ settings.upload_wizard }
					onChange={ change( 'upload_wizard' ) }
				/>
				<SaveBar
					status={ status }
					onSave={ save }
					onDiscard={ reset }
					label={ __( 'Save Upload Wizard setting', 'hypertyr' ) }
					errorTitle={ __(
						'Could not save Upload Wizard',
						'hypertyr'
					) }
					savedText={ __(
						'The setting is saved, and the next upload follows it.',
						'hypertyr'
					) }
				/>
			</CardBody>
		</Card>
	);
}
