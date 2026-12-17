// Builds resources/map/world.json: country outlines projected once with
// Equal Earth into a 1000x500 box, so the admin page draws SVG paths and
// ships no map library. Map data: Natural Earth 1:110m (public domain), via
// world-atlas (ISC).
//
//   npm i --no-save world-atlas@2.0.2 topojson-client@3.1.0 d3-geo@3.1.1 i18n-iso-countries@7.11.0
//   node tools/build-world-map.mjs
import fs from 'fs';
import { feature } from 'topojson-client';
import { geoEqualEarth, geoPath, geoCentroid } from 'd3-geo';
import iso from 'i18n-iso-countries';

const topo = JSON.parse(fs.readFileSync(new URL('../node_modules/world-atlas/countries-110m.json', import.meta.url)));
const world = feature(topo, topo.objects.countries);
world.features = world.features.filter((f) => f.properties.name !== 'Antarctica');

const projection = geoEqualEarth().fitExtent([[6, 6], [994, 494]], world);
const path = geoPath(projection).digits(1);
const extra = { Kosovo: 'XK', 'N. Cyprus': 'CY', Somaliland: 'SO' };

// The centroid of a country's largest piece, so France's dot sits in France, not the Atlantic.
const centre = (f) => {
  if (f.geometry.type !== 'MultiPolygon') return geoCentroid(f);
  let best = null;
  let area = -1;
  for (const coordinates of f.geometry.coordinates) {
    const g = { type: 'Polygon', coordinates };
    const a = geoPath().area(g);
    if (a > area) [best, area] = [g, a];
  }
  return geoCentroid(best);
};

const countries = world.features
  .map((f) => [(f.id && iso.numericToAlpha2(f.id)) || extra[f.properties.name] || '', f.properties.name, path(f), projection(centre(f)).map(Math.round)])
  .filter((c) => c[2]);

// Too small for 1:110m, but busy: drawn as dots.
const small = {
  SG: [103.8, 1.35, 'Singapore'], HK: [114.17, 22.3, 'Hong Kong'], MO: [113.55, 22.2, 'Macao'], MT: [14.4, 35.9, 'Malta'],
  BH: [50.55, 26.07, 'Bahrain'], MU: [57.55, -20.2, 'Mauritius'], MV: [73.5, 4.2, 'Maldives'], SC: [55.45, -4.6, 'Seychelles'],
  AD: [1.52, 42.5, 'Andorra'], MC: [7.42, 43.74, 'Monaco'], LI: [9.55, 47.16, 'Liechtenstein'], SM: [12.45, 43.94, 'San Marino'],
  BB: [-59.55, 13.1, 'Barbados'],
};
const have = new Set(countries.map((c) => c[0]));
const dots = Object.entries(small).filter(([code]) => !have.has(code)).map(([code, [lon, lat, name]]) => [code, name, projection([lon, lat]).map(Math.round)]);

fs.writeFileSync(new URL('../resources/map/world.json', import.meta.url), JSON.stringify({ countries, dots }));
console.log(`${countries.length} countries, ${dots.length} dots`);
