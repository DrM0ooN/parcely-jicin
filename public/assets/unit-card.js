// The small card that follows the mouse over the district overview and says what the shading
// of the unit under it stands for. All text goes in through textContent, never as HTML.

import {formatArea, formatNumber, formatPercent} from './format.js';

// How far from the tip of the mouse pointer the card is drawn.
const OFFSET_PX = 14;

/**
 * @param {HTMLElement} card
 */
export function createUnitCard(card) {
    let shownCode = null;

    return {
        /**
         * @param {object} unit one unit of GET /api/units
         * @param {{x: number, y: number}} point where the mouse is, measured from the corner of the map
         */
        show(unit, point) {
            // The text changes only with the unit; a move inside one unit only moves the card.
            if (unit.code !== shownCode) {
                card.replaceChildren(element('strong', 'card__title', unit.name), facts(unit));
                shownCode = unit.code;
                card.hidden = false;
            }

            // Right of the pointer and below it, unless the card would leave the map there.
            const stage = card.offsetParent;
            const fitsRight = point.x + OFFSET_PX + card.offsetWidth <= stage.clientWidth;
            const fitsBelow = point.y + OFFSET_PX + card.offsetHeight <= stage.clientHeight;

            card.style.left = `${fitsRight ? point.x + OFFSET_PX : point.x - OFFSET_PX - card.offsetWidth}px`;
            card.style.top = `${fitsBelow ? point.y + OFFSET_PX : point.y - OFFSET_PX - card.offsetHeight}px`;
        },

        hide() {
            card.hidden = true;
            shownCode = null;
        },
    };
}

function facts(unit) {
    const statistics = unit.statistics;
    const list = element('dl', 'card__facts');

    for (const [name, value] of [
        ['Parcel', formatNumber(unit.parcelCount)],
        [
            'Orná půda',
            statistics === null || statistics.arableShare === null
                ? 'neuvedeno'
                : `${formatPercent(statistics.arableShare * 100, 1)} výměry`,
        ],
        [
            'Typická parcela orné půdy',
            statistics === null || statistics.arableMedianM2 === null ? 'žádná' : formatArea(statistics.arableMedianM2),
        ],
    ]) {
        list.append(element('dt', '', name), element('dd', '', value));
    }

    return list;
}

function element(tag, className, text) {
    const node = document.createElement(tag);
    node.className = className;
    node.textContent = text;

    return node;
}
