/* SPDX-License-Identifier: GPL-2.0-or-later */
import {
	choose,
	MEDAL_MARGIN_SHARE,
	badgeForm,
	WCAG_TARGET_SIZE,
} from './chooser';
import { isTwinKey, stepKey, wordKey } from './twins';

const BADGE_WORD = 'badge';
const FILE_SIZE = /-(\d+)x\d+\.[a-z0-9]+$/i;

const chooserInput = ( hit ) => {
	try {
		const input = JSON.parse( hit.dataset.badgeChooser ?? 'null' );
		return input && typeof input === 'object' ? input : null;
	} catch {
		return null;
	}
};

export const askedDiameter = ( hit, { scale, window } ) => {
	const input = chooserInput( hit );
	if ( ! input ) {
		return Infinity;
	}
	const { diameter } = choose( {
		...input,
		windowWidth: window.width,
		windowHeight: window.height,
		scale,
		target: 'browser',
	} );
	return Number.isFinite( diameter ) ? diameter : Infinity;
};

// Because srcset with sizes=auto reports naturalWidth in CSS px, not file px.
const fileScale = ( step, view ) => {
	const size = FILE_SIZE.exec( step.file ?? '' );
	return size ? view.content / Number( size[ 1 ] ) : view.scale;
};

const fits = ( step, shownDiameter, { natural, scale, window } ) => {
	const margin = 2 * MEDAL_MARGIN_SHARE * shownDiameter;
	return (
		( step.width * natural.width * scale ) / 100 + margin <= window.width &&
		( step.height * natural.height * scale ) / 100 + margin <= window.height
	);
};

const bestOf = ( steps, better ) =>
	steps.reduce(
		( best, step ) =>
			best === null || better( step, best ) ? step : best,
		null
	);

const larger = ( step, best ) => step.shown > best.shown;
const smaller = ( step, best ) => step.shown < best.shown;
const closerTo = ( target ) => ( step, best ) =>
	Math.abs( step.shown - target ) < Math.abs( best.shown - target );

// Because a 24 px target beats a closer fit, the floor bounds the search.
const sizedStep = ( steps, fitting, asked ) => {
	const target = Math.max( WCAG_TARGET_SIZE, asked );
	const reaching = fitting.filter(
		( step ) => step.shown >= WCAG_TARGET_SIZE
	);
	return (
		bestOf( reaching, closerTo( target ) ) ??
		bestOf( fitting, larger ) ??
		bestOf( steps, smaller )
	);
};

const readable = ( step ) =>
	step.form !== BADGE_WORD || badgeForm( step.shown ) === BADGE_WORD;

// Because a word under its cap floor on screen reads worse than the mark alone.
const legible = ( picked, fitting, twins ) => {
	if ( readable( picked ) ) {
		return picked;
	}
	const twinOf = ( step ) =>
		twins.find( ( twin ) => twin.word === step.word );
	const above = fitting
		.filter( ( step ) => step.shown > picked.shown )
		.sort( ( a, b ) => a.shown - b.shown )
		.map( ( step ) => ( readable( step ) ? step : twinOf( step ) ) );
	return twinOf( picked ) ?? above.find( Boolean ) ?? picked;
};

export const pickStep = ( ladder, view, asked ) => {
	const steps = ladder.map( ( step, index ) => {
		const shown = step.diameter * fileScale( step, view );
		const key = stepKey( step.file );
		return {
			index,
			form: step.form,
			shown,
			word: wordKey( key ),
			twin: isTwinKey( key ),
			fits: fits( step, shown, view ),
		};
	} );
	const words = steps.filter( ( step ) => ! step.twin );
	const fitting = words.filter( ( step ) => step.fits );
	const twins = steps.filter( ( step ) => step.twin && step.fits );
	return legible( sizedStep( words, fitting, asked ), fitting, twins ).index;
};
