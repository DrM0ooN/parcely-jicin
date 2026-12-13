// The legend: one coloured square per land type. Names and colours come from /api/meta,
// the same list the map layer is coloured by.

/**
 * @param {HTMLElement} legend the <details> element of the legend
 * @param {{code: string, label: string, color: string}[]} landTypes
 */
export function renderLegend(legend, landTypes) {
    const list = legend.querySelector('#legend-list');

    for (const landType of landTypes) {
        const swatch = document.createElement('span');
        swatch.className = 'legend__swatch';
        swatch.style.backgroundColor = landType.color;

        const item = document.createElement('li');
        item.append(swatch, landType.label);
        list.append(item);
    }

    legend.hidden = false;
}

/**
 * Shows or hides the sentence saying that small parcels are left out at this zoom.
 *
 * @param {HTMLElement} legend
 * @param {boolean} visible
 */
export function showZoomHint(legend, visible) {
    legend.querySelector('#zoom-hint').hidden = !visible;
}
