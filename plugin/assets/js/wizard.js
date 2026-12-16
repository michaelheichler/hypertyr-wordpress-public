/* SPDX-License-Identifier: GPL-2.0-or-later */
import apiFetch from '@wordpress/api-fetch';
import { createRoot } from '@wordpress/element';
import domReady from '@wordpress/dom-ready';
import startTracking from './lib/analytics';
import { startWizard } from './lib/api';
import { applyTheme } from './lib/theme';
import UploaderReturn from './wizard/UploaderReturn';
import { UPLOADER_CHANGED } from './wizard/UploaderSwitch';
import UploadWizard from './wizard/UploadWizard';
import mountDialog from './wizard/WizardDialog';
import { joinCoreUploads } from './wizard/editorUploads';
import takeOverMediaFrames from './wizard/mediaFrames';
import './styles/admin.scss';
import './styles/panel.scss';
import './styles/suggest.scss';
import './styles/switch.scss';
import './styles/wizard.scss';
import './styles/uploader-switch.scss';

const mountAfterTitle = ( wrap, element ) => {
	const host = document.createElement( 'div' );
	host.className = 'hypertyr-root hypertyr-wizard-host';
	const title = wrap.querySelector( 'h1' );
	if ( title ) {
		title.after( host );
	} else {
		wrap.prepend( host );
	}
	applyTheme( host );
	createRoot( host ).render( element );
	document.addEventListener( UPLOADER_CHANGED, () =>
		window.location.reload()
	);
};

// Because the grid creates its frame on jQuery ready, before domReady runs.
takeOverMediaFrames();

domReady( () => {
	const takeover = document.querySelector(
		'.hypertyr-wizard-takeover .wrap'
	);
	if ( takeover ) {
		mountAfterTitle( takeover, <UploadWizard /> );
		startTracking( 'wizard' );
		return;
	}
	const core = document.querySelector( '.hypertyr-core-uploader .wrap' );
	if ( core ) {
		mountAfterTitle( core, <UploaderReturn /> );
		return;
	}
	mountDialog();
	if ( window.wp?.blockEditor ) {
		apiFetch.use( joinCoreUploads( startWizard ) );
	}
} );
