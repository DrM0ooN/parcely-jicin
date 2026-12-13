// The map itself: what is drawn, in which order and in which colours, and what the mouse does.
// MapLibre GL JS draws everything on the graphics card; this file only describes the picture.

import * as maplibregl from '/vendor/maplibre-gl/maplibre-gl.mjs';

import {createFader} from './fade.js';

// Name of the tile source, and of the two layers PHP puts into every tile (see TileBuilder).
const SOURCE = 'cadastre';
const PARCELS = 'parcels';
const UNITS = 'units';

// Below this zoom a parcel is a few pixels wide and outlines would only blacken the map.
const OUTLINES_FROM_ZOOM = 14;

// The two base layers. The street map is the default; the aerial photo is the choice of the user.
const DEFAULT_BASE = 'map';

// The orthophoto of the Czech Republic, a public tile service of CUZK in the same tile scheme as
// OpenStreetMap. Its address has the row before the column, and its tiles end at zoom 20.
const AERIAL_TILES = 'https://ags.cuzk.gov.cz/arcgis1/rest/services/ORTOFOTO_WM/MapServer/tile/{z}/{y}/{x}';
const AERIAL_MAX_ZOOM = 20;

// CUZK gives its open data under CC BY 4.0. Its conditions ask a viewing application to name the
// source as "ČÚZK, <year>", where the year says how current the data are, to link to the
// conditions and to say when the data were modified. What we modify is described in the README.
const CUZK_CONDITIONS = 'https://www.cuzk.gov.cz/Predpisy/Podminky-poskytovani-prostor-dat-a-sitovych-sluzeb/'
    + 'Podminky-poskytovani-prostorovych-dat-CUZK.aspx';
const CC_BY = 'https://creativecommons.org/licenses/by/4.0/legalcode.cs';

// The district overview shades whole cadastral units. Zooming in, it fades out between these two
// zooms while the parcels fade in; the wheel moves both at once. Half way through, the mouse
// stops pointing at units and starts pointing at parcels. The fade ends at the zoom where the
// opacity of the parcels starts to change anyway (see parcelFillOpacity).
const OVERVIEW_FADE_FROM_ZOOM = 10.5;
const OVERVIEW_FADE_TO_ZOOM = 12;
const OVERVIEW_LEADS_BELOW_ZOOM = (OVERVIEW_FADE_FROM_ZOOM + OVERVIEW_FADE_TO_ZOOM) / 2;
const OVERVIEW_OPACITY = 0.8;

// While the mouse is over a unit of the overview, the other units are covered by a white veil
// of this strength, so that they fade a little.
const OVERVIEW_VEIL = 0.3;

// How long the colours of the overview take to change into those of the other measure.
const MEASURE_CHANGE_MS = 600;

// Both flights of the map, to a unit of the overview and to a clicked parcel, move at this
// speed, so they feel the same. It is MapLibre's own measure (and its default, written out):
// roughly how many screenfuls the flight covers in a second. The flight has no fixed length:
// a short hop takes well under a second, a flight across the district and five zooms in
// takes about two.
const FLIGHT_SPEED = 1.2;

// A click on a parcel that is small on the screen flies in to it. The flight stops at this zoom
// at the latest, and it happens only when it would make the parcel at least this many times
// larger; then the parcel with its margin covers less than about a fifth of the free map
// (2.25 x 2.25 is about 5). Smaller steps are not worth the motion: at street level, where
// the limit of the zoom is one step away, clicking from parcel to parcel leaves the map alone.
const PARCEL_FLIGHT_MAX_ZOOM = 18;
const PARCEL_FLIGHT_MIN_GROWTH = 2.25;
const PARCEL_FLIGHT_MARGIN_PX = 40;

const SELECTED_COLOR = '#ffe600';

// While a parcel is selected, the fill of the parcels keeps this much of its usual opacity,
// so that the selected one stands out.
const PARCELS_BESIDE_SELECTED = 0.55;
const UNKNOWN_LAND_TYPE_COLOR = '#cccccc';

// How long a highlight takes to appear and to go away.
const HIGHLIGHT_FADE_MS = 150;

