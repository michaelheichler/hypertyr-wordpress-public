/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import SiteNotificationsCard from './SiteNotificationsCard';

export default function NotificationsView( { state } ) {
	return (
		<div className="hypertyr-notifications-page">
			<div className="hypertyr-notifications-page__head">
				<div>
					<h2 className="hypertyr-notifications-page__title">
						{ __( 'Notifications', 'hypertyr' ) }
					</h2>
				</div>
			</div>
			<SiteNotificationsCard state={ state } />
		</div>
	);
}
