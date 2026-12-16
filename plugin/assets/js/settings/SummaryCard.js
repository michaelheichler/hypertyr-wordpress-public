/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, CardBody } from '@wordpress/components';
import { hasPaidChecks } from '../lib/services';
import QuotaMeter from './QuotaMeter';
import { wordpressPlanLabel } from './planSummary';

export const tierLabel = ( tier ) =>
	wordpressPlanLabel( tier ) ??
	{
		free: __( 'Free', 'hypertyr' ),
		beta: __( 'Beta', 'hypertyr' ),
		starter: __( 'Starter', 'hypertyr' ),
		plus: __( 'Plus', 'hypertyr' ),
		pro: __( 'Pro', 'hypertyr' ),
		business: __( 'Business', 'hypertyr' ),
		agency: __( 'Agency', 'hypertyr' ),
		enterprise: __( 'Enterprise', 'hypertyr' ),
		lab: __( 'Lab', 'hypertyr' ),
	}[ tier ] ??
	tier ??
	'';

function Actions( { urls, wizard } ) {
	return (
		<div className="hypertyr-account__actions">
			<Button
				variant="primary"
				href={ urls.upload }
				data-hypertyr-track="overview.upload"
				__next40pxDefaultSize
			>
				{ wizard
					? __( 'Open Upload Wizard', 'hypertyr' )
					: __( 'Upload images', 'hypertyr' ) }
			</Button>
			<Button
				variant="secondary"
				href={ urls.library }
				__next40pxDefaultSize
			>
				{ __( 'Open Media Library', 'hypertyr' ) }
			</Button>
			<Button
				variant="tertiary"
				href={ urls.settings }
				__next40pxDefaultSize
			>
				{ __( 'Settings', 'hypertyr' ) }
			</Button>
		</div>
	);
}

export default function SummaryCard( { state } ) {
	const { connection, tier, urls } = state;
	const account = connection.account ?? {};
	const checks = hasPaidChecks( state );
	return (
		<Card className="hypertyr-card hypertyr-summary">
			<CardBody>
				<div className="hypertyr-account__grid">
					<div>
						<h2 className="hypertyr-card__title">
							{ checks
								? __( 'Account and Quota', 'hypertyr' )
								: __( 'Account', 'hypertyr' ) }
						</h2>
						<p className="hypertyr-account__name">
							{ account.display_name ||
								__( 'hypertyr Account', 'hypertyr' ) }
						</p>
						<p className="hypertyr-muted">
							{ sprintf(
								/* translators:because word order varies, %s holds the Tier name */
								__(
									'The Account uses the %s Tier.',
									'hypertyr'
								),
								tierLabel( tier )
							) }
						</p>
					</div>
					{ checks && (
						<QuotaMeter quota={ connection.quota ?? {} } />
					) }
				</div>
				<Actions
					urls={ urls }
					wizard={ !! state.uploadWizard?.active }
				/>
			</CardBody>
		</Card>
	);
}
