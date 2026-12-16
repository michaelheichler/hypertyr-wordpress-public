/* SPDX-License-Identifier: GPL-2.0-or-later */
import { setLabel, startTest } from './api';

export default async function labelThenTest(
	id,
	kind,
	{
		hasLabel = false,
		keepMislabel = false,
		checkId = null,
		onLabelled = () => {},
	} = {}
) {
	if ( ! hasLabel ) {
		onLabelled( await setLabel( id, kind, keepMislabel, checkId ) );
	}
	return startTest( id );
}
