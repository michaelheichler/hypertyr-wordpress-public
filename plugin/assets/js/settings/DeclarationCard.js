/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { Card, CardBody } from '@wordpress/components';
import { canSignDeclaration, hasMark } from '../lib/services';
import MarkSwitch from './MarkSwitch';
import RolePicker, { declarantRole } from './RolePicker';
import SaveBar from './SaveBar';
import Switch from './Switch';
import useSettingsDraft from './useSettingsDraft';

const DECLARATION_KEYS = [ 'signed_c2pa_declaration', 'declarant_role' ];

// Because Settings::save keeps omitted keys, a site without MARK leaves the stored MARK choice untouched.
const useCardDraft = ( connection ) =>
	useSettingsDraft(
		hasMark( connection )
			? [ ...DECLARATION_KEYS, 'invisible_mark' ]
			: DECLARATION_KEYS
	);

const declareHelp = ( connection ) => {
	if ( canSignDeclaration( connection ) ) {
		return __(
			'Free hUp signing adds the publisher’s C2PA declaration online. The image stays on this site.',
			'hypertyr'
		);
	}
	return connection.usable
		? __( 'Signed declarations are not enabled for this site.', 'hypertyr' )
		: __(
				'Free signing requires a public HTTPS address for this site.',
				'hypertyr'
		  );
};

export default function DeclarationCard( { connection = {} } ) {
	const { settings, status, change, save } = useCardDraft( connection );
	return (
		<Card className="hypertyr-card hypertyr-declaration">
			<CardBody>
				<h3 className="hypertyr-card__title">
					{ __( 'Signed declarations and watermarks', 'hypertyr' ) }
				</h3>
				<p className="hypertyr-muted">
					{ __(
						'Downloaded copies can carry optional signed origin notes and invisible watermarks.',
						'hypertyr'
					) }
				</p>
				<RolePicker
					role={ declarantRole( settings ) }
					disabled={ ! connection.usable }
					onPick={ change( 'declarant_role' ) }
				/>
				<div className="hypertyr-declaration__switch">
					<Switch
						id="hypertyr-signed-c2pa-declaration"
						label={ __( 'Signed C2PA declaration', 'hypertyr' ) }
						help={ declareHelp( connection ) }
						checked={ !! settings.signed_c2pa_declaration }
						disabled={ ! canSignDeclaration( connection ) }
						onChange={ change( 'signed_c2pa_declaration' ) }
					/>
				</div>
				<MarkSwitch
					connection={ connection }
					checked={ settings.invisible_mark }
					onChange={ change( 'invisible_mark' ) }
				/>
				<SaveBar
					status={ status }
					onSave={ () => save() }
					label={ __( 'Save declaration settings', 'hypertyr' ) }
					savedText={ __(
						'The declaration settings are saved.',
						'hypertyr'
					) }
				/>
			</CardBody>
		</Card>
	);
}
