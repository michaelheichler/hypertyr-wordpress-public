/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { Card, CardBody } from '@wordpress/components';
import { boot } from '../lib/boot';
import LabelControls from './LabelControls';
import LivePreview from './LivePreview';
import SaveBar from './SaveBar';
import useSettingsDraft from './useSettingsDraft';

export default function DefaultsCard() {
	const checks = boot().capabilities?.tests === true;
	const { settings, status, change, save, reset } = useSettingsDraft( [
		'corner',
		'size',
		'opacity',
		'variant',
		...( checks ? [ 'pill_wording' ] : [] ),
	] );
	return (
		<Card className="hypertyr-card hypertyr-defaults">
			<CardBody>
				<h2 className="hypertyr-card__title">
					{ __( 'Label defaults', 'hypertyr' ) }
				</h2>
				<div className="hypertyr-defaults__grid">
					<LabelControls
						settings={ settings }
						change={ change }
						limits={ boot().limits }
						checks={ checks }
					/>
					<LivePreview settings={ settings } />
				</div>
				<SaveBar
					status={ status }
					onSave={ save }
					onDiscard={ reset }
					label={ __( 'Save defaults', 'hypertyr' ) }
					errorTitle={ __(
						'Could not save Label defaults',
						'hypertyr'
					) }
					savedText={ __(
						'The defaults are saved, and new Labels use them.',
						'hypertyr'
					) }
				/>
			</CardBody>
		</Card>
	);
}