// "Feature state" is a note the page attaches to a parcel or a unit by its id. The layers below
// read it, so highlighting is one cheap call and no tile is loaded or parsed again.
// A parcel cut in two by a tile border has the same id in both tiles and lights up whole.
// "hover" is how strongly the thing under the mouse is lit, from 0 to 1 (see fade.js); "around"
// is the same for the unit that lies around the parcel under the mouse.
const hoverLevel = ['number', ['feature-state', 'hover'], 0];
const aroundLevel = ['number', ['feature-state', 'around'], 0];

/**
 * @param {HTMLElement} container
 * @param {object} meta the answer of GET /api/meta
 * @param {object[]} units the units of GET /api/units
 * @param {{measures: object[], measure: string, visible: boolean}} overview the measures as classify() returns
 *        them, the key of the one to start with, and whether the overview is switched on
 * @param {object} handlers
 * @param {(id: number) => void} handlers.onParcelClick
 * @param {() => void} handlers.onEmptyClick
 * @param {(zoom: number) => void} handlers.onZoom
 * @param {(unit: object|null, point: {x: number, y: number}|null) => void} handlers.onUnitHover
 * @param {(leads: boolean) => void} handlers.onOverviewLeads called when the overview takes the
 *        map over from the parcels, or hands it back
 */
