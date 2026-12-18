/* SPDX-License-Identifier: GPL-2.0-or-later */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Button,
	Card,
	CardBody,
	CheckboxControl,
	Notice,
	TextareaControl,
} from '@wordpress/components';
import { fetchBugReport, sendBugReport } from '../lib/api';

export const DESCRIPTION_LIMIT = 1000;

const TITLE_ID = 'hypertyr-bug-report-title';

function outcomeNotice( outcome ) {
	if ( outcome === 'sent' ) {
		return {
			status: 'success',
			text: __(
				'The report reached hypertyr, which is grateful for the help.',
				'hypertyr'
			),
		};
	}
	return {
		status: 'warning',
		text: __( 'The report could not be sent.', 'hypertyr' ),
	};
}

// Because the backend refuses an empty report, the log size gates the button.
function useRecordCount() {
	const [ records, setRecords ] = useState( 0 );
	useEffect( () => {
		let cancelled = false;
		fetchBugReport()
			.then( ( summary ) => {
				if ( ! cancelled ) {
					setRecords( Number( summary?.records ) || 0 );
				}
			} )
			.catch( () => {} );
		return () => {
			cancelled = true;
		};
	}, [] );
	return [ records, setRecords ];
}

function useBugReport() {
	const [ description, setDescription ] = useState( '' );
	const [ consent, setConsent ] = useState( false );
	const [ sending, setSending ] = useState( false );
	const [ outcome, setOutcome ] = useState( null );
	const [ records, setRecords ] = useRecordCount();
	const filled = description.trim() !== '' || records > 0;

	const send = () => {
		setSending( true );
		setOutcome( null );
		sendBugReport( description, true )
			.then( () => {
				setOutcome( 'sent' );
				setDescription( '' );
				setConsent( false );
				setRecords( 0 );
			} )
			.catch( () => setOutcome( 'failed' ) )
			.finally( () => setSending( false ) );
	};

	return {
		description,
		setDescription,
		consent,
		setConsent,
		sending,
		outcome,
		ready: consent && filled && ! sending,
		send,
	};
}

// Because a finished send replaces the button state, focus moves to the result.
function useOutcomeFocus( outcome ) {
	const ref = useRef( null );
	useEffect( () => {
		if ( outcome ) {
			ref.current?.focus();
		}
	}, [ outcome ] );
	return ref;
}

export default function BugReportCard() {
	const report = useBugReport();
	const noticeRef = useOutcomeFocus( report.outcome );
	const notice = report.outcome ? outcomeNotice( report.outcome ) : null;
	const onSubmit = ( event ) => {
		event.preventDefault();
		if ( report.ready ) {
			report.send();
		}
	};

	return (
		<Card className="hypertyr-card hypertyr-bug-report">
			<CardBody>
				<h3 id={ TITLE_ID } className="hypertyr-card__title">
					{ __( 'Problem report', 'hypertyr' ) }
				</h3>
				<form
					className="hypertyr-bug-report__form"
					aria-labelledby={ TITLE_ID }
					onSubmit={ onSubmit }
				>
					<TextareaControl
						className="hypertyr-bug-report__description"
						label={ __( 'Description (optional)', 'hypertyr' ) }
						value={ report.description }
						onChange={ report.setDescription }
						maxLength={ DESCRIPTION_LIMIT }
						rows={ 4 }
						__nextHasNoMarginBottom
					/>
					<CheckboxControl
						className="hypertyr-bug-report__consent"
						label={ __(
							'The report goes to hypertyr and helps improve its services.',
							'hypertyr'
						) }
						checked={ report.consent }
						onChange={ report.setConsent }
						__nextHasNoMarginBottom
					/>
					{ notice && (
						<div
							ref={ noticeRef }
							tabIndex={ -1 }
							className="hypertyr-bug-report__result"
						>
							<Notice
								status={ notice.status }
								isDismissible={ false }
							>
								{ notice.text }
							</Notice>
						</div>
					) }
					<div className="hypertyr-bug-report__actions">
						<Button
							type="submit"
							variant="primary"
							isBusy={ report.sending }
							disabled={ ! report.ready }
							accessibleWhenDisabled
						>
							{ report.sending
								? __( 'Sending…', 'hypertyr' )
								: __( 'Send report', 'hypertyr' ) }
						</Button>
					</div>
				</form>
			</CardBody>
		</Card>
	);
}
