/* SPDX-License-Identifier: GPL-2.0-or-later */
import { createRoot } from '@wordpress/element';
import domReady from '@wordpress/dom-ready';
import { applyTheme } from './lib/theme';
import WizardPin from './pin/WizardPin';
import './styles/admin.scss';
import './styles/pin.scss';

domReady( () => {
	const initial = window.hypertyrPin;
	if ( ! initial?.active ) {
		return;
	}
	const host = document.createElement( 'div' );
	host.className = 'hypertyr-root hypertyr-pin-host';
	document.body.append( host );
	applyTheme( host );
	createRoot( host ).render( <WizardPin initial={ initial } /> );
} );
