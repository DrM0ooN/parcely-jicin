// Czech formatting of numbers and dates. The browser knows the rules (a space between
// thousands, "6. února 2026"), so there is nothing to write by hand. A number and its unit
// are joined by a non-breaking space, so a line never ends between them.

const numberFormat = new Intl.NumberFormat('cs-CZ');
const dateFormat = new Intl.DateTimeFormat('cs-CZ', {dateStyle: 'long'});

/** @param {number} value */
export function formatNumber(value) {
    return numberFormat.format(value);
}

/** @param {number|null} squareMetres */
export function formatArea(squareMetres) {
    return squareMetres === null ? 'neuvedena' : `${numberFormat.format(squareMetres)}\u00a0m²`;
}

/**
 * A round area in the unit people use for it: "2 500 m²", but "2 ha".
 *
 * @param {number} squareMetres
 */
export function formatAreaShort(squareMetres) {
    return squareMetres < 10000 ? formatArea(squareMetres) : `${numberFormat.format(squareMetres / 10000)}\u00a0ha`;
}

/** @param {string|null} isoTime for example "2026-02-06T11:06:38Z" */
export function formatDate(isoTime) {
    return isoTime === null ? 'neuvedeno' : dateFormat.format(new Date(isoTime));
}
