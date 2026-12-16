/* SPDX-License-Identifier: GPL-2.0-or-later */
import { Modal } from '@wordpress/components';
import {
	createRoot,
	useCallback,
	useEffect,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { applyTheme } from '../lib/theme';
import { DIALOG, inboxOf, onDialogRequest } from './channel';
import { addToLibrary } from './library';
import { UPLOADER_CHANGED } from './UploaderSwitch';
import UploadWizard from './UploadWizard';

const dialogHost = ( frame, close ) => ( {
	inbox: inboxOf( DIALOG ),
	exit: null,
	onClose: close,
	onUploaded: ( id ) =>
		addToLibrary( frame, [ id ] ).catch( () => undefined ),
} );

// Because the core uploader takes over in place, the editor never reloads.
function useCloseOnCoreUploader( close ) {
	useEffect( () => {
		const changed = ( event ) => event.detail?.core && close();
		document.addEventListener( UPLOADER_CHANGED, changed );
		return () => document.removeEventListener( UPLOADER_CHANGED, changed );
	}, [ close ] );
}

function WizardDialog() {
	const [ request, setRequest ] = useState( null );
	useEffect(
		() => onDialogRequest( ( frame ) => setRequest( { frame } ) ),
		[]
	);
	const dismiss = useCallback( () => setRequest( null ), [] );
	useCloseOnCoreUploader( dismiss );
	useEffect( () => {
		if ( ! request ) {
			return;
		}
		const modal = document.querySelector( '.hypertyr-wizard-dialog' );
		if ( modal ) {
			// Use the dialog surface because its parent is the dimmed page overlay.
			applyTheme( modal, modal );
		}
	}, [ request ] );
	if ( ! request ) {
		return null;
	}
	return (
		<Modal
			className="hypertyr-root hypertyr-wizard-dialog"
			contentLabel={ __( 'hypertyr Upload Wizard', 'hypertyr' ) }
			onRequestClose={ dismiss }
			size="large"
			__experimentalHideHeader
		>
			<UploadWizard host={ dialogHost( request.frame, dismiss ) } />
		</Modal>
	);
}

export default function mountDialog() {
	const host = document.createElement( 'div' );
	document.body.append( host );
	createRoot( host ).render( <WizardDialog /> );
}