export function createMap(container, meta, units, overview, handlers) {
    // What is shown right now. The functions further down turn it into paint properties.
    const view = {
        base: DEFAULT_BASE,
        overview: overview.visible,
        measure: overview.measure,
        selected: false,
        unitHovered: false,
    };
    const unitsByCode = new Map(units.map((unit) => [unit.code, unit]));

    const map = new maplibregl.Map({
        container,
        style: mapStyle(meta, units, overview.measures, view),
        // The first view shows everything that is imported ...
        bounds: meta.extent,
        fitBoundsOptions: {padding: 40},
        // ... unless the address already carries a position (#zoom/latitude/longitude).
        hash: true,
        minZoom: meta.tiles.minZoom,
        maxZoom: 20,
        // A cadastral map is read with north up; turning and tilting would only get in the way.
        dragRotate: false,
        pitchWithRotate: false,
        touchPitch: false,
    });

    map.touchZoomRotate.disableRotation();
    map.keyboard.disableRotation();
    map.addControl(new maplibregl.NavigationControl({showCompass: false}), 'top-left');
    map.addControl(new maplibregl.ScaleControl({unit: 'metric'}), 'bottom-right');

    let hoveredParcelId = null;
    let hoveredUnitCode = null;
    let overviewLeads = null;

    function setState(sourceLayer, id, state) {
        if (id !== null) {
            map.setFeatureState({source: SOURCE, sourceLayer, id}, state);
        }
    }

    // Three highlights, each on one thing at a time: the parcel under the mouse, the unit under
    // the mouse (in the overview), and the unit around the parcel under the mouse.
    const lightParcel = createFader(HIGHLIGHT_FADE_MS, (id, level) => setState(PARCELS, id, {hover: level}));
    const lightUnit = createFader(HIGHLIGHT_FADE_MS, (code, level) => setState(UNITS, code, {hover: level}));
    const lightUnitAround = createFader(HIGHLIGHT_FADE_MS, (code, level) => setState(UNITS, code, {around: level}));

    /**
     * What lies under a point of the screen: the id of the parcel and the code of the unit,
     * each null when there is none. One question to the map answers both.
     */
    function under(point) {
        const features = map.queryRenderedFeatures(point, {layers: ['parcel-fill', 'unit-area']});
        const idIn = (layer) => features.find((feature) => feature.layer.id === layer)?.id ?? null;

        return {parcel: idIn('parcel-fill'), unit: idIn('unit-area')};
    }

    /** @param {number|null} id the parcel under the mouse; @param {number|null} unitCode the unit it lies in */
    function hoverParcel(id, unitCode) {
        hoveredParcelId = id;
        lightParcel(id);
        lightUnitAround(id === null ? null : unitCode);
    }

    function hoverUnit(code, point) {
        if (code === null && hoveredUnitCode === null) {
            return;
        }

        hoveredUnitCode = code;
        lightUnit(code);

        if (view.unitHovered !== (code !== null)) {
            view.unitHovered = code !== null;
            repaint();
        }

        // The card follows the mouse, so the page hears about every move, not only about a new unit.
        handlers.onUnitHover(code === null ? null : unitsByCode.get(code) ?? null, code === null ? null : point);
    }

    /** While the overview leads, the mouse points at whole units; otherwise at parcels. */
    function leads() {
        return view.overview && map.getZoom() < OVERVIEW_LEADS_BELOW_ZOOM;
    }

    function pointAt(point) {
        const {parcel, unit} = under(point);

        if (leads()) {
            hoverParcel(null, null);
            hoverUnit(unit, point);
        } else {
            hoverUnit(null, null);
            hoverParcel(parcel, unit);
        }

        map.getCanvas().style.cursor = hoveredParcelId === null && hoveredUnitCode === null ? '' : 'pointer';
    }

    function pointAtNothing() {
        hoverParcel(null, null);
        hoverUnit(null, null);
        map.getCanvas().style.cursor = '';
    }

    /** Tells the page when the overview takes over or hands back; nothing when that did not change. */
    function announceWhoLeads() {
        if (leads() !== overviewLeads) {
            overviewLeads = leads();
            // Whatever the mouse pointed at belongs to the other picture now.
            pointAtNothing();
            handlers.onOverviewLeads(overviewLeads);
        }
    }

    /** Flies to a unit, at least as close as it takes for the overview to give way to its parcels. */
    function flyToUnit(unit) {
        const camera = map.cameraForBounds(unit.extent, {padding: 40});

        map.flyTo({
            center: camera.center,
            zoom: Math.max(camera.zoom, OVERVIEW_FADE_TO_ZOOM),
            speed: FLIGHT_SPEED,
        });
    }

    map.on('mousemove', (event) => pointAt(event.point));
    map.on('mouseout', pointAtNothing);

    map.on('click', (event) => {
        const underMouse = under(event.point);

        if (leads()) {
            const unit = unitsByCode.get(underMouse.unit);

            handlers.onEmptyClick();

            if (unit !== undefined && unit.extent !== null) {
                flyToUnit(unit);
            }

            return;
        }

        if (underMouse.parcel === null) {
            handlers.onEmptyClick();
        } else {
            handlers.onParcelClick(underMouse.parcel);
        }
    });

    // MapLibre takes the style over a moment after the map is created. Whatever is asked of the
    // layers before that waits for this promise; afterwards it runs at once.
    const styleLoaded = new Promise((resolve) => map.once('style.load', resolve));

    map.on('zoom', () => {
        handlers.onZoom(map.getZoom());
        announceWhoLeads();
    });
    handlers.onZoom(map.getZoom());
    announceWhoLeads();

    /** Makes the layers follow `view` after the base layer, the overview, the measure or the selection changed. */
    function repaint() {
        styleLoaded.then(() => {
            map.setLayoutProperty('osm', 'visibility', visibility(view.base === 'map'));
            map.setLayoutProperty('aerial', 'visibility', visibility(view.base === 'aerial'));
            map.setPaintProperty('parcel-fill', 'fill-opacity', parcelFillOpacity(view));
            map.setLayerZoomRange('parcel-fill', parcelsFromZoom(view), 24);
            map.setLayerZoomRange('parcel-hover-tint', parcelsFromZoom(view), 24);
            map.setPaintProperty('parcel-outline', 'line-color', parcelOutlineColor(view.base));
            map.setPaintProperty('parcel-hover', 'line-color', highlightColor(view.base));
            map.setPaintProperty('selected-fill', 'fill-opacity', selectedFillOpacity(view.base));
            map.setPaintProperty('selected-outline', 'line-color', selectedOutlineColor(view.base));
            map.setPaintProperty('unit-outline', 'line-color', unitOutlineColor(view.base));
            map.setPaintProperty('unit-emphasis', 'line-color', highlightColor(view.base));
            map.setPaintProperty('unit-area', 'fill-color', veilColor(view));

            for (const measure of overview.measures) {
                map.setLayoutProperty(overviewLayer(measure.key), 'visibility', visibility(view.overview));
                map.setPaintProperty(overviewLayer(measure.key), 'fill-opacity', overviewOpacity(view, measure.key));
            }

            announceWhoLeads();
        });
    }

    return {
        /**
         * Draws only the parcels that match. MapLibre applies the condition to the tiles it
         * already holds, so nothing is downloaded again.
         *
         * @param {{minArea: number, landTypes: string[]|null}} state landTypes null means "all of them"
         */
        setFilter(state) {
            const conditions = [];

            if (state.minArea > 0) {
                conditions.push(['>=', ['coalesce', ['get', 'area'], 0], state.minArea]);
            }

            if (state.landTypes !== null) {
                conditions.push(['in', ['get', 'landType'], ['literal', state.landTypes]]);
            }

            const filter = conditions.length === 0 ? null : ['all', ...conditions];

            styleLoaded.then(() => {
                for (const layer of ['parcel-fill', 'parcel-outline', 'parcel-hover-tint', 'parcel-hover']) {
                    map.setFilter(layer, filter);
                }
            });
        },

        /**
         * Switches the base layer and restyles the parcels to stay readable on it.
         *
         * @param {'map'|'aerial'} base
         */
        setBase(base) {
            view.base = base;
            repaint();
        },

        /**
         * Switches the district overview on or off. Off, the parcels are drawn at every zoom
         * and the mouse always points at parcels.
         *
         * @param {boolean} visible
         */
        setOverview(visible) {
            view.overview = visible;
            repaint();
        },

        /**
         * Shades the units by another measure. Each measure has a layer of its own, and the two
         * swap by changing their opacity, which MapLibre animates; a change of colour inside
         * one layer would jump.
         *
         * @param {string} key the key of one of the measures
         */
        setMeasure(key) {
            view.measure = key;
            repaint();
        },

        /**
         * Brings a parcel closer when it is small on the screen; otherwise leaves the view alone.
         * It only ever zooms in.
         *
         * @param {number[]} box the bounding box of the parcel, [minLon, minLat, maxLon, maxLat]
         * @param {number} coveredRightPx how much of the right side of the map the detail panel covers
         */
        flyToParcel(box, coveredRightPx) {
            const margin = PARCEL_FLIGHT_MARGIN_PX;
            const options = {
                padding: {top: margin, bottom: margin, left: margin, right: margin + coveredRightPx},
                maxZoom: PARCEL_FLIGHT_MAX_ZOOM,
            };
            // Where the view would end up. Every zoom level doubles the size of things on the screen.
            const camera = map.cameraForBounds(box, options);

            if (camera !== undefined && 2 ** (camera.zoom - map.getZoom()) >= PARCEL_FLIGHT_MIN_GROWTH) {
                map.fitBounds(box, {...options, speed: FLIGHT_SPEED});
            }
        },

        /**
         * Shows one parcel as the selected one and makes the other parcels paler; null selects
         * nothing and brings them back.
         *
         * The selected parcel is drawn from its exact shape, on layers of its own above the
         * rest. The fill of the other parcels then does not depend on any single parcel, which
         * is what lets MapLibre animate the change of its opacity.
         *
         * @param {object|null} geometry the GeoJSON geometry from GET /api/parcels/{id}
         */
        select(geometry) {
            view.selected = geometry !== null;
            styleLoaded.then(() => map.getSource('selected-parcel').setData(selectedParcel(geometry)));
            repaint();
        },
    };
}

