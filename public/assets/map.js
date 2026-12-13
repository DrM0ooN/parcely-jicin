// The map itself: what is drawn, in which order and in which colours, and what the mouse does.
// MapLibre GL JS draws everything on the graphics card; this file only describes the picture.

import * as maplibregl from '/vendor/maplibre-gl/maplibre-gl.mjs';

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

const SELECTED_COLOR = '#ffe600';
const UNKNOWN_LAND_TYPE_COLOR = '#cccccc';

// "Feature state" is a note the page attaches to a parcel by its id. The layers below read
// it, so highlighting a parcel is one cheap call and no tile is loaded or parsed again.
// A parcel cut in two by a tile border has the same id in both tiles and lights up whole.
const isHovered = ['boolean', ['feature-state', 'hover'], false];
const isSelected = ['boolean', ['feature-state', 'selected'], false];

/**
 * @param {HTMLElement} container
 * @param {object} meta the answer of GET /api/meta
 * @param {object[]} units the units of GET /api/units
 * @param {{onParcelClick: (id: number) => void, onEmptyClick: () => void, onZoom: (zoom: number) => void}} handlers
 */
export function createMap(container, meta, units, handlers) {
    const map = new maplibregl.Map({
        container,
        style: mapStyle(meta, units),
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

    let hoveredId = null;
    let selectedId = null;

    function setParcelState(id, state) {
        if (id !== null) {
            map.setFeatureState({source: SOURCE, sourceLayer: PARCELS, id}, state);
        }
    }

    /** The id of the parcel under a point of the screen, or null. */
    function parcelAt(point) {
        const [parcel] = map.queryRenderedFeatures(point, {layers: ['parcel-fill']});

        return parcel === undefined ? null : parcel.id;
    }

    function hover(id) {
        if (id !== hoveredId) {
            setParcelState(hoveredId, {hover: false});
            setParcelState(id, {hover: true});
            hoveredId = id;
            map.getCanvas().style.cursor = id === null ? '' : 'pointer';
        }
    }

    map.on('mousemove', (event) => hover(parcelAt(event.point)));
    map.on('mouseout', () => hover(null));

    map.on('click', (event) => {
        const id = parcelAt(event.point);

        if (id === null) {
            handlers.onEmptyClick();
        } else {
            handlers.onParcelClick(id);
        }
    });

    // MapLibre takes the style over a moment after the map is created. Whatever is asked of the
    // layers before that waits for this promise; afterwards it runs at once.
    const styleLoaded = new Promise((resolve) => map.once('style.load', resolve));

    map.on('zoom', () => handlers.onZoom(map.getZoom()));
    handlers.onZoom(map.getZoom());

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
                map.setFilter('parcel-fill', filter);
                map.setFilter('parcel-outline', filter);
            });
        },

        /**
         * Switches the base layer and restyles the parcels to stay readable on it.
         *
         * @param {'map'|'aerial'} base
         */
        setBase(base) {
            styleLoaded.then(() => {
                map.setLayoutProperty('osm', 'visibility', visibility(base === 'map'));
                map.setLayoutProperty('aerial', 'visibility', visibility(base === 'aerial'));
                map.setPaintProperty('parcel-fill', 'fill-opacity', parcelFillOpacity(base));
                map.setPaintProperty('parcel-outline', 'line-color', parcelOutlineColor(base));
                map.setPaintProperty('unit-outline', 'line-color', unitOutlineColor(base));
            });
        },

        /** Marks one parcel as the selected one; null selects nothing. */
        select(id) {
            setParcelState(selectedId, {selected: false});
            setParcelState(id, {selected: true});
            selectedId = id;
        },
    };
}

/**
 * The picture, bottom layer first: the base (the OpenStreetMap street map or the aerial photo of
 * CUZK, one of them visible), parcels coloured by land type, parcel outlines, outlines of the
 * cadastral units and their names.
 */
function mapStyle(meta, units) {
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
                attribution:
                    'Letecké snímky © <a href="https://www.cuzk.gov.cz/" target="_blank" rel="noopener">ČÚZK</a>',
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
                attribution:
                    'Parcely © <a href="https://www.cuzk.gov.cz/" target="_blank" rel="noopener">ČÚZK</a>',
            },
            'unit-names': {
                type: 'geojson',
                data: unitNames(units),
            },
        },
        layers: [
            {id: 'osm', type: 'raster', source: 'osm', layout: {visibility: visibility(DEFAULT_BASE === 'map')}},
            // A hidden layer downloads nothing: the photo is requested from CUZK only when it is switched on.
            {
                id: 'aerial',
                type: 'raster',
                source: 'aerial',
                layout: {visibility: visibility(DEFAULT_BASE === 'aerial')},
            },
            {
                id: 'parcel-fill',
                type: 'fill',
                source: SOURCE,
                'source-layer': PARCELS,
                paint: {
                    'fill-color': ['case', isSelected, SELECTED_COLOR, landTypeColor(meta.landTypes)],
                    'fill-opacity': parcelFillOpacity(DEFAULT_BASE),
                },
            },
            {
                id: 'parcel-outline',
                type: 'line',
                source: SOURCE,
                'source-layer': PARCELS,
                minzoom: OUTLINES_FROM_ZOOM,
                paint: {
                    'line-color': parcelOutlineColor(DEFAULT_BASE),
                    'line-width': [
                        'interpolate', ['linear'], ['zoom'],
                        OUTLINES_FROM_ZOOM, ['case', isSelected, 2.5, 0.3],
                        18, ['case', isSelected, 4, 1.2],
                    ],
                },
            },
            {
                id: 'unit-outline',
                type: 'line',
                source: SOURCE,
                'source-layer': UNITS,
                paint: {
                    'line-color': unitOutlineColor(DEFAULT_BASE),
                    'line-width': ['interpolate', ['linear'], ['zoom'], 9, 1, 14, 2.5],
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
 */
function parcelFillOpacity(base) {
    const [far, near, farMarked, nearMarked] = base === 'aerial' ? [0.35, 0.15, 0.6, 0.45] : [0.7, 0.5, 0.9, 0.75];

    return [
        'interpolate', ['linear'], ['zoom'],
        12, ['case', isSelected, farMarked, isHovered, farMarked, far],
        17, ['case', isSelected, nearMarked, isHovered, nearMarked, near],
    ];
}

/** Dark lines get lost on a photo of fields and roofs, so there the outlines are light. */
function parcelOutlineColor(base) {
    return base === 'aerial'
        ? ['case', isSelected, SELECTED_COLOR, 'rgba(255, 255, 255, 0.85)']
        : ['case', isSelected, '#000000', 'rgba(40, 40, 40, 0.6)'];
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
