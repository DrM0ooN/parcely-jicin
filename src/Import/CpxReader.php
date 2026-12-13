<?php

declare(strict_types=1);

namespace ParcelMap\Import;

use DOMElement;
use Generator;
use ParcelMap\Domain\CadastralUnitOutline;
use ParcelMap\Domain\Parcel;
use XMLReader;

/**
 * Reads a CUZK "CPX" file (cadastral parcels, national extension; GML 3.2) of one cadastral unit.
 *
 * The files are big - 239 MB for the town of Jicin - and parcels are only
 * about a tenth of the features in them; the rest are boundary lines, map
 * lettering, buildings and so on. The reader therefore never loads the file:
 * XMLReader walks through it as a stream, every feature we do not need is
 * skipped as a whole without looking inside, and only a wanted feature is
 * expanded into a small DOM tree, which is convenient to pick values from.
 *
 * Structure of a file:
 *
 *   base:SpatialDataSet                                   depth 0
 *     base:member                                         depth 1, one per feature
 *       cp-ext:CadastralParcel | cp-ext:CadastralZoning | cp-ext:CadastralBoundary | ...   depth 2
 */
final class CpxReader
{
    private const NS_CP_EXT = 'http://services.cuzk.cz/xsd/inspire/cp-ext/4.0';
    private const NS_CP = 'http://inspire.ec.europa.eu/schemas/cp/4.0';
    private const NS_GML = 'http://www.opengis.net/gml/3.2';
    private const NS_XLINK = 'http://www.w3.org/1999/xlink';
    private const NS_XSI = 'http://www.w3.org/2001/XMLSchema-instance';

    private const ROOT_ELEMENT = 'SpatialDataSet';
    private const FEATURE_DEPTH = 2;

