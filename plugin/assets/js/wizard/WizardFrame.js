/* SPDX-License-Identifier: GPL-2.0-or-later */
import { Button, Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import HypertyrLogo from '../components/HypertyrLogo';
import Stepper from './Stepper';

export default function WizardFrame( {
	step,
	skipped,
	onClose,
	failure,
	children,
} ) {
	return (
		<section
			className="hypertyr-wizard"
			data-step={ step }
			aria-label={ __( 'hypertyr Upload Wizard', 'hypertyr' ) }
		>
			<header className="hypertyr-wizard__band">
				<HypertyrLogo className="hypertyr-wizard__logo" />
				<span className="hypertyr-wizard__product">
					{ __( 'Upload Wizard', 'hypertyr' ) }
				</span>
				{ onClose && (
					<Button
						className="hypertyr-wizard__close"
						variant="tertiary"
						onClick={ onClose }
						__next40pxDefaultSize
					>
						{ __( 'Close', 'hypertyr' ) }
					</Button>
				) }
			</header>
			<Stepper current={ step } skipped={ skipped } />
			{ failure && (
				<Notice status="error" isDismissible={ false }>
					{ failure }
				</Notice>
			) }
			<div className="hypertyr-wizard__stage">{ children }</div>
		</section>
	);
}
