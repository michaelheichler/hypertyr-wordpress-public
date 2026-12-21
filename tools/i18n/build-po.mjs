// Exists so that German stays one reviewable JSON map.
import { readFileSync, writeFileSync } from 'node:fs';

const [ potPath, mapPath, poPath ] = process.argv.slice( 2 );
const translations = JSON.parse( readFileSync( mapPath, 'utf8' ) );
const unquote = ( line ) => JSON.parse( line.replace( /^msgid(_plural)? /, '' ) );
const quote = ( text ) => JSON.stringify( text );
const missing = [];
const template = readFileSync( potPath, 'utf8' );
const version = template.match( /^"Project-Id-Version: .*? (\d+\.\d+\.\d+)\\n"$/m )?.[ 1 ];
if ( ! version ) {
	throw new Error( 'The translation template must declare a plugin version.' );
}

const header = [
	'msgid ""',
	'msgstr ""',
	`"Project-Id-Version: hypertyr ${ version }\\n"`,
	'"Language: de_DE\\n"',
	'"MIME-Version: 1.0\\n"',
	'"Content-Type: text/plain; charset=UTF-8\\n"',
	'"Content-Transfer-Encoding: 8bit\\n"',
	'"Plural-Forms: nplurals=2; plural=(n != 1);\\n"',
	'"X-Domain: hypertyr\\n"',
	'',
];

const entries = template.split( /\n\n/ ).slice( 1 ).map( ( block ) => {
	const lines = block.trim().split( '\n' );
	const comments = lines.filter( ( line ) => line.startsWith( '#' ) );
	const msgid = unquote( lines.find( ( line ) => line.startsWith( 'msgid ' ) ) );
	const pluralLine = lines.find( ( line ) => line.startsWith( 'msgid_plural ' ) );
	const translation = translations[ msgid ];
	if ( translation === undefined ) {
		missing.push( msgid );
	}
	const out = [ ...comments, `msgid ${ quote( msgid ) }` ];
	if ( pluralLine ) {
		const [ one, many ] = Array.isArray( translation ) ? translation : [ msgid, unquote( pluralLine ) ];
		out.push( pluralLine, `msgstr[0] ${ quote( one ) }`, `msgstr[1] ${ quote( many ) }` );
	} else {
		out.push( `msgstr ${ quote( translation ?? '' ) }` );
	}
	return out.join( '\n' );
} );

writeFileSync( poPath, header.join( '\n' ) + entries.join( '\n\n' ) + '\n' );
if ( missing.length ) {
	console.error( `Missing ${ missing.length } translations:\n${ missing.join( '\n' ) }` );
	process.exit( 1 );
}
