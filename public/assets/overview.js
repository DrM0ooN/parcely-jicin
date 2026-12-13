// The district overview: the figures a cadastral unit can be shaded by, and how the values of
// all units are sorted into a few classes of colour. Nothing here touches the page or the map;
// the legend and the map layers are both built from what classify() returns.

import {formatArea, formatPercent} from './format.js';

// Units are sorted into this many classes, each holding about the same number of units
// (quantiles). With equal steps of the value instead, a few unusual units would take whole
// classes for themselves and the rest of the district would share one colour.
const CLASS_COUNT = 5;

// A unit the measure says nothing about, for example the median of arable parcels where there are none.
const MISSING_COLOR = '#c4c4c4';

/**
 * The measures. Each has a ramp of one colour from light (little) to dark (much); the two
 * ramps differ in colour, so that it is obvious at a glance which measure is on.
 *
 * `step` is what the borders between classes are rounded to, so that the legend reads
 * "33 až 48 %" and not "32,74 až 48,49 %".
 */
export const MEASURES = [
    {
        key: 'arableShare',
        label: 'Podíl orné půdy',
        colors: ['#f3a35c', '#e67d2a', '#c65a13', '#9a420b', '#6b2d07'],
        step: 1,
        // The API gives a part of the whole with four decimals; here it is percent with two.
        value: (statistics) => (statistics.arableShare === null ? null : Math.round(statistics.arableShare * 10000) / 100),
        format: (percent) => formatPercent(percent),
        missingLabel: 'bez výměry',
    },
    {
        key: 'arableMedian',
        label: 'Typická velikost parcely orné půdy',
        colors: ['#84b9f3', '#519ced', '#257de0', '#1b64be', '#0e3d7e'],
        step: 100,
        value: (statistics) => statistics.arableMedianM2,
        format: formatArea,
        missingLabel: 'bez orné půdy',
    },
];

/** True when at least one unit has statistics, so there is something to shade by. */
export function hasStatistics(units) {
    return units.some((unit) => unit.statistics !== null);
}

/**
 * Sorts the units into classes by one measure.
 *
 * @param {object[]} units the units of GET /api/units
 * @param {object} measure one of MEASURES
 *
 * @returns {{key: string, label: string, classes: {color: string, label: string, unitCodes: number[]}[]}}
 *          the classes from the lowest values to the highest; a last class for units without
 *          a value is added only when there are such units
 */
export function classify(units, measure) {
    const valued = [];
    const missing = [];

    for (const unit of units) {
        const value = unit.statistics === null ? null : measure.value(unit.statistics);

        if (value === null) {
            missing.push(unit.code);
        } else {
            valued.push({code: unit.code, value});
        }
    }

    const borders = classBorders(valued.map((unit) => unit.value), measure.step);
    const classes = borders.concat(Infinity).map((upper, index) => ({
        color: colorOfClass(measure.colors, index, borders.length + 1),
        label: classLabel(borders[index - 1], upper, measure.format),
        unitCodes: [],
    }));

    for (const {code, value} of valued) {
        // A value on a border belongs to the class above it: "33 až 48 %" starts at 33.
        classes[borders.filter((border) => value >= border).length].unitCodes.push(code);
    }

    if (missing.length > 0) {
        classes.push({color: MISSING_COLOR, label: measure.missingLabel, unitCodes: missing});
    }

    return {key: measure.key, label: measure.label, classes};
}

/**
 * The values where one class ends and the next begins: the value a fifth of the way through
 * the sorted list, two fifths, and so on, rounded to the step of the measure.
 *
 * Few units, or many with the same value, can give the same border twice; it is kept once,
 * and there are then fewer classes.
 */
function classBorders(values, step) {
    const sorted = [...values].sort((a, b) => a - b);
    const borders = new Set();

    for (let part = 1; part < CLASS_COUNT && sorted.length > 0; part++) {
        const border = Math.round(sorted[Math.floor((part * sorted.length) / CLASS_COUNT)] / step) * step;

        // Rounding can push a border below the smallest value or above the largest one;
        // the class beyond it would then be empty.
        if (border > sorted[0] && border <= sorted[sorted.length - 1]) {
            borders.add(border);
        }
    }

    return [...borders].sort((a, b) => a - b);
}

/** Fewer classes than colours still use the whole ramp, from its lightest colour to its darkest. */
function colorOfClass(colors, index, classCount) {
    const last = colors.length - 1;

    return colors[classCount === 1 ? Math.floor(last / 2) : Math.round((index * last) / (classCount - 1))];
}

function classLabel(lower, upper, format) {
    if (lower === undefined) {
        return upper === Infinity ? 'všechna území' : `méně než ${format(upper)}`;
    }

    return upper === Infinity ? `${format(lower)} a více` : `${format(lower)} až ${format(upper)}`;
}
