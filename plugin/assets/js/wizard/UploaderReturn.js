/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import HypertyrLogo from '../components/HypertyrLogo';
import UploaderSwitch from './UploaderSwitch';

export default function UploaderReturn() {
	return (
		<section
			className="hypertyr-wizard hypertyr-uploader-return"
			aria-label={ __( 'hypertyr Upload Wizard', 'hypertyr' ) }
		>
			<header className="hypertyr-wizard__band">
				<HypertyrLogo className="hypertyr-wizard__logo" />
				<span className="hypertyr-wizard__product">
					{ __( 'Upload Wizard', 'hypertyr' ) }
				</span>
			</header>
			<div className="hypertyr-wizard__stage">
				<UploaderSwitch core />
			</div>
		</section>
	);
}
