/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { hasMark } from '../lib/services';
import Switch from './Switch';

const lockedHelp = ( saved ) =>
	saved
		? __(
				'This option stays inactive without the paid hypertyr MARK package.',
				'hypertyr'
		  )
		: __(
				'The paid hypertyr MARK package unlocks the invisible watermark.',
				'hypertyr'
		  );

const markHelp = ( available, saved ) =>
	available
		? __(
				'Applies an invisible watermark to labelled download copies.',
				'hypertyr'
		  )
		: lockedHelp( saved );

export default function MarkSwitch( { connection, checked, onChange } ) {
	const available = hasMark( connection );
	return (
		<div className="hypertyr-declaration__switch">
			<Switch
				id="hypertyr-invisible-mark"
				label={ __( 'hypertyr MARK', 'hypertyr' ) }
				help={ markHelp( available, !! checked ) }
				checked={ !! checked }
				disabled={ ! available }
				onChange={ onChange }
			/>
		</div>
	);
}
