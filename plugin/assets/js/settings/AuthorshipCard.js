/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Card, CardBody } from '@wordpress/components';
import SuggestField from '../components/SuggestField';
import { boot } from '../lib/boot';
import { CREDIT_COMPANY, CREDIT_CREATOR, creditRole } from '../lib/credit';
import ApplyChoice from './ApplyChoice';
import SaveBar from './SaveBar';
import Switch from './Switch';
import useSettingsDraft from './useSettingsDraft';

const KEYS = [ 'company', 'credit_role', 'copyright_notice' ];

const ROLES = [
	{ value: CREDIT_COMPANY, label: __( 'Company', 'hypertyr' ) },
	{ value: CREDIT_CREATOR, label: __( 'Content Creator', 'hypertyr' ) },
];

function RoleChoice( { value, onChange } ) {
	return (
		<fieldset className="hypertyr-roles hypertyr-roles--pair">
			<legend className="hypertyr-field-label">
				{ __( 'Site credit', 'hypertyr' ) }
			</legend>
			<div className="hypertyr-roles__grid">
				{ ROLES.map( ( role ) => (
					<div key={ role.value } className="hypertyr-roles__option">
						<input
							type="radio"
							id={ `hypertyr-credit-role-${ role.value }` }
							name="hypertyr-credit-role"
							value={ role.value }
							checked={ value === role.value }
							onChange={ () => onChange( role.value ) }
						/>
						<label
							htmlFor={ `hypertyr-credit-role-${ role.value }` }
							className="hypertyr-roles__tile"
						>
							<span className="hypertyr-roles__name">
								{ role.label }
							</span>
						</label>
					</div>
				) ) }
			</div>
		</fieldset>
	);
}

const changesCredit = ( draft ) =>
	KEYS.some(
		( key ) =>
			String( draft[ key ] ?? '' ).trim() !==
			String( boot().settings?.[ key ] ?? '' ).trim()
	);

const creditPrompt = ( count ) =>
	sprintf(
		/* translators:because plural forms vary, %s holds the labelled images */
		_n(
			'<b>%s labelled image</b> carries the previous credit.',
			'<b>%s labelled images</b> carry the previous credit.',
			count,
			'hypertyr'
		),
		count.toLocaleString()
	);

export default function AuthorshipCard() {
	const { settings, status, change, save, reset } = useSettingsDraft( KEYS );
	const [ asking, setAsking ] = useState( false );
	const [ applied, setApplied ] = useState( null );
	const suggestions = boot().authorship_suggestions ?? {};
	const count = Number( boot().labelled_count ?? 0 );
	const role = creditRole( settings );
	const nameRole = ROLES.find( ( option ) => option.value === role );
	const requestSave = () => {
		if ( count > 0 && changesCredit( settings ) ) {
			setAsking( true );
			return;
		}
		setApplied( null );
		save();
	};
	const choose = ( applyTo ) => {
		setAsking( false );
		if ( null === applyTo ) {
			return;
		}
		setApplied( applyTo );
		save( { apply_to: applyTo } );
	};
	return (
		<Card className="hypertyr-card hypertyr-authorship">
			<CardBody>
				<RoleChoice
					value={ role }
					onChange={ change( 'credit_role' ) }
				/>
				<div className="hypertyr-authorship__fields">
					<SuggestField
						id="hypertyr-company"
						label={ nameRole.label }
						value={ settings.company }
						suggestion={ suggestions[ role ] }
						onChange={ change( 'company' ) }
					/>
				</div>
				<div className="hypertyr-authorship__switches">
					<Switch
						id="hypertyr-copyright-notice"
						label={ __( 'Copyright notice', 'hypertyr' ) }
						checked={ !! settings.copyright_notice }
						onChange={ change( 'copyright_notice' ) }
					/>
				</div>
				{ asking ? (
					<ApplyChoice
						count={ count }
						prompt={ creditPrompt( count ) }
						onChoose={ choose }
					/>
				) : (
					<SaveBar
						status={ status }
						onSave={ requestSave }
						onDiscard={ reset }
						label={ __( 'Save credits', 'hypertyr' ) }
						errorTitle={ __(
							'Could not save Credits',
							'hypertyr'
						) }
						savedText={
							'all' === applied
								? __(
										'The credits are saved. Labelled images update in the background.',
										'hypertyr'
								  )
								: __( 'The credits are saved.', 'hypertyr' )
						}
					/>
				) }
			</CardBody>
		</Card>
	);
}
