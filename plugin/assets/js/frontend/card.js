/* SPDX-License-Identifier: GPL-2.0-or-later */
import { platformDate, UTC } from '../lib/dates';
import { element } from './dom';
import { brandMark, icon } from './icons';
import { qrSvg } from './qr';

const KIND_TONE = {
	human_generated: 'leaning_authentic',
	ai_modified: 'leaning_synthetic',
	ai_generated: 'synthetic',
};

const VERIFIED_PILL_KIND = {
	authentic: 'human_generated',
	synthetic: 'ai_generated',
};

const COMPASS_TIERS = [
	'synthetic',
	'leaning_synthetic',
	'diffuse',
	'leaning_authentic',
	'authentic',
];

const normalizeTier = ( tier ) =>
	tier === 'inconclusive' ? 'diffuse' : tier;

const isGermanLocale = ( locale ) =>
	String( locale ?? '' )
		.toLowerCase()
		.startsWith( 'de' );

const pickLocale = ( item, base, locale ) => {
	if ( ! item ) {
		return null;
	}
	return isGermanLocale( locale )
		? item[ `${ base }_de` ] || item[ `${ base }_en` ] || null
		: item[ `${ base }_en` ] || item[ `${ base }_de` ] || null;
};

// Because a pill without a stored wording reads Label words.
const namesResult = ( data ) => !! data.checked && data.wording === 'result';

const credit = ( value ) => {
	if ( ! value?.company ) {
		return null;
	}
	const line = element( 'p', 'hypertyr-pop__credit' );
	line.append( element( 'b', '', value.company ) );
	if ( value.creator ) {
		line.append(
			element(
				'span',
				'hypertyr-pop__credit-who',
				`· ${ value.creator }`
			)
		);
	}
	return line;
};

const compass = ( data, config ) => {
	if ( ! data.checked || data.withdrawn ) {
		return null;
	}
	const tone = normalizeTier( toneOf( data ) );
	if ( ! COMPASS_TIERS.includes( tone ) ) {
		return null;
	}
	const box = element( 'div', 'hypertyr-compass' );
	const activeLabel = config.results?.[ tone ];
	if ( activeLabel ) {
		box.append( element( 'span', 'hypertyr-sr', activeLabel ) );
	}
	const track = element( 'div', 'hypertyr-compass__track' );
	track.setAttribute( 'aria-hidden', 'true' );
	COMPASS_TIERS.forEach( ( tier ) => {
		const seg = element(
			'span',
			`hypertyr-compass__seg is-${ tier }${
				tier === tone ? ' is-on' : ''
			}`
		);
		track.append( seg );
	} );
	box.append( track );
	const leftPole = config.results?.synthetic;
	const rightPole = config.results?.authentic;
	if ( leftPole || rightPole ) {
		const rowEl = element( 'div', 'hypertyr-compass__row' );
		if ( leftPole ) {
			const activeLeft =
				tone === 'synthetic' || tone === 'leaning_synthetic';
			rowEl.append(
				element(
					'span',
					`hypertyr-compass__pole is-synthetic${
						activeLeft ? ' is-active' : ''
					}`,
					leftPole
				)
			);
		}
		if (
			activeLabel &&
			activeLabel !== leftPole &&
			activeLabel !== rightPole
		) {
			rowEl.append(
				element( 'span', 'hypertyr-compass__tier', activeLabel )
			);
		}
		if ( rightPole ) {
			const activeRight =
				tone === 'authentic' || tone === 'leaning_authentic';
			rowEl.append(
				element(
					'span',
					`hypertyr-compass__pole is-authentic${
						activeRight ? ' is-active' : ''
					}`,
					rightPole
				)
			);
		}
		box.append( rowEl );
	}
	const detail = data.items?.verdict_compass;
	const headline = pickLocale( detail, 'headline', config.locale );
	if ( headline ) {
		box.append( element( 'p', 'hypertyr-compass__headline', headline ) );
	}
	return box;
};

const compassGuidance = ( data, config ) => {
	if ( ! data.checked || data.withdrawn ) {
		return null;
	}
	const guidance = pickLocale(
		data.items?.verdict_compass,
		'guidance',
		config.locale
	);
	return guidance
		? element( 'p', 'hypertyr-compass__guidance', guidance )
		: null;
};

