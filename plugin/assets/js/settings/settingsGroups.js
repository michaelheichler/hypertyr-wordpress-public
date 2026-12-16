/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import ProductLockup, {
	CERT,
	MARK,
	PROTECT,
} from '../components/ProductLockup';
import { Action as ConnectionAction } from '../components/ServiceLock';
import { hasMark, hasPaidChecks, isLocked, serviceOf } from '../lib/services';
import AccountCard from './AccountCard';
import AuthorshipCard from './AuthorshipCard';
import CertCard from './CertCard';
import DataCard from './DataCard';
import DefaultsCard from './DefaultsCard';
import MarkCard from './MarkCard';
import { PROTECT_NAME } from './planSummary';
import PopoverCard from './PopoverCard';
import ProtectCard from './ProtectCard';
import RemoveCard from './RemoveCard';
import TestsCard from './TestsCard';
import UploadWizardCard from './UploadWizardCard';

export const groupAnchor = ( id ) => `hypertyr-group-${ id }`;

const productHeading = ( word ) => (
	<ProductLockup
		word={ word }
		width={ 180 }
		className="hypertyr-group__lockup"
	/>
);

const defaultGroups = ( state ) => [
	{
		id: 'defaults',
		section: 'defaults',
		sectionTitle: __( 'Site defaults', 'hypertyr' ),
		title: __( 'Label defaults', 'hypertyr' ),
		repeatsTitle: true,
		render: () => <DefaultsCard />,
	},
	{
		id: 'authorship',
		section: 'defaults',
		sectionTitle: __( 'Site defaults', 'hypertyr' ),
		title: __( 'Credits', 'hypertyr' ),
		render: () => <AuthorshipCard />,
	},
	{
		id: 'popover',
		section: 'defaults',
		sectionTitle: __( 'Site defaults', 'hypertyr' ),
		title: __( 'Popover', 'hypertyr' ),
		repeatsTitle: true,
		render: () => <PopoverCard />,
	},
	{
		id: 'wizard',
		section: 'defaults',
		sectionTitle: __( 'Site defaults', 'hypertyr' ),
		title: __( 'Upload Wizard', 'hypertyr' ),
		repeatsTitle: true,
		render: () => <UploadWizardCard />,
	},
	{
		id: 'checks',
		section: 'defaults',
		sectionTitle: __( 'Site defaults', 'hypertyr' ),
		title: __( 'Permissions', 'hypertyr' ),
		repeatsTitle: true,
		hidden: ! hasPaidChecks( state ),
		render: () => <TestsCard />,
	},
];

const productGroups = ( state ) => [
	{
		id: 'protect',
		section: 'products',
		sectionTitle: __( 'Products', 'hypertyr' ),
		title: PROTECT_NAME,
		heading: productHeading( PROTECT ),
		render: () => <ProtectCard connection={ state.connection } />,
	},
	{
		id: 'mark',
		section: 'products',
		sectionTitle: __( 'Products', 'hypertyr' ),
		title: 'hypertyr MARK',
		hidden: ! hasMark( state.connection ),
		heading: productHeading( MARK ),
		render: () => <MarkCard connection={ state.connection } />,
	},
	{
		id: 'cert',
		section: 'products',
		sectionTitle: __( 'Products', 'hypertyr' ),
		title: 'hypertyr CERT',
		hidden: ! state.capabilities?.qr,
		heading: productHeading( CERT ),
		render: () => <CertCard />,
	},
];

// Because a card that repeats the group heading drops its own title.
export const settingsGroups = ( state ) =>
	[
		{
			id: 'account',
			section: 'account',
			title: __( 'Account and Plan', 'hypertyr' ),
			render: () =>
				isLocked( state.connection ) ? (
					<div className="hypertyr-account-connect">
						<ConnectionAction
							service={ serviceOf( state.connection ) }
						/>
					</div>
				) : (
					<AccountCard connection={ state.connection } />
				),
		},
		...defaultGroups( state ),
		...productGroups( state ),
		{
			id: 'data',
			section: 'closing',
			sectionRule: true,
			title: __( 'Privacy and data', 'hypertyr' ),
			render: () => <DataCard />,
		},
		{
			id: 'remove',
			section: 'closing',
			title: __( 'Remove', 'hypertyr' ),
			render: () => <RemoveCard connection={ state.connection } />,
		},
	].filter( ( group ) => ! group.hidden );
