// Entry point of the page: asks the backend what there is to show, then puts the map,
// the legend and the parcel panel together.

import {getJson} from './api.js';
import {createFilter} from './filter.js';
import {formatDate, formatNumber} from './format.js';
import {renderLegend, renderMeasures, showLegendFace, showZoomHint} from './legend.js';
import {createMap} from './map.js';
import {MEASURES, classify, hasStatistics} from './overview.js';
import {createPanel} from './panel.js';
import {createUnitCard} from './unit-card.js';

// Whether the page opens with the district overview switched on, and shaded by which measure.
const OVERVIEW_ON_AT_START = true;
const MEASURE_AT_START = MEASURES[0].key;

const messageBox = document.getElementById('message');
const legend = document.getElementById('legend');

start();

async function start() {
    let meta;
    let units;

    try {
        [meta, {units}] = await Promise.all([getJson('/api/meta'), getJson('/api/units')]);
    } catch (error) {
        showMessage('Backend neodpovídá', [`Nepodařilo se načíst data z PHP (${error.message}). Běží server?`], true);

        return;
    }

    if (meta.parcelCount === 0) {
        showMessage('Zatím tu nejsou žádná data', [
            'Naimportujte parcely příkazem ', code('php bin/console import'),
            ', připravte dlaždice příkazem ', code('php bin/console tiles:build'),
            ' a načtěte stránku znovu.',
        ]);

        return;
    }

    document.getElementById('summary').textContent =
        `Katastrálních území: ${formatNumber(meta.unitCount)} · Parcel: ${formatNumber(meta.parcelCount)}`
        + ` · Import: ${formatDate(meta.importedAt)}`;

    renderLegend(legend, meta.landTypes);

    // The request for the parcel the user clicked last. A click on another parcel cancels it,
    // so a slow answer can never overwrite the panel of a newer click.
    let pending = null;

    const panel = createPanel(document.getElementById('panel'), () => selectParcel(null));
    const unitCard = createUnitCard(document.getElementById('unit-card'));

    // The overview needs the statistics of the units. A database imported before they existed
    // has none until `php bin/console stats:build` is run; the map then works without the overview.
    const overviewAvailable = hasStatistics(units);
    const measures = MEASURES.map((measure) => classify(units, measure));
    let map;

    try {
        map = createMap(
            document.getElementById('map'),
            meta,
            units,
            {measures, measure: MEASURE_AT_START, visible: overviewAvailable && OVERVIEW_ON_AT_START},
            {
                onParcelClick: selectParcel,
                onEmptyClick: () => selectParcel(null),
                // Tiles are made for whole zoom levels; 13.9 still shows the tiles of zoom 13.
                onZoom: (zoom) => showZoomHint(legend, Math.floor(zoom) < meta.tiles.allParcelsFromZoom),
                onUnitHover: (unit, point) => (unit === null ? unitCard.hide() : unitCard.show(unit, point)),
                onOverviewLeads: (leads) => {
                    showLegendFace(legend, leads);
                    // The filter hides parcels, and under the overview there are none to see.
                    document.getElementById('filter-hint').hidden = !leads;
                },
            },
        );
    } catch (error) {
        // MapLibre needs WebGL 2; without it there is nothing to draw with.
        showMessage('Mapu se nepodařilo spustit', [`Prohlížeč hlásí: ${error.message}`], true);

        return;
    }

    // The filter may come with the address of the page; the map hides what does not match from the start.
    const filter = createFilter(document.getElementById('filter'), meta.landTypes, (state) => map.setFilter(state));
    map.setFilter(filter.state());

    const base = document.getElementById('base');
    base.addEventListener('change', (event) => map.setBase(event.target.value));
    base.hidden = false;

    if (overviewAvailable) {
        const overviewSwitch = document.getElementById('overview-switch');
        overviewSwitch.checked = OVERVIEW_ON_AT_START;
        overviewSwitch.addEventListener('change', () => map.setOverview(overviewSwitch.checked));
        renderMeasures(legend, measures, MEASURE_AT_START, (key) => map.setMeasure(key));
        document.getElementById('overview').hidden = false;
    }

    foldWhenCovered(filter.root, legend);
    foldWhenCovered(legend, filter.root);

    messageBox.hidden = true;

    /** @param {number|null} id null closes the panel */
    async function selectParcel(id) {
        pending?.abort();
        pending = null;

        if (id === null) {
            map.select(null);
            panel.close();

            return;
        }

        const request = new AbortController();
        pending = request;
        panel.showLoading();

        try {
            const parcel = await getJson(`/api/parcels/${id}`, request.signal);

            panel.showParcel(parcel);
            map.select(parcel.geometry);
            map.flyToParcel(parcel.boundingBox, panel.coveredWidth());
        } catch (error) {
            if (!request.signal.aborted) {
                map.select(null);
                panel.showError();
            }
        }
    }
}

/**
 * The filter and the legend share the left edge of the map. On a low window they overlap when
 * both are open, so opening one of them folds the other.
 *
 * @param {HTMLDetailsElement} opened
 * @param {HTMLDetailsElement} other
 */
function foldWhenCovered(opened, other) {
    opened.addEventListener('toggle', () => {
        const a = opened.getBoundingClientRect();
        const b = other.getBoundingClientRect();

        if (opened.open && other.open && a.bottom > b.top && b.bottom > a.top && a.right > b.left && b.right > a.left) {
            other.open = false;
        }
    });
}

/**
 * @param {string} title
 * @param {(string|Node)[]} text
 * @param {boolean} [isError]
 */
function showMessage(title, text, isError = false) {
    const heading = document.createElement('h2');
    heading.textContent = title;

    const paragraph = document.createElement('p');
    paragraph.append(...text);

    messageBox.replaceChildren(heading, paragraph);
    messageBox.classList.toggle('message--error', isError);
    messageBox.hidden = false;
}

function code(text) {
    const node = document.createElement('code');
    node.textContent = text;

    return node;
}