const fileJourney = ( data, config ) => {
	if ( ! data.checked || data.withdrawn ) {
		return null;
	}
	const journey = data.items?.file_journey;
	const text = pickLocale( journey, 'text', config.locale );
	if ( ! text ) {
		return null;
	}
	const block = element( 'div', 'hypertyr-journey' );
	if ( journey.code ) {
		block.dataset.code = journey.code;
	}
	if ( config.strings?.file_journey ) {
		block.append(
			element(
				'span',
				'hypertyr-journey__kicker',
				config.strings.file_journey
			)
		);
	}
	block.append( element( 'p', 'hypertyr-journey__text', text ) );
	return block;
};

const passportBlock = ( data, config ) => {
	if ( ! data.checked || data.withdrawn ) {
		return null;
	}
	const rows = data.items?.passport;
	if ( ! Array.isArray( rows ) || ! rows.length ) {
		return null;
	}
	const box = element( 'div', 'hypertyr-passport' );
	if ( config.strings?.passport ) {
		box.append(
			element( 'p', 'hypertyr-passport__title', config.strings.passport )
		);
	}
	const grid = element( 'ul', 'hypertyr-passport__grid' );
	rows.forEach( ( item ) => {
		const li = element( 'li', 'hypertyr-passport__item' );
		const state =
			item.missing_measurement === true ? 'unavailable' : item.state;
		li.append(
			element(
				'span',
				'hypertyr-passport__name',
				pickLocale( item, 'label', config.locale ) ?? item.key
			),
			element( 'span', 'hypertyr-sr', ': ' ),
			element(
				'span',
				`hypertyr-passport__state is-${ state }`,
				pickLocale( item, 'state_label', config.locale ) ?? item.state
			)
		);
		grid.append( li );
	} );
	box.append( grid );
	return box;
};

const row = ( list, label, value, valueClass = '' ) =>
	list.append(
		element( 'dt', '', label ),
		element( 'dd', valueClass, value )
	);

const facts = ( fill ) => {
	const list = element( 'dl', 'hypertyr-pop__facts' );
	fill( list );
	return list.childElementCount ? list : null;
};

const checkFacts = ( data, config ) => {
	const { strings, results, certainties, locale, timezone } = config;
	const items = data.items ?? {};
	return facts( ( list ) => {
		// Because a title in Result words already names the Result.
		if ( items.result && ! namesResult( data ) ) {
			const resultKey = normalizeTier( items.result );
			row(
				list,
				strings.result,
				results[ resultKey ] ?? results[ items.result ] ?? items.result
			);
		}
		if ( certainties[ items.certainty ] ) {
			row( list, strings.certainty, certainties[ items.certainty ] );
		}
		if ( items.tested_at ) {
			row(
				list,
				strings.tested_at,
				platformDate( items.tested_at, locale, timezone )
			);
		}
		if ( items.certificate_number ) {
			row(
				list,
				strings.certificate_number,
				items.certificate_number,
				'is-mono'
			);
		}
	} );
};

const activeCredentials = ( entries, strings ) => {
	const declarations = new Set();
	const paid = new Set();
	for ( const entry of Array.isArray( entries ) ? entries : [] ) {
		if ( entry?.status !== 'active' || typeof entry.id !== 'string' ) {
			continue;
		}
		const id = entry.id.trim();
		if ( ! id ) {
			continue;
		}
		if ( entry.kind === 'declaration' ) {
			declarations.add( id );
		} else if ( entry.kind === 'cert' ) {
			paid.add(
				`${ strings.credential_cert ?? 'hypertyr CERT' } · ${ id }`
			);
		} else if ( entry.kind === 'mark' ) {
			paid.add(
				`${ strings.credential_mark ?? 'hypertyr MARK' } · ${ id }`
			);
		}
	}
	return { declarations, paid };
};

