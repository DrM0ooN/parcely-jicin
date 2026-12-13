// The filter: a minimum area and a choice of land types. The map hides what does not match
// straight away, from the tiles it already has.

import {formatAreaShort} from './format.js';

// The stops of the slider, in square metres: 0 means "no minimum", the last one is 10 ha.
const AREA_STOPS = [0, 500, 1000, 2500, 5000, 10000, 20000, 50000, 100000];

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

    function refresh() {
        const current = state();
        const active = current.minArea > 0 || current.landTypes !== null;

        sliderValue.textContent = current.minArea === 0 ? 'bez omezení' : formatAreaShort(current.minArea);
        badge.hidden = !active;
        reset.disabled = !active;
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

    refresh();
    root.hidden = false;

    return {root, state};
}
