// Czech formatting of numbers and dates. The browser knows the rules (a space between
// thousands, "6. února 2026"), so there is nothing to write by hand. A number and its unit
// are joined by a non-breaking space, so a line never ends between them.

const numberFormat = new Intl.NumberFormat('cs-CZ');
const oneDecimalFormat = new Intl.NumberFormat('cs-CZ', {maximumFractionDigits: 1});
const wholeNumberFormat = new Intl.NumberFormat('cs-CZ', {maximumFractionDigits: 0});
const pluralRules = new Intl.PluralRules('cs-CZ');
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

/**
 * Square metres as hectares: one decimal place for small totals, none from 100 ha up.
 *
 * @param {number} squareMetres
 */
export function formatHectares(squareMetres) {
    const hectares = squareMetres / 10000;

    return `${(hectares < 100 ? oneDecimalFormat : wholeNumberFormat).format(hectares)}\u00a0ha`;
}

/**
 * @param {number} percent already in percent: 39.07, not 0.3907
 * @param {number} [decimals]
 */
export function formatPercent(percent, decimals = 0) {
    const options = {minimumFractionDigits: decimals, maximumFractionDigits: decimals};

    return `${percent.toLocaleString('cs-CZ', options)} %`;
}

/**
 * Picks the form of a Czech noun that goes with a number: 1 parcela, 3 parcely, 5 parcel.
 *
 * @param {number} count
 * @param {string} one
 * @param {string} few
 * @param {string} many
 */
export function plural(count, one, few, many) {
    const form = pluralRules.select(count);

    return form === 'one' ? one : form === 'few' ? few : many;
}

/** @param {string|null} isoTime for example "2026-02-06T11:06:38Z" */
export function formatDate(isoTime) {
    return isoTime === null ? 'neuvedeno' : dateFormat.format(new Date(isoTime));
}