const originFacts = ( items, config, { declarations, paid } ) => {
	const { strings, states, locale, timezone } = config;
	const source = items.source_provenance;
	const c2paState = source?.state ?? items.c2pa;
	const rawGenerator = source?.active_generator ?? items.c2pa_generator;
	const generator =
		typeof rawGenerator === 'string' ? rawGenerator.trim() : '';
	const signer =
		typeof source?.signer === 'string' ? source.signer.trim() : '';
	const chainLength = Number( source?.chain_length ?? 0 );

	return facts( ( list ) => {
		if ( c2paState ) {
			const parts = [];
			if ( c2paState !== 'present' ) {
				parts.push( states?.[ c2paState ] ?? c2paState );
			}
			if ( generator ) {
				parts.push(
					chainLength > 1
						? `${ generator } (${ chainLength })`
						: generator
				);
			}
			const stateClass =
				c2paState === 'invalid' || c2paState === 'untrusted'
					? `is-${ c2paState }`
					: '';
			if ( parts.length ) {
				row( list, strings.c2pa, parts.join( ', ' ), stateClass );
			}
			if ( signer && signer !== generator ) {
				row( list, strings.c2pa_signer ?? 'C2PA signer', signer );
			}
		}
		if ( declarations.size ) {
			row( list, strings.hup, strings.credential_declaration );
		}
		if ( paid.size ) {
			row(
				list,
				strings.hypertyr_credential ?? 'hypertyr C2PA',
				[ ...paid ].join( '; ' ),
				'is-mono'
			);
		}
		if ( items.date ) {
			row(
				list,
				strings.date,
				platformDate( items.date, locale, timezone )
			);
		}
	} );
};

const drawer = ( key, title, metaText, children ) => {
	const content = children.filter( Boolean );
	if ( ! content.length ) {
		return null;
	}
	const details = element( 'details', 'hypertyr-drawer' );
	details.dataset.drawer = key;
	const summary = element( 'summary', 'hypertyr-drawer__summary' );
	summary.append( element( 'span', '', title ) );
	const meta = element( 'span', 'hypertyr-drawer__meta' );
	if ( metaText ) {
		meta.append( element( 'span', '', metaText ) );
	}
	meta.append( icon( 'chevron' ) );
	summary.append( meta );
	const body = element( 'div', 'hypertyr-drawer__body' );
	body.append( ...content );
	details.append( summary, body );
	return details;
};

const analysisDrawer = ( data, config ) => {
	const guidance = compassGuidance( data, config );
	const journey = fileJourney( data, config );
	const passport = passportBlock( data, config );
	const count = Array.isArray( data.items?.passport )
		? data.items.passport.length
		: 0;
	const meta =
		count > 0 && config.strings?.checks_count
			? config.strings.checks_count.replace( '%d', String( count ) )
			: '';
	return drawer(
		'analysis',
		config.strings?.analysis_drawer ?? 'Analysis & file journey',
		meta,
		[ guidance, journey, passport ]
	);
};

const detailsDrawer = ( data, config ) => {
	const checks = checkFacts( data, config );
	const items = data.items ?? {};
	const credentials = activeCredentials(
		items.issued_credentials,
		config.strings
	);
	const origin = originFacts( items, config, credentials );
	const technical = drawer(
		'technical',
		config.strings.technical_details,
		'',
		[ ...credentials.declarations ].map( ( id ) =>
			element( 'div', 'hypertyr-pop__declaration-id', id )
		)
	);
	const rows = items.qr;
	let mobileQr = null;
	if ( Array.isArray( rows ) && rows.length ) {
		mobileQr = element( 'div', 'hypertyr-pop__qr-mobile' );
		mobileQr.append(
			qrSvg( rows, config.strings?.qr ?? '' ),
			element(
				'p',
				'',
				config.strings?.qr_mobile_hint ??
					'Scan the QR code with another device to open the signed Certificate.'
			)
		);
	}
	const factCount =
		( checks ? checks.querySelectorAll( 'dt' ).length : 0 ) +
		( origin ? origin.querySelectorAll( 'dt' ).length : 0 );
	const meta =
		factCount > 0 && config.strings?.facts_count
			? config.strings.facts_count.replace( '%d', String( factCount ) )
			: '';
	return drawer(
		'details',
		config.strings?.details_drawer ?? 'Certificate & provenance details',
		meta,
		[ checks, origin, technical, mobileQr ]
	);
};

const action = ( className, name, text, href ) => {
	const anchor = element( 'a', `hypertyr-pop__action ${ className }` );
	anchor.href = href;
	anchor.append( icon( name ), element( 'span', '', text ) );
	return anchor;
};

const outward = ( anchor, config ) => {
	anchor.target = '_blank';
	anchor.rel = 'noopener';
	if ( config?.strings?.opens_new_tab ) {
		anchor.append(
			element(
				'span',
				'hypertyr-sr',
				` (${ config.strings.opens_new_tab })`
			)
		);
	}
	return anchor;
};