/**
 * The picture, bottom layer first: the base (the OpenStreetMap street map or the aerial photo of
 * CUZK, one of them visible), parcels coloured by land type, parcel outlines, the highlight of
 * the parcel under the mouse, the selected parcel, the district overview (cadastral units shaded
 * by a measure), outlines of the units and their names.
 */
function mapStyle(meta, units, measures, view) {
    return {
        version: 8,
        sources: {
            osm: {
                type: 'raster',
                tiles: ['https://tile.openstreetmap.org/{z}/{x}/{y}.png'],
                tileSize: 256,
                maxzoom: 19,
                attribution:
                    '© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">'
                    + 'přispěvatelé OpenStreetMap</a>',
            },
            aerial: {
                type: 'raster',
                tiles: [AERIAL_TILES],
                tileSize: 256,
                maxzoom: AERIAL_MAX_ZOOM,
                // The photos come live from the service, so they are as current as today.
                attribution: cuzkSource('Letecké snímky', new Date().getFullYear(), ''),
            },
            [SOURCE]: {
                type: 'vector',
                // The data version in the address lets the browser keep a tile for good:
                // after a new import the address is different.
                tiles: [`${window.location.origin}/tiles/{z}/{x}/{y}.mvt?v=${meta.dataVersion}`],
                minzoom: meta.tiles.minZoom,
                // Deeper than this the map magnifies the last tiles instead of asking for more.
                maxzoom: meta.tiles.maxZoom,
                // No tile is requested outside the imported area.
                bounds: meta.extent,
                // The parcels are as current as the import: it takes the files CUZK offered that day.
                attribution: cuzkSource('Parcely', meta.importedAt.slice(0, 4), ', upraveno'),
            },
            'unit-names': {
                type: 'geojson',
                data: unitNames(units),
            },
            'selected-parcel': {
                type: 'geojson',
                data: selectedParcel(null),
            },
        },
        layers: [
            {id: 'osm', type: 'raster', source: 'osm', layout: {visibility: visibility(view.base === 'map')}},
            // A hidden layer downloads nothing: the photo is requested from CUZK only when it is switched on.
            {
                id: 'aerial',
                type: 'raster',
                source: 'aerial',
                layout: {visibility: visibility(view.base === 'aerial')},
            },
            {
                id: 'parcel-fill',
                type: 'fill',
                source: SOURCE,
                'source-layer': PARCELS,
                minzoom: parcelsFromZoom(view),
                paint: {
                    'fill-color': landTypeColor(meta.landTypes),
                    'fill-opacity': parcelFillOpacity(view),
                    'fill-opacity-transition': {duration: HIGHLIGHT_FADE_MS},
                },
            },
            {
                id: 'parcel-outline',
                type: 'line',
                source: SOURCE,
                'source-layer': PARCELS,
                minzoom: OUTLINES_FROM_ZOOM,
                paint: {
                    'line-color': parcelOutlineColor(view.base),
                    'line-width': ['interpolate', ['linear'], ['zoom'], OUTLINES_FROM_ZOOM, 0.3, 18, 1.2],
                },
            },
            // The parcel under the mouse: a light tint and, from the zoom where parcels have
            // outlines, a crisp outline. Both layers are drawn for every parcel and can be seen
            // only on the one whose "hover" is above 0. Each has the same zoom range and filter
            // as the layer above it, so MapLibre prepares the shapes of the parcels once for
            // both; an outline layer of its own for the lower zooms doubled the time the
            // tiles of zoom 12 and 13 took to get ready.
            {
                id: 'parcel-hover-tint',
                type: 'fill',
                source: SOURCE,
                'source-layer': PARCELS,
                minzoom: parcelsFromZoom(view),
                paint: {
                    'fill-color': '#ffffff',
                    'fill-opacity': ['*', 0.3, hoverLevel],
                },
            },
            {
                id: 'parcel-hover',
                type: 'line',
                source: SOURCE,
                'source-layer': PARCELS,
                minzoom: OUTLINES_FROM_ZOOM,
                paint: {
                    'line-color': highlightColor(view.base),
                    'line-width': 2.5,
                    'line-opacity': hoverLevel,
                },
            },
            // The selected parcel, from the shape the API returned for it; see select().
            {
                id: 'selected-fill',
                type: 'fill',
                source: 'selected-parcel',
                paint: {
                    'fill-color': SELECTED_COLOR,
                    'fill-opacity': selectedFillOpacity(view.base),
                },
            },
            {
                id: 'selected-outline',
                type: 'line',
                source: 'selected-parcel',
                layout: {'line-join': 'round'},
                paint: {
                    'line-color': selectedOutlineColor(view.base),
                    'line-width': ['interpolate', ['linear'], ['zoom'], OUTLINES_FROM_ZOOM, 2.5, 18, 4],
                },
            },
            // One layer per measure, of which one is opaque at a time; see setMeasure().
            ...measures.map((measure) => ({
                id: overviewLayer(measure.key),
                type: 'fill',
                source: SOURCE,
                'source-layer': UNITS,
                maxzoom: OVERVIEW_FADE_TO_ZOOM,
                layout: {visibility: visibility(view.overview)},
                paint: {
                    'fill-color': unitColor(measure),
                    'fill-opacity': overviewOpacity(view, measure.key),
                    'fill-opacity-transition': {duration: MEASURE_CHANGE_MS},
                },
            })),
            {
                id: 'unit-outline',
                type: 'line',
                source: SOURCE,
                'source-layer': UNITS,
                paint: {
                    'line-color': unitOutlineColor(view.base),
                    'line-width': ['interpolate', ['linear'], ['zoom'], 9, 1, 14, 2.5],
                },
            },
            // The whole area of every unit. The mouse is tested against this layer to learn
            // which unit it is over, at every zoom. It is also the veil of the overview: its
            // colour is white, invisible until a unit is hovered (a value of the whole layer,
            // which MapLibre animates), and the hovered unit is left out of it through its
            // own "hover", so it keeps its full colour while the others fade.
            {
                id: 'unit-area',
                type: 'fill',
                source: SOURCE,
                'source-layer': UNITS,
                paint: {
                    'fill-color': veilColor(view),
                    'fill-color-transition': {duration: HIGHLIGHT_FADE_MS},
                    'fill-opacity': ['-', 1, hoverLevel],
                },
            },
            // A strong boundary around the unit under the mouse, or around the parcel under the mouse.
            {
                id: 'unit-emphasis',
                type: 'line',
                source: SOURCE,
                'source-layer': UNITS,
                paint: {
                    'line-color': highlightColor(view.base),
                    'line-width': ['interpolate', ['linear'], ['zoom'], 9, 3, 14, 4],
                    'line-opacity': ['max', hoverLevel, aroundLevel],
                },
            },
            {
                id: 'unit-name',
                type: 'symbol',
                source: 'unit-names',
                // Zoomed in this far the screen is inside one unit; the panel names it.
                maxzoom: 15,
                layout: {
                    'text-field': ['get', 'name'],
                    // The style has no "glyphs" address, so MapLibre draws the letters with
                    // a font of the computer and downloads nothing.
                    'text-font': ['sans-serif'],
                    'text-size': ['interpolate', ['linear'], ['zoom'], 9, 10, 11, 12, 13, 17],
                    // With the whole district on the screen there is no room for 240 names.
                    // MapLibre leaves out a name that would come too close to one already
                    // placed; these two lines make it place the largest units first and
                    // keep more room around every name while zoomed out.
                    'symbol-sort-key': ['-', ['get', 'area']],
                    'text-padding': ['interpolate', ['linear'], ['zoom'], 9, 14, 12, 4, 13, 2],
                },
                paint: {
                    'text-color': '#2a1245',
                    'text-halo-color': '#ffffff',
                    'text-halo-width': 2,
                },
            },
        ],
    };
}

