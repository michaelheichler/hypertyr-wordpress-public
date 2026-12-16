/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { boot } from '../lib/boot';
import { LOCKED } from '../lib/services';
import ServiceLock, { useService } from './ServiceLock';
import DuplicateNotice from './DuplicateNotice';
import LabelSection from './LabelSection';
import TestSection from './TestSection';

export default function PanelBody( { id, data, onChange } ) {
	const locked = LOCKED.includes( useService() );
	if ( ! data.supported ) {
		return (
			<p className="hypertyr-muted">
				{ __(
					'Labels and Checks support JPEG, PNG and WebP images.',
					'hypertyr'
				) }
			</p>
		);
	}
	const canTest = boot().canTest;
	return (
		<>
			<DuplicateNotice id={ id } data={ data } />
			<LabelSection
				key={ `label-${ id }` }
				data={ data }
				onChange={ onChange }
			/>
			{ canTest && locked && (
				<ServiceLock features={ [ 'checks' ] } compact />
			) }
			{ canTest && ! locked && (
				<TestSection
					key={ `test-${ id }` }
					data={ data }
					onChange={ onChange }
				/>
			) }
		</>
	);
}