const blocked = ( text ) => {
	const sentence = element( 'p', 'hypertyr-pop__blocked' );
	sentence.append( icon( 'lock' ), element( 'span', '', text ) );
	return sentence;
};

const download = ( text, href, name ) => {
	const anchor = action( 'is-primary', 'download', text, href );
	anchor.setAttribute( 'download', name ?? '' );
	return anchor;
};

const missingBigReason = ( data, strings ) => {
	if ( data.download_restricted ) {
		return strings.download_restricted;
	}
	if (
		data.protection === 'credited' &&
		! data.credit?.company &&
		! data.downloads?.small
	) {
		return strings.credit_required;
	}
	return strings.big_unavailable;
};

const actions = ( data, config ) => {
	const { strings } = config;
	const items = data.items ?? {};
	const { big, small } = data.downloads ?? {};
	const names = data.download_names ?? {};
	const list = element( 'div', 'hypertyr-pop__actions' );
	if ( big ) {
		list.append( download( strings.download_big, big, names.big ) );
	} else if ( ! data.withdrawn && data.protection === 'blocked' ) {
		list.append( blocked( strings.blocked ) );
	} else if ( ! data.withdrawn ) {
		const reason = missingBigReason( data, strings );
		if ( reason ) {
			list.append( element( 'p', 'hypertyr-pop__unavailable', reason ) );
		}
	}
	if ( small && ! data.withdrawn && data.protection !== 'blocked' ) {
		list.append( download( strings.download_small, small, names.small ) );
	}
	if ( items.certificate ) {
		list.append(
			outward(
				action(
					'is-quiet',
					'certificate',
					strings.certificate,
					items.certificate
				),
				config
			)
		);
	}
	return list.childElementCount ? list : null;
};

const proof = ( data, config ) => {
	const rows = data.items?.qr;
	const block = element( 'div', 'hypertyr-pop__proof' );
	if ( Array.isArray( rows ) && rows.length ) {
		block.append( qrSvg( rows, config.strings.qr ) );
	}
	const list = actions( data, config );
	if ( list ) {
		block.append( list );
	}
	return block.childElementCount ? block : null;
};

const foot = ( config ) => {
	const { site } = config;
	if ( ! /^https:\/\//i.test( site ?? '' ) ) {
		return null;
	}
	const block = element( 'p', 'hypertyr-pop__foot' );
	const anchor = outward( element( 'a', 'hypertyr-pop__site' ), config );
	anchor.href = site;
	anchor.append( element( 'span', '', 'hypertyr' ), icon( 'external' ) );
	block.append( anchor );
	return block;
};

const toneOf = ( data ) => {
	if ( data.verified && data.verified_pill ) {
		return normalizeTier( data.verified_pill );
	}
	if ( data.checked && data.items?.result ) {
		return normalizeTier( data.items.result );
	}
	return data.checked ? ( KIND_TONE[ data.kind ] ?? 'label' ) : 'label';
};

// Because a checked Partly synthetic pill reads AI EDIT in Label words and its Result in Result words (owner ruling 2026-12-18).
const pillWords = ( data, config, verdict ) => {
	if ( data.checked && toneOf( data ) === 'leaning_synthetic' ) {
		const result =
			config.titles?.leaning_synthetic ??
			config.checked?.[ data.kind ] ??
			config.results?.leaning_synthetic?.toUpperCase();
		return namesResult( data )
			? result
			: ( config.titles?.ai_edit ?? result );
	}
	if ( ! namesResult( data ) ) {
		return config.titles[ VERIFIED_PILL_KIND[ verdict ] ?? data.kind ];
	}
	if ( verdict ) {
		return config.titles[ verdict ];
	}
	const result = config.results?.[ data.items?.result ];
	return result?.toUpperCase() ?? config.checked?.[ data.kind ];
};

const heading = ( data, config, titleId ) => {
	const verdict = data.verified ? data.verified_pill : null;
	const title = element(
		'h2',
		'hypertyr-pop__title',
		pillWords( data, config, verdict ) ?? data.kind
	);
	title.id = titleId;
	title.dataset.tone = verdict ?? 'label';
	return title;
};

const withdrawal = ( { at }, { strings, locale } ) =>
	element(
		'p',
		'hypertyr-pop__withdrawn',
		at
			? strings.withdrawn_on.replace(
					'%s',
					platformDate( at, locale, UTC )
				)
			: strings.withdrawn
	);