function visibility(visible) {
    return visible ? 'visible' : 'none';
}

/**
 * How strongly the parcels cover the base layer.
 *
 * On the street map they are dense when zoomed out, so the colours read as a land-use map, and
 * lighter when zoomed in, so streets and houses show through. On the aerial photo they are much
 * lighter throughout: there the photo is the point and the colour only a tint.
 *
 * With the district overview on, the parcels start invisible and reach their usual opacity
 * over the zooms in which the overview fades out. MapLibre allows the zoom only as the input
 * of the outermost "interpolate", so the fade is one more stop of the same expression.
 *
 * While a parcel is selected, all of them are paler. The expression depends on the zoom alone,
 * not on any one parcel, so MapLibre can animate a change of it.
 */
function parcelFillOpacity(view) {
    const paler = view.selected ? PARCELS_BESIDE_SELECTED : 1;
    const [far, near] = view.base === 'aerial' ? [0.35, 0.15] : [0.7, 0.5];

    return [
        'interpolate', ['linear'], ['zoom'],
        ...(view.overview ? [OVERVIEW_FADE_FROM_ZOOM, 0] : []),
        12, far * paler,
        17, near * paler,
    ];
}

/** The selected parcel is yellow; on the photo lighter, so that what stands on it can still be seen. */
function selectedFillOpacity(base) {
    const [far, near] = base === 'aerial' ? [0.6, 0.45] : [0.9, 0.75];

    return ['interpolate', ['linear'], ['zoom'], 12, far, 17, near];
}

