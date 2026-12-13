// The box with the details of the clicked parcel. It has three faces: loading, the parcel,
// and an error. All text goes in through textContent, never as HTML.

import {formatArea, formatDate} from './format.js';

/**
 * @param {HTMLElement} panel
 * @param {() => void} onClose called when the user closes the panel
 */
export function createPanel(panel, onClose) {
    const body = panel.querySelector('#panel-body');

    panel.querySelector('#panel-close').addEventListener('click', onClose);
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !panel.hidden) {
            onClose();
        }
    });

    function show(...content) {
        body.replaceChildren(...content);
        panel.hidden = false;
    }

    return {
        showLoading() {
            show(element('p', 'panel__subtitle', 'Načítám údaje o parcele…'));
        },

        /** @param {object} parcel the answer of GET /api/parcels/{id} */
        showParcel(parcel) {
            const facts = element('dl', 'panel__facts');

            for (const [name, value] of [
                ['Katastrální území', `${parcel.cadastralUnit.name} (${parcel.cadastralUnit.code})`],
                ['Obec', parcel.municipality.name],
                ['Výměra', formatArea(parcel.areaM2)],
                ['Druh pozemku', parcel.landType?.label ?? 'neuveden'],
                ['Způsob využití', parcel.landUse?.label ?? 'neuveden'],
                ['Budova na parcele', parcel.hasBuilding ? 'ano' : 'ne'],
                ['Poslední změna', formatDate(parcel.changedAt)],
            ]) {
                facts.append(element('dt', '', name), element('dd', '', value));
            }

            const link = element('a', 'panel__link', 'Otevřít v Nahlížení do KN');
            link.href = parcel.cadastreUrl;
            link.target = '_blank';
            link.rel = 'noopener';

            show(
                element('h2', 'panel__title', `Parcela ${parcel.label}`),
                element('p', 'panel__subtitle', `k. ú. ${parcel.cadastralUnit.name}`),
                facts,
                link,
                element(
                    'p',
                    'panel__note',
                    'Vlastníka a list vlastnictví otevřená data neobsahují; jsou k nalezení v Nahlížení do KN.',
                ),
            );
        },

        showError() {
            show(element('p', 'panel__error', 'Údaje o parcele se nepodařilo načíst. Zkuste na ni kliknout znovu.'));
        },

        close() {
            panel.hidden = true;
        },

        /**
         * How many pixels of the right side of the map the open panel covers, so that the map can
         * keep a parcel out from under it. On a narrow window the panel covers most of the map;
         * there is no free side to move the parcel to, and the answer is 0.
         */
        coveredWidth() {
            const stage = panel.offsetParent;
            const covered = stage.clientWidth - panel.offsetLeft;

            return covered < stage.clientWidth / 2 ? covered : 0;
        },
    };
}

function element(tag, className, text) {
    const node = document.createElement(tag);
    node.className = className;
    node.textContent = text;

    return node;
}