const byline = ( data, config ) => {
	const head = element( 'div', 'hypertyr-pop__head' );
	const mark = brandMark();
	if ( data.checked ) {
		const prefix = element(
			'span',
			'hypertyr-pop__by',
			config.strings?.checked_by ?? 'Checked by'
		);
		prefix.setAttribute( 'aria-hidden', 'true' );
		const brand = element( 'span', 'hypertyr-pop__brand', 'hypertyr' );
		brand.setAttribute( 'aria-hidden', 'true' );
		const product = element( 'span', 'hypertyr-pop__product', 'DETECT' );
		product.setAttribute( 'aria-hidden', 'true' );
		head.append( prefix, mark, brand, product );
		if ( data.attribution ) {
			head.append( element( 'span', 'hypertyr-sr', data.attribution ) );
		}
	} else {
		head.append(
			mark,
			element( 'span', 'hypertyr-pop__by', data.attribution )
		);
	}
	return head;
};

const buildHeader = ( titleNode, creditNode, closeBtn ) => {
	const header = element( 'div', 'hypertyr-pop__header' );
	const wrap = element( 'div', 'hypertyr-pop__heading' );
	wrap.append( titleNode );
	if ( creditNode ) {
		wrap.append( creditNode );
	}
	header.append( wrap );
	if ( closeBtn ) {
		header.append( closeBtn );
	}
	return header;
};

export const loadingCard = ( titleText, config, titleId, closeBtn ) => {
	const body = element( 'div', 'hypertyr-pop__body' );
	body.setAttribute( 'aria-busy', 'true' );
	const title = element(
		'h2',
		'hypertyr-pop__title',
		titleText || config.strings?.dialog || 'Image provenance'
	);
	title.id = titleId;
	const scroll = element( 'div', 'hypertyr-pop__scroll' );
	const skeleton = element( 'div', 'hypertyr-pop__loading' );
	skeleton.append(
		element(
			'span',
			'hypertyr-sr',
			config.strings?.loading ?? 'Loading provenance details…'
		),
		element( 'div', 'hypertyr-pop__skeleton is-block' ),
		element( 'div', 'hypertyr-pop__skeleton is-wide' ),
		element( 'div', 'hypertyr-pop__skeleton is-short' )
	);
	scroll.append( skeleton );
	body.append( buildHeader( title, null, closeBtn ), scroll );
	const footer = foot( config );
	if ( footer ) {
		body.append( footer );
	}
	return body;
};

export const errorCard = ( titleText, config, titleId, closeBtn, onRetry ) => {
	const body = element( 'div', 'hypertyr-pop__body' );
	const title = element(
		'h2',
		'hypertyr-pop__title',
		titleText || config.strings?.dialog || 'Image provenance'
	);
	title.id = titleId;
	const scroll = element( 'div', 'hypertyr-pop__scroll' );
	const box = element( 'div', 'hypertyr-pop__error' );
	box.setAttribute( 'role', 'alert' );
	box.append(
		element(
			'p',
			'',
			config.strings?.load_error ??
				'Provenance details could not be loaded.'
		)
	);
	const retry = element( 'button', 'hypertyr-pop__action is-primary' );
	retry.type = 'button';
	retry.append(
		icon( 'refresh' ),
		element( 'span', '', config.strings?.retry ?? 'Try again' )
	);
	retry.addEventListener( 'click', onRetry );
	box.append( retry );
	scroll.append( box );
	body.append( buildHeader( title, null, closeBtn ), scroll );
	const footer = foot( config );
	if ( footer ) {
		body.append( footer );
	}
	return body;
};

export default function card( data, config, titleId, closeBtn = null ) {
	const body = element( 'div', 'hypertyr-pop__body' );
	body.dataset.tone = toneOf( data );
	const header = buildHeader(
		heading( data, config, titleId ),
		credit( data.credit ),
		closeBtn
	);
	const scroll = element( 'div', 'hypertyr-pop__scroll' );
	const parts = [
		data.withdrawn && withdrawal( data.withdrawn, config ),
		compass( data, config ),
		byline( data, config ),
		proof( data, config ),
		analysisDrawer( data, config ),
		detailsDrawer( data, config ),
	];
	scroll.append( ...parts.filter( Boolean ) );
	body.append( header, scroll );
	const footer = foot( config );
	if ( footer ) {
		body.append( footer );
	}
	return body;
}
