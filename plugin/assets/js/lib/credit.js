/* SPDX-License-Identifier: GPL-2.0-or-later */
export const CREDIT_COMPANY = 'company';
export const CREDIT_CREATOR = 'creator';

export const creditRole = ( settings ) =>
	settings?.credit_role === CREDIT_CREATOR ? CREDIT_CREATOR : CREDIT_COMPANY;

export const namesImageCreator = ( settings ) =>
	creditRole( settings ) === CREDIT_COMPANY;

// Because an image keeps the credit role it was labelled under, its own role decides.
export const imageNamesCreator = ( authorship, settings ) =>
	CREDIT_CREATOR !==
	( [ CREDIT_COMPANY, CREDIT_CREATOR ].includes( authorship?.credit_role )
		? authorship.credit_role
		: creditRole( settings ) );
