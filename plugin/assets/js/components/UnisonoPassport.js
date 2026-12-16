/* SPDX-License-Identifier: GPL-2.0-or-later */
import { __ } from '@wordpress/i18n';
import { adminLocale } from '../lib/boot';

const isGerman = ( locale ) =>
	String( locale ?? '' )
		.toLowerCase()
		.startsWith( 'de' );

const pickLocale = ( item, base, german ) => {
	if ( ! item ) {
		return null;
	}
	return german
		? item[ `${ base }_de` ] || item[ `${ base }_en` ] || null
		: item[ `${ base }_en` ] || item[ `${ base }_de` ] || null;
};

function VerdictCompass( { compass, german } ) {
	const headline = pickLocale( compass, 'headline', german );
	const guidance = pickLocale( compass, 'guidance', german );
	if ( ! headline && ! guidance ) {
		return null;
	}
	return (
		<div className={ `hypertyr-admin-compass is-${ compass.kind }` }>
			{ headline && (
				<p className="hypertyr-admin-compass__headline">{ headline }</p>
			) }
			{ guidance && (
				<p className="hypertyr-admin-compass__guidance">{ guidance }</p>
			) }
		</div>
	);
}

function FileJourney( { journey, german } ) {
	const text = pickLocale( journey, 'text', german );
	if ( ! text ) {
		return null;
	}
	return (
		<div className="hypertyr-admin-journey" data-code={ journey.code }>
			<span className="hypertyr-admin-journey__label">
				{ __( 'File & metadata', 'hypertyr' ) }
			</span>
			<p className="hypertyr-admin-journey__text">{ text }</p>
		</div>
	);
}

function CheckRow( { row, german } ) {
	const state = row.missing_measurement === true ? 'unavailable' : row.state;
	return (
		<li className="hypertyr-admin-passport__item">
			<span className="hypertyr-admin-passport__name">
				{ pickLocale( row, 'label', german ) || row.key }
			</span>
			<span className={ `hypertyr-admin-passport__state is-${ state }` }>
				{ pickLocale( row, 'state_label', german ) || row.state }
			</span>
		</li>
	);
}

function PassportGrid( { passport, german } ) {
	if ( passport.length === 0 ) {
		return null;
	}
	return (
		<div className="hypertyr-admin-passport">
			<span className="hypertyr-admin-passport__title">
				{ __( 'Authenticity passport', 'hypertyr' ) }
			</span>
			<ul className="hypertyr-admin-passport__grid">
				{ passport.map( ( row ) => (
					<CheckRow key={ row.key } row={ row } german={ german } />
				) ) }
			</ul>
		</div>
	);
}

export default function UnisonoPassport( { result, compact = false } ) {
	const journey = result?.file_journey;
	const compass = result?.verdict_compass;
	const passport = Array.isArray( result?.passport ) ? result.passport : [];
	if ( ! journey && ! compass && passport.length === 0 ) {
		return null;
	}
	const german = isGerman( adminLocale() );

	return (
		<div
			className={ `hypertyr-unisono${ compact ? ' is-compact' : '' }` }
			data-testid="hypertyr-unisono-passport"
		>
			<VerdictCompass compass={ compass } german={ german } />
			<FileJourney journey={ journey } german={ german } />
			<PassportGrid passport={ passport } german={ german } />
		</div>
	);
}
