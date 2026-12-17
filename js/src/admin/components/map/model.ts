import app from 'flarum/admin/app';
import extractText from 'flarum/common/utils/extractText';
import { t } from '../../common';

export type Classes = Partial<Record<'P' | 'H' | 'M' | 'S' | 'A' | 'B' | 'X' | 'Y' | 'F' | 'D' | 'Z', number>>;

export interface Overview {
  days: number;
  countries: Record<string, Classes>;
  previous: Record<string, number>;
  trend: Record<string, number[]>;
  source: string | null;
  enabled: boolean;
  monitor: boolean;
  stalled: boolean;
  server: string | null;
  download: { state: string; error?: string; month?: string };
}

export interface Dossier {
  country: string;
  bots: { name: string; hits: number; ai: boolean }[];
  hours: { people: number[]; bots: number[]; blocked: number[] };
  trend: number[];
}

export interface World {
  countries: [string, string, string, [number, number]][];
  dots: [string, string, [number, number]][];
}

/** One country's totals, as the lenses read them. */
export interface Row {
  code: string;
  all: number;
  people: number;
  members: number;
  search: number;
  ai: number;
  aiBlocked: number;
  other: number;
  blocked: number;
  impostors: number;
  fake: number;
  datacentre: number;
  probes: number;
  bots: number;
  previous: number;
}

export type Ranked = { row: Row; value: number }[];

export type LensKey = 'blocked' | 'share' | 'ai' | 'people' | 'probes' | 'impostors';

export interface Lens {
  key: LensKey;
  value: (r: Row) => number | null;
  percent?: boolean;
}

export const LENSES: Lens[] = [
  { key: 'blocked', value: (r) => r.blocked },
  { key: 'share', value: (r) => (r.all >= 300 ? Math.round((r.bots / r.all) * 100) : null), percent: true },
  { key: 'ai', value: (r) => r.ai },
  { key: 'people', value: (r) => r.people },
  { key: 'probes', value: (r) => r.probes },
  { key: 'impostors', value: (r) => r.impostors },
];

export const VIEWS: Record<string, [number, number, number, number]> = {
  world: [0, 0, 1000, 500],
  europe: [440, 50, 200, 100],
  asia: [590, 60, 400, 200],
};

/** Each country's totals from the API's counts by class. */
export function toRows(data: Overview): Row[] {
  return Object.entries(data.countries).map(([code, c]) => {
    const n = (k: keyof Classes) => c[k] ?? 0;
    // An AI crawler turned away (Y) counts as AI and as blocked.
    const blocked = n('X') + n('Y') + n('F') + n('D');

    return {
      code,
      all: Object.values(c).reduce((a, b) => a + (b ?? 0), 0),
      people: n('P') + n('H') + n('M'),
      members: n('M'),
      search: n('S'),
      ai: n('A') + n('Y'),
      aiBlocked: n('Y'),
      other: n('B'),
      blocked,
      impostors: n('F') + n('D'),
      fake: n('F'),
      datacentre: n('D'),
      probes: n('Z'),
      bots: n('S') + n('A') + n('B') + blocked + n('Z'),
      previous: data.previous[code] ?? 0,
    };
  });
}

let names: Intl.DisplayNames | null | undefined;

/** A country's name in the admin's language, from its two-letter code. */
export function countryName(code: string, fallback?: string): string {
  if (code === '--') return extractText(t('map.unknown'));

  if (names === undefined) {
    try {
      names = new Intl.DisplayNames([app.translator.getLocale() || 'en'], { type: 'region' });
    } catch {
      names = null;
    }
  }

  try {
    return names?.of(code) || fallback || code;
  } catch {
    return fallback || code;
  }
}

/** Small counts read as "fewer than 3", so a country with one member doesn't point at that member. */
export function count(n: number): string {
  if (n > 0 && n < 3) return extractText(t('map.fewer'));

  return n >= 10000 ? (Math.round(n / 100) / 10).toLocaleString() + 'k' : Math.round(n).toLocaleString();
}
