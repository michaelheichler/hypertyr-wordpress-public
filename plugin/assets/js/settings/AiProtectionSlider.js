/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import StopSlider from './StopSlider';

const OffIcon = () => (
	<svg viewBox="0 0 16 16" aria-hidden="true">
		<path
			className="hypertyr-protect__open"
			d="M8 2.2 3.2 4v3.6c0 2.9 2 4.9 4.8 6.2 2.8-1.3 4.8-3.3 4.8-6.2V4z"
		/>
	</svg>
);

const PicturesIcon = () => (
	<svg viewBox="0 0 16 16" aria-hidden="true">
		<rect x="2.5" y="3.5" width="11" height="9" rx="1.5" />
		<path d="m3.5 11.5 3-3 2 2 1.5-1.5 2.5 2.5" />
		<circle className="hypertyr-protect__sun" cx="10.5" cy="6.2" r="1" />
	</svg>
);

const SiteIcon = () => (
	<svg viewBox="0 0 16 16" aria-hidden="true">
		<rect x="2.5" y="3" width="11" height="10" rx="1.5" />
		<path d="M2.5 5.6h11" />
		<path className="hypertyr-protect__lines" d="M5 8.4h6M5 10.6h4" />
	</svg>
);

export const STOPS = [
	{ value: 'off', label: __( 'Off', 'hypertyr' ), Icon: OffIcon },
	{
		value: 'pictures',
		label: __( 'Pictures', 'hypertyr' ),
		Icon: PicturesIcon,
	},
	{ value: 'site', label: __( 'Full site', 'hypertyr' ), Icon: SiteIcon },
];

export default function AiProtectionSlider( {
	value,
	onChange,
	disabled = false,
} ) {
	return (
		<StopSlider
			className="hypertyr-protect"
			label={ __( 'Protection against AI training', 'hypertyr' ) }
			stops={ STOPS }
			value={ value }
			onChange={ onChange }
			disabled={ disabled }
		/>
	);
}
