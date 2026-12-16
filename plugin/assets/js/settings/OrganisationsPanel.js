/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { Card, CardBody } from '@wordpress/components';
import { boot } from '../lib/boot';

export default function OrganisationsPanel() {
	const panel = boot().config.enterprise ?? {};
	if ( ! panel.title ) {
		return null;
	}
	return (
		<Card
			className="hypertyr-card hypertyr-orgs"
			as="aside"
			aria-labelledby="hypertyr-orgs-title"
		>
			<CardBody>
				<h2 id="hypertyr-orgs-title" className="hypertyr-card__title">
					{ panel.title }
				</h2>
				<ul className="hypertyr-orgs__points">
					{ ( panel.points ?? [] ).map( ( point ) => (
						<li key={ point }>{ point }</li>
					) ) }
				</ul>
				{ panel.cta_url && (
					<a href={ panel.cta_url } className="hypertyr-orgs__cta">
						{ panel.cta_label ||
							__( 'Contact hypertyr', 'hypertyr' ) }
					</a>
				) }
			</CardBody>
		</Card>
	);
}