    /**
     * @param string $xmlUri a path or stream URI of the XML, e.g. "zip://C:\data\659541.zip#659541.xml"
     *
     * @return Generator<int, Parcel|CadastralUnitOutline> the parcels of the unit and its outline, in file order
     *
     * @throws CpxFormatException when the file cannot be read as a CPX file
     */
    public function read(string $xmlUri): Generator
    {
        // libxml reports problems as PHP warnings by default. Collecting them instead lets us turn
        // them into one exception that names the file. The previous setting is restored at the end.
        $previousSetting = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $reader = new XMLReader();

        try {
            // LIBXML_NONET: never fetch anything the document refers to (schemas, entities) from the network.
            // open() and expand() raise a plain PHP warning on failure even when libxml errors are collected,
            // hence the @; the failure itself is handled right below by throwing.
            if (!@$reader->open($xmlUri, null, LIBXML_NONET)) {
                throw new CpxFormatException(sprintf('Cannot open %s.', $xmlUri));
            }

            $rootSeen = false;
            $hasNode = $reader->read();

            while ($hasNode) {
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    $hasNode = $reader->read();

                    continue;
                }

                if (!$rootSeen) {
                    $rootSeen = true;

                    if ($reader->localName !== self::ROOT_ELEMENT) {
                        throw new CpxFormatException(sprintf(
                            '%s is not a CPX file: the root element is <%s>, expected <%s>.',
                            $xmlUri,
                            $reader->name,
                            self::ROOT_ELEMENT,
                        ));
                    }
                }

                if ($reader->depth !== self::FEATURE_DEPTH) {
                    $hasNode = $reader->read();

                    continue;
                }

                if ($reader->namespaceURI === self::NS_CP_EXT && $reader->localName === 'CadastralParcel') {
                    yield $this->parseFeature($reader, $xmlUri, $this->parcel(...));
                } elseif ($reader->namespaceURI === self::NS_CP_EXT && $reader->localName === 'CadastralZoning') {
                    yield $this->parseFeature($reader, $xmlUri, $this->outline(...));
                }

                // next() jumps over the whole subtree of the current element. For the features we do not
                // need this is what makes a 239 MB file fast: their content is never turned into nodes.
                $hasNode = $reader->next();
            }

            // read() and next() also return false when the XML is broken, not only at the end of the file.
            $this->assertNoXmlError($xmlUri);

            if (!$rootSeen) {
                throw new CpxFormatException(sprintf('%s is empty.', $xmlUri));
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previousSetting);
        }
    }

    /**
     * Expands the feature the reader stands on and hands it to $parse.
     *
     * @template T of Parcel|CadastralUnitOutline
     *
     * @param callable(DOMElement): T $parse
     *
     * @return T
     */
    private function parseFeature(XMLReader $reader, string $xmlUri, callable $parse): Parcel|CadastralUnitOutline
    {
        $element = @$reader->expand();

        if (!$element instanceof DOMElement) {
            // Usually the file ends in the middle of this feature; libxml knows the details.
            $this->assertNoXmlError($xmlUri);

            throw new CpxFormatException(sprintf('%s: cannot read a <%s> feature.', $xmlUri, $reader->name));
        }

        try {
            return $parse($element);
        } catch (CpxFormatException $e) {
            throw new CpxFormatException(sprintf(
                '%s, feature %s: %s',
                $xmlUri,
                $element->getAttributeNS(self::NS_GML, 'id'),
                $e->getMessage(),
            ), previous: $e);
        }
    }

    private function assertNoXmlError(string $xmlUri): void
    {
        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                throw new CpxFormatException(sprintf(
                    '%s is not valid XML: %s (line %d).',
                    $xmlUri,
                    trim($error->message),
                    $error->line,
                ));
            }
        }
    }

    private function parcel(DOMElement $feature): Parcel
    {
        $municipality = $this->requireChild($feature, self::NS_CP, 'administrativeUnit');
        $zoning = $this->requireChild($feature, self::NS_CP, 'zoning');
        $polygon = $this->requireChild($this->requireChild($feature, self::NS_CP, 'geometry'), self::NS_GML, 'Polygon');

        $area = $this->text($feature, self::NS_CP, 'areaValue');
        $building = $this->child($feature, self::NS_CP_EXT, 'building');
        $referencePoint = $this->child($feature, self::NS_CP, 'referencePoint');

        return new Parcel(
            id: $this->number('/^CPX\.(\d+)$/', $feature->getAttributeNS(self::NS_GML, 'id'), 'gml:id'),
            cadastralUnitCode: $this->number('/\bCZ\.(\d+)$/', $zoning->getAttributeNS(self::NS_XLINK, 'href'), 'cp:zoning'),
            municipalityCode: $this->number(
                '/\bAU\.(\d+)$/',
                $municipality->getAttributeNS(self::NS_XLINK, 'href'),
                'cp:administrativeUnit',
            ),
            municipalityName: $municipality->getAttributeNS(self::NS_XLINK, 'title'),
            label: $this->text($feature, self::NS_CP, 'label')
                ?? throw new CpxFormatException('cp:label is missing.'),
            areaM2: is_numeric($area) ? (int) round((float) $area) : null,
            landType: $this->codeListKey($this->child($feature, self::NS_CP_EXT, 'landType')),
            landUse: $this->codeListKey($this->child($feature, self::NS_CP_EXT, 'landUse')),
            buildingId: $building === null
                ? null
                : $this->number('/^BU\.(\d+)$/', $building->getAttributeNS(self::NS_XLINK, 'title'), 'cp-ext:building'),
            changedAt: $this->text($feature, self::NS_CP, 'beginLifespanVersion'),
            referencePoint: $referencePoint === null ? null : $this->point($referencePoint),
            rings: $this->polygonRings($polygon),
        );
    }

    private function outline(DOMElement $feature): CadastralUnitOutline
    {
        $code = $this->text($feature, self::NS_CP, 'nationalCadastalZoningReference'); // sic: the typo is in the schema
        $multiSurface = $this->requireChild(
            $this->requireChild($feature, self::NS_CP, 'geometry'),
            self::NS_GML,
            'MultiSurface',
        );

        $polygons = [];

        foreach ($this->children($multiSurface, self::NS_GML, 'surfaceMember') as $member) {
            $polygons[] = $this->polygonRings($this->requireChild($member, self::NS_GML, 'Polygon'));
        }

        if ($polygons === []) {
            throw new CpxFormatException('The outline has no polygon.');
        }

        return new CadastralUnitOutline(
            code: $this->number('/^(\d+)$/', $code ?? '', 'cp:nationalCadastalZoningReference'),
            name: $this->text($feature, self::NS_CP, 'label') ?? '',
            polygons: $polygons,
        );
    }

    /**
     * @return list<list<array{float, float}>> the outer boundary first, then the holes
     */
    private function polygonRings(DOMElement $polygon): array
    {
        $rings = [$this->ring($this->requireChild($polygon, self::NS_GML, 'exterior'))];

        foreach ($this->children($polygon, self::NS_GML, 'interior') as $interior) {
            $rings[] = $this->ring($interior);
        }

        return $rings;
    }

    /**
     * @param DOMElement $boundary a gml:exterior or gml:interior element
     *
     * @return list<array{float, float}>
     */
    private function ring(DOMElement $boundary): array
    {
        $linearRing = $this->requireChild($boundary, self::NS_GML, 'LinearRing');
        $points = $this->positions($this->requireChild($linearRing, self::NS_GML, 'posList')->textContent);

        // The smallest closed ring is a triangle, whose first point is repeated at the end.
        if (count($points) < 4) {
            throw new CpxFormatException(sprintf('A ring has only %d points.', count($points)));
        }

        return $points;
    }

    /**
     * @param DOMElement $container an element that holds a gml:Point, such as cp:referencePoint
     *
     * @return array{float, float}
     */
    private function point(DOMElement $container): array
    {
        $point = $this->requireChild($container, self::NS_GML, 'Point');
        $positions = $this->positions($this->requireChild($point, self::NS_GML, 'pos')->textContent);

        if (count($positions) !== 1) {
            throw new CpxFormatException('A point must have exactly one position.');
        }

        return $positions[0];
    }

    /**
     * Turns "lat lon lat lon ..." into [[lon, lat], ...].
     *
     * The EPSG:4258 files list latitude first. GeoJSON, MapLibre and the rest
     * of this application use [longitude, latitude], so the swap happens here,
     * once, at the point where the data enters.
     *
     * @return list<array{float, float}>
     */
    private function positions(string $text): array
    {
        $numbers = preg_split('/\s+/', trim($text));

        if ($numbers === false || count($numbers) % 2 !== 0) {
            throw new CpxFormatException('A coordinate list does not consist of latitude/longitude pairs.');
        }

        $points = [];

        for ($i = 0, $count = count($numbers); $i < $count; $i += 2) {
            if (!is_numeric($numbers[$i]) || !is_numeric($numbers[$i + 1])) {
                throw new CpxFormatException(sprintf('"%s %s" is not a coordinate.', $numbers[$i], $numbers[$i + 1]));
            }

            $points[] = [(float) $numbers[$i + 1], (float) $numbers[$i]];
        }

        return $points;
    }

    /**
     * Land type and land use point into a code list, e.g. ".../LandTypeValue/BuiltUpArea".
     * The last path segment is the key; our Czech labels in resources/ are keyed by it.
     */
    private function codeListKey(?DOMElement $element): ?string
    {
        if ($element === null || $element->getAttributeNS(self::NS_XSI, 'nil') === 'true') {
            return null;
        }

        $key = basename($element->getAttributeNS(self::NS_XLINK, 'href'));

        return $key === '' ? null : $key;
    }

    /**
     * Extracts the number captured by $pattern, e.g. 572659 from "...&Id=AU.572659".
     */
    private function number(string $pattern, string $value, string $source): int
    {
        if (preg_match($pattern, $value, $matches) !== 1) {
            throw new CpxFormatException(sprintf('Unexpected value "%s" in %s.', $value, $source));
        }

        return (int) $matches[1];
    }

    /**
     * Text of a direct child element; null when the element is missing or empty.
     */
    private function text(DOMElement $parent, string $namespace, string $name): ?string
    {
        $text = trim($this->child($parent, $namespace, $name)?->textContent ?? '');

        return $text === '' ? null : $text;
    }

    private function requireChild(DOMElement $parent, string $namespace, string $name): DOMElement
    {
        return $this->child($parent, $namespace, $name)
            ?? throw new CpxFormatException(sprintf('<%s> has no <%s> element.', $parent->nodeName, $name));
    }

    private function child(DOMElement $parent, string $namespace, string $name): ?DOMElement
    {
        return $this->children($parent, $namespace, $name)[0] ?? null;
    }

    /**
     * Direct children only, on purpose. A parcel also contains coordinate
     * lists that are not its shape (cp-ext:arrowPosition holds the leader
     * lines of map labels), so searching all descendants for gml:posList
     * would pick up wrong geometry. Walking down one named level at a time
     * cannot.
     *
     * @return list<DOMElement>
     */
    private function children(DOMElement $parent, string $namespace, string $name): array
    {
        $children = [];

        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && $node->localName === $name && $node->namespaceURI === $namespace) {
                $children[] = $node;
            }
        }

        return $children;
    }
}