function selectedOutlineColor(base) {
    return base === 'aerial' ? SELECTED_COLOR : '#000000';
}

/** Under the overview the parcels are not drawn at all: an invisible parcel still costs time. */
function parcelsFromZoom(view) {
    return view.overview ? OVERVIEW_FADE_FROM_ZOOM : 0;
}

function overviewLayer(measureKey) {
    return `overview-${measureKey}`;
}

/** Full up to the zoom where the fade starts, gone where it ends; the layer of the other measure is transparent. */
function overviewOpacity(view, measureKey) {
    const opacity = view.measure === measureKey ? OVERVIEW_OPACITY : 0;

    return ['interpolate', ['linear'], ['zoom'], OVERVIEW_FADE_FROM_ZOOM, opacity, OVERVIEW_FADE_TO_ZOOM, 0];
}

/** The veil over the units of the overview: white while one of them is hovered, otherwise not there. */
function veilColor(view) {
    return `rgba(255, 255, 255, ${view.unitHovered ? OVERVIEW_VEIL : 0})`;
}

/** "Take the code of the unit and look up the colour of the class it belongs to." */
function unitColor(measure) {
    const classes = measure.classes.filter((unitClass) => unitClass.unitCodes.length > 0);

    return [
        'match',
        ['get', 'code'],
        ...classes.flatMap((unitClass) => [unitClass.unitCodes, unitClass.color]),
        'rgba(0, 0, 0, 0)',
    ];
}

