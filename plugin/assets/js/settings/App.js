/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useEffect, useState } from '@wordpress/element';
import { boot, subscribe } from '../lib/boot';
import { glowField } from '../lib/glowField';
import { COMPANY_FIELD } from './ProtectionSlider';
import BugReportCard from './BugReportCard';
import Header from './Header';
import { ExposedNotice, OutcomeNotice } from './Notices';
import NotificationsView from './NotificationsView';
import OrganisationsPanel from './OrganisationsPanel';
import OverviewView from './OverviewView';
import SectionNav from './SectionNav';
import SettingsView from './SettingsView';
import StatusView from './StatusView';
import Welcome from './Welcome';

export const VIEW = {
	overview: 'overview',
	settings: 'settings',
	notifications: 'notifications',
	status: 'status',
};

export default function App( { view = VIEW.overview } ) {
	const [ state, setState ] = useState( boot() );
	useEffect( () => subscribe( setState ), [] );
	const onSettings = view === VIEW.settings;
	const onNotifications = view === VIEW.notifications;
	const onStatus = view === VIEW.status;
	useEffect( () => {
		const target = window.location.hash.slice( 1 );
		if ( onSettings && target === COMPANY_FIELD ) {
			glowField( target );
		}
	}, [ onSettings ] );

	return (
		<div className="hypertyr-app">
			<Header connection={ state.connection } view={ view } />
			<OutcomeNotice />
			<ExposedNotice health={ state.health } />
			{ ! onSettings && ! onNotifications && ! onStatus && (
				<Welcome connection={ state.connection } />
			) }
			{ onNotifications && <NotificationsView state={ state } /> }
			{ onStatus && <StatusView state={ state } /> }
			{ onStatus && <BugReportCard /> }
			{ ! onNotifications && ! onStatus && (
				<div className="hypertyr-layout">
					<div className="hypertyr-layout__main">
						{ onSettings ? (
							<SettingsView state={ state } />
						) : (
							<OverviewView state={ state } />
						) }
					</div>
					<div className="hypertyr-layout__side">
						{ onSettings ? (
							<SectionNav state={ state } />
						) : (
							<OrganisationsPanel />
						) }
					</div>
				</div>
			) }
		</div>
	);
}
