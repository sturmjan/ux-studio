/**
 * České zobrazení data a času. Server vrací surové řetězce "2026-10-19 08:09:01"
 * (nebo UNIX timestamp); tady se přepíšou na "19. 10. 2026 08:09:01".
 *
 * Řetězce se přepisují textově, bez posunu časové zóny - uživatel vidí
 * stejný čas, jaký server uložil, jen v českém tvaru.
 */
const ISO = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?(.*)$/;

export function fmtDate( value: string | number | null | undefined ): string {
	if ( value === null || value === undefined || value === '' ) {
		return '';
	}
	if ( typeof value === 'number' ) {
		return new Date( value * 1000 ).toLocaleString( 'cs-CZ' );
	}
	const m = ISO.exec( value );
	if ( ! m ) {
		return value;
	}
	const date = `${ Number( m[ 3 ] ) }. ${ Number( m[ 2 ] ) }. ${ m[ 1 ] }`;
	if ( m[ 4 ] === undefined ) {
		return date;
	}
	const time = `${ m[ 4 ] }:${ m[ 5 ] }${ m[ 6 ] !== undefined ? ':' + m[ 6 ] : '' }`;
	return `${ date } ${ time }${ m[ 7 ] }`;
}