/** Dark lines get lost on a photo of fields and roofs, so there the outlines are light. */
function parcelOutlineColor(base) {
    return base === 'aerial' ? 'rgba(255, 255, 255, 0.85)' : 'rgba(40, 40, 40, 0.6)';
}

/** The line in the corner of the map that names CUZK as the source, in the form its conditions ask for. */
function cuzkSource(what, year, note) {
    const link = (address, text) => `<a href="${address}" target="_blank" rel="noopener">${text}</a>`;

    return `${what}: ${link(CUZK_CONDITIONS, `ČÚZK, ${year}`)} (${link(CC_BY, 'CC BY 4.0')}${note})`;
}

/** The outline of whatever the mouse is over: dark on the street map, white on the photo. */
function highlightColor(base) {
    return base === 'aerial' ? '#ffffff' : '#111111';
}

function unitOutlineColor(base) {
    return base === 'aerial' ? '#ffffff' : '#3b1f5e';
}

/** "Take the land type of the parcel and look its colour up in the legend." */
function landTypeColor(landTypes) {
    return [
        'match',
        ['to-string', ['get', 'landType']],
        ...landTypes.flatMap((landType) => [landType.code, landType.color]),
        UNKNOWN_LAND_TYPE_COLOR,
    ];
}

/** What the source of the selected parcel holds: one shape, or nothing. */
function selectedParcel(geometry) {
    return {
        type: 'FeatureCollection',
        features: geometry === null ? [] : [{type: 'Feature', geometry, properties: {}}],
    };
}

/** One point per cadastral unit, where its name is written. */
function unitNames(units) {
    return {
        type: 'FeatureCollection',
        features: units
            .filter((unit) => unit.labelPoint !== null)
            .map((unit) => ({
                type: 'Feature',
                geometry: {type: 'Point', coordinates: unit.labelPoint},
                properties: {name: unit.name, area: unit.statistics?.areaM2 ?? 0},
            })),
    };
}
