// Czech formatting of numbers and dates. The browser knows the rules (a space between
// thousands, "6. února 2026"), so there is nothing to write by hand.

const numberFormat = new Intl.NumberFormat('cs-CZ');
const dateFormat = new Intl.DateTimeFormat('cs-CZ', {dateStyle: 'long'});

/** @param {number} value */
export function formatNumber(value) {
    return numberFormat.format(value);
}

/** @param {number|null} squareMetres */
export function formatArea(squareMetres) {
    return squareMetres === null ? 'neuvedena' : `${numberFormat.format(squareMetres)} m²`;
}

/** @param {string|null} isoTime for example "2026-02-06T11:06:38Z" */
export function formatDate(isoTime) {
    return isoTime === null ? 'neuvedeno' : dateFormat.format(new Date(isoTime));
}
