/* SPDX-License-Identifier: GPL-2.0-or-later */
import { createRoot } from '@wordpress/element';
import domReady from '@wordpress/dom-ready';
import startTracking from './lib/analytics';
import { applyTheme } from './lib/theme';
import App from './settings/App';
import './styles/admin.scss';
import './styles/settings.scss';
import './styles/overview.scss';
import './styles/popover-settings.scss';
import './styles/switch.scss';
import './styles/suggest.scss';
import './styles/authorship-settings.scss';
import './styles/protect-settings.scss';
import './styles/tests-settings.scss';
import './styles/upload-wizard-settings.scss';
import './styles/welcome.scss';

domReady( () => {
	const root = document.getElementById( 'hypertyr-settings' );
	if ( root ) {
		applyTheme( root );
		createRoot( root ).render( <App view={ root.dataset.view } /> );
		startTracking(
			root.dataset.view === 'settings' ||
				root.dataset.view === 'notifications'
				? 'settings'
				: 'overview'
		);
	}
} );
