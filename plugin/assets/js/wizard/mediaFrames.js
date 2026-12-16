/* SPDX-License-Identifier: GPL-2.0-or-later */
import { createRoot } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { applyTheme } from '../lib/theme';
import { inboxOf, requestDialog } from './channel';
import { divertTo, takesOverFrame } from './divert';
import { addToLibrary, selectInFrame } from './library';
import { UPLOADER_CHANGED } from './UploaderSwitch';
import UploadWizard from './UploadWizard';

// Because plupload runs handlers with the highest priority first.
const BEFORE_CORE = 100;

const ignoreFailure = () => undefined;

const frameHost = ( frame ) => ( {
	inbox: inboxOf( frame ),
	exit: {
		label: __( 'Show in Media Library', 'hypertyr' ),
		onClick: () => frame.content.mode( 'browse' ),
	},
	onUploaded: ( id ) => addToLibrary( frame, [ id ] ).catch( ignoreFailure ),
	onSettled: ( ids ) => selectInFrame( frame, ids ).catch( ignoreFailure ),
} );

// Because the modal marks the parked browse button as hidden.
const showCoreUploader = ( frame ) => {
	frame.content.render();
	frame.uploader?.$browser?.removeAttr( 'aria-hidden' );
};

const wizardTab = ( View ) =>
	View.extend( {
		className:
			'hypertyr-root hypertyr-wizard-host hypertyr-wizard-host--frame',

		render() {
			if ( ! this.root ) {
				this.root = createRoot( this.el );
				this.followSwitch = ( event ) =>
					event.detail?.core && showCoreUploader( this.controller );
				document.addEventListener(
					UPLOADER_CHANGED,
					this.followSwitch
				);
			}
			this.root.render(
				<UploadWizard host={ frameHost( this.controller ) } />
			);
			return this;
		},

		ready() {
			applyTheme( this.el );
		},

		remove() {
			document.removeEventListener( UPLOADER_CHANGED, this.followSwitch );
			this.root?.unmount();
			this.root = null;
			return View.prototype.remove.apply( this, arguments );
		},
	} );

const takeOverUploadTab = ( Select, WizardTab ) => {
	const coreUploadContent = Select.prototype.uploadContent;
	Select.prototype.uploadContent = function ( ...args ) {
		if ( ! takesOverFrame( this ) ) {
			return coreUploadContent.apply( this, args );
		}
		this.$el.removeClass( 'hide-toolbar' );
		this.content.set( new WizardTab( { controller: this } ) );
	};
};

const divertWindowUploads = ( UploaderWindow ) => {
	const coreReady = UploaderWindow.prototype.ready;
	UploaderWindow.prototype.ready = function ( ...args ) {
		const fresh = ! this.uploader;
		const result = coreReady.apply( this, args );
		if ( fresh ) {
			this.uploader?.uploader?.bind(
				'FilesAdded',
				divertTo( this.controller ),
				null,
				BEFORE_CORE
			);
		}
		return result;
	};
};

// Because a capture listener runs before the jQuery handler on Add New.
const openFromAddNew = () =>
	document.addEventListener(
		'click',
		( event ) => {
			const button = event.target.closest?.(
				'#wp-media-grid .page-title-action'
			);
			const frame = window.wp.media.frame;
			if ( ! button || ! frame || ! takesOverFrame( frame ) ) {
				return;
			}
			event.preventDefault();
			event.stopPropagation();
			requestDialog( frame );
		},
		true
	);

export default function takeOverMediaFrames() {
	const media = window.wp?.media;
	if ( ! media?.view?.UploaderWindow || ! media.view.MediaFrame?.Select ) {
		return;
	}
	divertWindowUploads( media.view.UploaderWindow );
	takeOverUploadTab( media.view.MediaFrame.Select, wizardTab( media.View ) );
	openFromAddNew();
}
