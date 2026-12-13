// The legend in the corner of the map. It has two faces: the colours of the land types, for
// the parcels, and the classes of the chosen measure, for the district overview. The map
// says which of the two pictures is on the screen. Names, colours and classes come from the
// same lists the map layers are coloured by.

/**
 * @param {HTMLElement} legend the <details> element of the legend
 * @param {{code: string, label: string, color: string}[]} landTypes
 */
export function renderLegend(legend, landTypes) {
    legend.querySelector('#legend-list').replaceChildren(
        ...landTypes.map((landType) => legendRow(landType.color, landType.label)),
    );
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

/**
 * Builds the face of the legend that belongs to the district overview: a choice between the
 * measures and the classes of the chosen one.
 *
 * @param {HTMLElement} legend
 * @param {object[]} measures the measures as classify() returns them
 * @param {string} chosenKey the key of the measure to start with
 * @param {(key: string) => void} onChange called when the user picks another measure
 */
export function renderMeasures(legend, measures, chosenKey, onChange) {
    const choice = legend.querySelector('#legend-measures');
    const list = legend.querySelector('#legend-classes');

    function showClasses(key) {
        const measure = measures.find((candidate) => candidate.key === key);

        list.replaceChildren(...measure.classes.map((unitClass) => legendRow(unitClass.color, unitClass.label)));
    }

    choice.replaceChildren(...measures.map((measure) => {
        const input = document.createElement('input');
        input.type = 'radio';
        input.name = 'measure';
        input.value = measure.key;
        input.checked = measure.key === chosenKey;

        const label = document.createElement('label');
        label.append(input, measure.label);

        return label;
    }));

    choice.addEventListener('change', (event) => {
        showClasses(event.target.value);
        onChange(event.target.value);
    });

    showClasses(chosenKey);
}

/**
 * Turns the legend to the face that matches the picture on the map.
 *
 * @param {HTMLElement} legend
 * @param {boolean} overview true for the measures of the district overview, false for the land types
 */
export function showLegendFace(legend, overview) {
    legend.querySelector('#legend-title').textContent = overview ? 'Přehled okresu' : 'Druhy pozemků';
    legend.querySelector('#legend-overview').hidden = !overview;
    legend.querySelector('#legend-parcels').hidden = overview;
}

function legendRow(color, text) {
    const swatch = document.createElement('span');
    swatch.className = 'legend__swatch';
    swatch.style.backgroundColor = color;

    const item = document.createElement('li');
    item.append(swatch, text);

    return item;
}
