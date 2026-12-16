/* SPDX-License-Identifier: GPL-2.0-or-later */
import { createInterpolateElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { boot } from '../lib/boot';
import { CREDIT_CREATOR, creditRole } from '../lib/credit';
import { glowField } from '../lib/glowField';
import StopSlider from './StopSlider';

export const COMPANY_FIELD = 'hypertyr-company';

const showCompany = ( event ) => {
	event.preventDefault();
	glowField( COMPANY_FIELD );
};

const CompanyLink = ( { children } ) => (
	<a
		className="hypertyr-protection__needs-link"
		href={ `#${ COMPANY_FIELD }` }
		onClick={ showCompany }
	>
		{ children }
	</a>
);

function CompanyNeeded() {
	return (
		<p className="hypertyr-protection__needs">
			{ createInterpolateElement(
				CREDIT_CREATOR === creditRole( boot().settings )
					? __(
							'“With source” requires the <link>Content Creator name</link>.',
							'hypertyr'
					  )
					: __(
							'“With source” requires the <link>company name</link>.',
							'hypertyr'
					  ),
				{ link: <CompanyLink /> }
			) }
		</p>
	);
}

const OpenIcon = () => (
	<svg viewBox="0 0 16 16" aria-hidden="true">
		<path
			className="hypertyr-protection__arrow"
			d="M8 2.5v7.5m0 0L5 7m3 3 3-3"
		/>
		<path d="M3 13.5h10" />
	</svg>
);

const CreditedIcon = () => (
	<svg viewBox="0 0 16 16" aria-hidden="true">
		<rect x="2.5" y="3" width="11" height="10" rx="1.5" />
		<circle cx="6" cy="7" r="1.4" />
		<path d="M3.9 11c.5-1 1.2-1.5 2.1-1.5s1.6.5 2.1 1.5" />
		<path className="hypertyr-protection__name" d="M9.8 6.5h2M9.8 9h2" />
	</svg>
);

const BlockedIcon = () => (
	<svg viewBox="0 0 16 16" aria-hidden="true">
		<rect x="3.5" y="7.5" width="9" height="6" rx="1.2" />
		<path
			className="hypertyr-protection__shackle"
			d="M5.5 7.5V5.5a2.5 2.5 0 0 1 5 0v2"
		/>
		<path d="M8 10v1.5" />
	</svg>
);

export const MODES = [
	{
		value: 'open',
		label: __( 'Open', 'hypertyr' ),
		Icon: OpenIcon,
	},
	{
		value: 'credited',
		label: __( 'With source', 'hypertyr' ),
		Icon: CreditedIcon,
	},
	{
		value: 'blocked',
		label: __( 'Blocked', 'hypertyr' ),
		Icon: BlockedIcon,
	},
];

export default function ProtectionSlider( { value, onChange } ) {
	const credited =
		( MODES.find( ( mode ) => mode.value === value ) ?? MODES[ 0 ] )
			.value === 'credited';
	return (
		<StopSlider
			label={ __( 'Download protection', 'hypertyr' ) }
			stops={ MODES }
			value={ value }
			onChange={ onChange }
		>
			{ credited && ! ( boot().settings?.company ?? '' ).trim() && (
				<CompanyNeeded />
			) }
		</StopSlider>
	);
}
