// The filter: a minimum area and a choice of land types. The map hides what does not match
// straight away, from the tiles it already has. How many parcels of the whole district match
// is a question for PHP, asked only once the user stops moving the controls.

import {getJson} from './api.js';
import {formatAreaShort, formatHectares, formatNumber, plural} from './format.js';

// The stops of the slider, in square metres: 0 means "no minimum", the last one is 10 ha.
const AREA_STOPS = [0, 500, 1000, 2500, 5000, 10000, 20000, 50000, 100000];

// The server answers one request at a time, and a tile may be waiting behind a count.
const COUNT_DELAY_MS = 250;

/**
 * @typedef {{minArea: number, landTypes: string[]|null}} FilterState landTypes null means "all of them"
 */

/**
 * @param {HTMLElement} root the <details> element of the filter
 * @param {{code: string, label: string, color: string}[]} landTypes
 * @param {(state: FilterState) => void} onChange called whenever the user changes the filter
 * @returns {{root: HTMLElement, state: () => FilterState}}
 */
export function createFilter(root, landTypes, onChange) {
    const slider = root.querySelector('#filter-area');
    const sliderValue = root.querySelector('#filter-area-value');
    const count = root.querySelector('#filter-count');
    const badge = root.querySelector('#filter-badge');
    const reset = root.querySelector('#filter-reset');
    const allCodes = landTypes.map((landType) => landType.code);

    slider.max = String(AREA_STOPS.length - 1);

    const checkboxes = landTypes.map((landType) => {
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.value = landType.code;
        checkbox.checked = true;

        const swatch = document.createElement('span');
        swatch.className = 'legend__swatch';
        swatch.style.backgroundColor = landType.color;

        const label = document.createElement('label');
        label.append(checkbox, swatch, landType.label);
        root.querySelector('#filter-types').append(label);

        return checkbox;
    });

    /** @returns {FilterState} */
    function state() {
        const checked = checkboxes.filter((checkbox) => checkbox.checked).map((checkbox) => checkbox.value);

        return {
            minArea: AREA_STOPS[Number(slider.value)],
            landTypes: checked.length === allCodes.length ? null : checked,
        };
    }

    // What the counter shows now, and the request and the timer of the count that is on its way.
    let countedFor = null;
    let pending = null;
    let timer = null;

    function refresh() {
        const current = state();
        const active = current.minArea > 0 || current.landTypes !== null;

        sliderValue.textContent = current.minArea === 0 ? 'bez omezení' : formatAreaShort(current.minArea);
        badge.hidden = !active;
        reset.disabled = !active;
        scheduleCount(current);
    }

    /** Asks PHP for the count, but only while the panel is open and only when the question is new. */
    function scheduleCount(current) {
        const question = apiQuery(current);

        if (!root.open || question === countedFor) {
            return;
        }

        clearTimeout(timer);
        pending?.abort();
        count.classList.add('filter__count--stale');

        timer = setTimeout(async () => {
            const request = new AbortController();
            pending = request;

            try {
                const summary = await getJson(`/api/parcels/summary${question}`, request.signal);
                count.textContent = countText(summary);
                countedFor = question;
            } catch (error) {
                if (request.signal.aborted) {
                    return;
                }

                count.textContent = 'Počet parcel se nepodařilo zjistit.';
                countedFor = null;
            }

            count.classList.remove('filter__count--stale');
        }, COUNT_DELAY_MS);
    }

    function changed() {
        const current = state();

        refresh();
        onChange(current);
    }

    function checkAll(checked) {
        for (const checkbox of checkboxes) {
            checkbox.checked = checked;
        }
    }

    // "input" fires on every step while the slider is being dragged, "change" only at the end.
    slider.addEventListener('input', changed);
    root.querySelector('#filter-types').addEventListener('change', changed);
    root.querySelector('#filter-all').addEventListener('click', () => {
        checkAll(true);
        changed();
    });
    root.querySelector('#filter-none').addEventListener('click', () => {
        checkAll(false);
        changed();
    });
    reset.addEventListener('click', () => {
        slider.value = '0';
        checkAll(true);
        changed();
    });
    root.addEventListener('toggle', refresh);

    refresh();
    root.hidden = false;

    return {root, state};
}

/** "?minArea=5000&landTypes=ArableGround,Forest" */
function apiQuery(state) {
    const query = new URLSearchParams();

    if (state.minArea > 0) {
        query.set('minArea', String(state.minArea));
    }

    if (state.landTypes !== null) {
        query.set('landTypes', state.landTypes.join(','));
    }

    // Commas are allowed in a query as they are; unescaped they keep the address readable.
    const text = query.toString().replaceAll('%2C', ',');

    return text === '' ? '' : `?${text}`;
}

/** @param {{parcelCount: number, areaM2: number}} summary */
function countText(summary) {
    const number = formatNumber(summary.parcelCount);
    const total = formatHectares(summary.areaM2);

    return plural(
        summary.parcelCount,
        `Odpovídá ${number} parcela, celkem ${total}`,
        `Odpovídají ${number} parcely, celkem ${total}`,
        `Odpovídá ${number} parcel, celkem ${total}`,
    );
}
