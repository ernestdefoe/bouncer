import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import extractText from 'flarum/common/utils/extractText';
import type Mithril from 'mithril';
import { t } from '../common';

type Classes = Partial<Record<'P' | 'H' | 'M' | 'S' | 'A' | 'B' | 'X' | 'Y' | 'F' | 'D' | 'Z', number>>;

interface Overview {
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

interface Dossier {
  country: string;
  bots: { name: string; hits: number; ai: boolean }[];
  hours: { people: number[]; bots: number[]; blocked: number[] };
  trend: number[];
}

interface World {
  countries: [string, string, string, [number, number]][];
  dots: [string, string, [number, number]][];
}

/** One country's totals, as the lenses read them. */
interface Row {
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

type LensKey = 'blocked' | 'share' | 'ai' | 'people' | 'probes' | 'impostors';

interface Lens {
  key: LensKey;
  value: (r: Row) => number | null;
  percent?: boolean;
}

const LENSES: Lens[] = [
  { key: 'blocked', value: (r) => r.blocked },
  { key: 'share', value: (r) => (r.all >= 300 ? Math.round((r.bots / r.all) * 100) : null), percent: true },
  { key: 'ai', value: (r) => r.ai },
  { key: 'people', value: (r) => r.people },
  { key: 'probes', value: (r) => r.probes },
  { key: 'impostors', value: (r) => r.impostors },
];

const VIEWS: Record<string, [number, number, number, number]> = {
  world: [0, 0, 1000, 500],
  europe: [440, 50, 200, 100],
  asia: [590, 60, 400, 200],
};

/** Loaded once per admin session: about 35 KB gzipped, only when the map is opened. */
let world: World | null = null;

const url = (path: string) => app.forum.attribute('apiUrl') + '/bouncer/map' + path;

/**
 * The Map tab: where requests come from, through six lenses, with a ranking
 * beside the map and a dossier for the country you pick. Counts only, by
 * country and day: no addresses ever reach this page.
 */
export default class MapTab extends Component {
  data: Overview | null = null;
  rows: Row[] = [];
  days = 7;
  lens: LensKey = 'blocked';
  selected: string | null = null;
  dossier: Dossier | null = null;
  showAll = false;
  routes = true;
  zoomed = 'world';
  svg: SVGSVGElement | null = null;
  tip: HTMLElement | null = null;
  narrow = false;
  names: Intl.DisplayNames | null = null;
  observer: ResizeObserver | null = null;
  frame = 0;
  box = VIEWS.world.slice() as number[];

  oninit(vnode: Mithril.Vnode) {
    super.oninit(vnode);

    try {
      this.names = new Intl.DisplayNames([app.translator.getLocale() || 'en'], { type: 'region' });
    } catch {
      this.names = null;
    }

    this.load();
  }

  oncreate(vnode: Mithril.VnodeDOM) {
    super.oncreate(vnode);
    this.observer = new ResizeObserver(([entry]) => {
      const narrow = entry.contentRect.width < 760;

      if (narrow !== this.narrow) {
        this.narrow = narrow;
        m.redraw();
      }
    });
    this.observer.observe(vnode.dom);
  }

  onremove() {
    this.observer?.disconnect();
    cancelAnimationFrame(this.frame);
  }

  load() {
    const requests: Promise<unknown>[] = [
      app.request<Overview>({ method: 'GET', url: url(''), params: { filter: { days: this.days } } }).then((data) => this.set(data)),
    ];

    if (!world) requests.push(app.request<World>({ method: 'GET', url: url('/world') }).then((w) => (world = w)));

    Promise.all(requests)
      .then(() => {
        if (this.selected) this.pick(this.selected);
        m.redraw();
      })
      .catch(() => {
        /* app.request already showed the alert */
      });
  }

  set(data: Overview) {
    this.data = data;
    this.rows = Object.entries(data.countries).map(([code, c]) => {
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

  view() {
    const className = 'BouncerMap BouncerMap--' + this.lens + (this.narrow ? ' BouncerMap--narrow' : '');

    // The same root element while loading, so the size observer watches the map's own box.
    if (!this.data || !world) {
      return (
        <div className={className}>
          <LoadingIndicator />
        </div>
      );
    }

    const lens = LENSES.find((l) => l.key === this.lens)!;
    const ranked = this.ranked(lens);

    return (
      <div className={className}>
        {this.notices()}
        <div className="BouncerMap-head">
          <div>
            <h3 className="BouncerMap-title">{this.headline(lens, ranked)}</h3>
            <p className="BouncerMap-sub">{t('map.lenses.' + lens.key + '_sub', { days: this.days })}</p>
          </div>
          <div className="BouncerMap-period" role="group" aria-label={extractText(t('map.period'))}>
            {[1, 7, 30].map((d) => (
              <button type="button" aria-pressed={this.days === d} onclick={() => this.period(d)}>
                {t('map.days_' + d)}
              </button>
            ))}
          </div>
        </div>
        <div className="BouncerMap-lenses" role="group" aria-label={extractText(t('map.lens'))}>
          {LENSES.map((l) => (
            <button
              type="button"
              className={'BouncerMap-lens BouncerMap-lens--' + l.key}
              aria-pressed={this.lens === l.key}
              onclick={() => (this.lens = l.key)}
            >
              <i />
              <b>{t('map.lenses.' + l.key)}</b>
              <span>{t('map.lenses.' + l.key + (l.key === 'blocked' && this.data!.monitor ? '_monitor' : '') + '_hint')}</span>
            </button>
          ))}
        </div>
        <div className="BouncerMap-body">
          <div>
            {this.map(lens, ranked)}
            {this.legend(lens, ranked)}
          </div>
          <aside className="BouncerMap-side" aria-live="polite">
            {this.selected ? this.dossierView() : this.ranking(lens, ranked)}
          </aside>
        </div>
        {this.figures()}
        {this.insights()}
        <p className="BouncerMap-foot">
          {t('map.foot')}{' '}
          <a href="https://db-ip.com" target="_blank" rel="noopener">
            {t('map.credit')}
          </a>
          {this.data.source ? ' · ' + extractText(t('map.source', { month: this.data.source })) : ''}
        </p>
      </div>
    );
  }

  notices() {
    const data = this.data!;
    const out: Mithril.Children[] = [];

    if (!data.enabled) out.push(<p className="BouncerMap-notice">{t('map.disabled')}</p>);

    if (!data.source) {
      const state = data.download.state;
      out.push(
        <p className="BouncerMap-notice">
          {state === 'failed' ? t('map.download_failed', { error: data.download.error || '?' }) : t('map.no_file')}{' '}
          {state === 'waiting' || state === 'running' ? (
            t('map.download_waiting')
          ) : (
            <Button className="Button Button--link" onclick={() => this.download()}>
              {t('map.download_now')}
            </Button>
          )}
        </p>
      );
    }

    if (data.stalled) out.push(<p className="BouncerMap-notice">{t('map.stalled')}</p>);
    if (data.monitor) out.push(<p className="BouncerMap-notice">{t('map.monitor')}</p>);

    return out;
  }

  ranked(lens: Lens) {
    return this.rows
      .map((row) => ({ row, value: lens.value(row) }))
      .filter((x): x is { row: Row; value: number } => !!x.value)
      .sort((a, b) => b.value - a.value);
  }

  headline(lens: Lens, ranked: { row: Row; value: number }[]) {
    const top = ranked[0];

    if (!top) return t('map.empty');

    const total = (k: keyof Row) => this.rows.reduce((a, r) => a + (r[k] as number), 0);
    const all = total('all');
    const share = (part: number, whole: number) => (whole ? Math.round((part / whole) * 100) : 0);
    const name = this.name(top.row.code);

    switch (lens.key) {
      case 'blocked':
        return t(this.data!.monitor ? 'map.head.blocked_monitor' : 'map.head.blocked', { name, percent: share(top.value, total('blocked')) });
      case 'share':
        return t('map.head.share', { percent: share(total('bots'), all), name, top: top.value });
      case 'ai':
        return t('map.head.ai', { count: this.count(total('ai')), name, percent: share(top.value, total('ai')) });
      case 'people':
        return t('map.head.people', { count: this.count(total('people')), countries: ranked.length, name });
      case 'probes':
        return t('map.head.probes', { count: this.count(total('probes')), name });
      default:
        return t('map.head.impostors', { count: this.count(total('impostors')), name });
    }
  }

  map(lens: Lens, ranked: { row: Row; value: number }[]) {
    const max = ranked[0]?.value || 1;
    const byCode = new Map(ranked.map((x) => [x.row.code, x.value]));
    const fill = (code: string) => {
      const v = byCode.get(code);

      if (!v) return 'var(--bm-none)';

      const k = lens.percent ? v / 100 : Math.sqrt(v / max);

      return `color-mix(in oklab, var(--bm-lens) ${Math.round(14 + 86 * k)}%, var(--bm-surface))`;
    };
    const server = this.data!.server ? this.centre(this.data!.server) : null;
    const routes = this.routes && server ? ranked.slice(0, 8).map((x) => [x.row.code, this.centre(x.row.code)] as const) : [];
    const scale = this.box[2] / 1000;

    return (
      <div className="BouncerMap-map" onmousemove={(e: MouseEvent) => this.hover(e)} onmouseleave={(e: MouseEvent) => this.hover(e)}>
        <svg
          viewBox={this.box.join(' ')}
          role="img"
          aria-label={extractText(t('map.map_label'))}
          oncreate={(v: Mithril.VnodeDOM) => (this.svg = v.dom as SVGSVGElement)}
        >
          <g>
            {world!.countries.map(([code, , d]) => (
              <path
                className={'BouncerMap-country' + (code === this.selected ? ' is-selected' : '')}
                data-code={code}
                d={d}
                style={{ fill: fill(code) }}
                onclick={() => code && this.pick(code)}
              />
            ))}
          </g>
          <g>
            {world!.dots
              .filter(([code]) => byCode.has(code) || this.rows.some((r) => r.code === code))
              .map(([code, , [x, y]]) => (
                <circle
                  className={'BouncerMap-country' + (code === this.selected ? ' is-selected' : '')}
                  data-code={code}
                  cx={x}
                  cy={y}
                  r={3.6 * scale + 0.8}
                  style={{ fill: fill(code) }}
                  onclick={() => this.pick(code)}
                />
              ))}
          </g>
          <g className="BouncerMap-routes">
            {routes.map(([code, from]) => {
              if (!from || !server) return null;

              const [x1, y1] = from;
              const [x2, y2] = server;
              const cy = Math.min(y1, y2) - Math.abs(x1 - x2) * 0.22 - 20;

              return [<path d={`M${x1},${y1} Q${(x1 + x2) / 2},${cy} ${x2},${y2}`} />, <circle cx={x1} cy={y1} r={2.6 * scale + 0.5} />];
            })}
          </g>
          {server
            ? [
                <circle className="BouncerMap-ping" cx={server[0]} cy={server[1]} r={4 * scale + 0.5} />,
                <circle className="BouncerMap-server" cx={server[0]} cy={server[1]} r={4 * scale + 0.5} />,
              ]
            : null}
        </svg>
        <div className="BouncerMap-tools">
          {Object.keys(VIEWS).map((v) => (
            <button type="button" aria-pressed={this.zoomed === v} onclick={() => this.zoom(v)}>
              {t('map.views.' + v)}
            </button>
          ))}
          <button type="button" aria-pressed={this.routes} onclick={() => (this.routes = !this.routes)}>
            {t('map.routes')}
          </button>
        </div>
        <div className="BouncerMap-tip" oncreate={(v: Mithril.VnodeDOM) => (this.tip = v.dom as HTMLElement)} />
      </div>
    );
  }

  /** The hover card is drawn straight into its element: a redraw per mouse move would be wasted work. */
  hover(e: MouseEvent & { redraw?: boolean }) {
    e.redraw = false;
    const tip = this.tip;
    const target = (e.target as Element).closest?.('[data-code]') as SVGElement | null;

    if (!tip) return;

    if (e.type === 'mouseleave' || !target) {
      tip.style.display = 'none';

      return;
    }

    const code = target.getAttribute('data-code') || '';
    const row = this.rows.find((r) => r.code === code);
    const lens = LENSES.find((l) => l.key === this.lens)!;
    const value = row ? lens.value(row) : null;
    const trend = this.data!.trend[code] || [];
    const max = Math.max(1, ...trend);
    const esc = (s: string) => s.replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);

    tip.innerHTML =
      `<b>${esc(this.name(code))}</b>` +
      (row
        ? `<div class="BouncerMap-tipValue">${value === null ? '–' : esc(lens.percent ? value + '%' : this.count(value))}</div>` +
          `<div>${esc(extractText(t(value === null ? 'map.too_few' : 'map.lenses.' + lens.key + '_unit')))}</div>` +
          `<div>${esc(extractText(t('map.tip_line', { requests: this.count(row.all), visits: this.count(row.people), percent: row.all ? Math.round((row.bots / row.all) * 100) : 0 })))}</div>` +
          `<div class="BouncerMap-spark">${trend.map((v) => `<i style="height:${Math.max(4, (v / max) * 100)}%"></i>`).join('')}</div>`
        : `<div>${esc(extractText(t('map.no_traffic')))}</div>`);

    const box = (e.currentTarget as HTMLElement).getBoundingClientRect();
    tip.style.display = 'block';
    let x = e.clientX - box.left + 14;
    let y = e.clientY - box.top + 14;

    if (x + tip.offsetWidth > box.width) x -= tip.offsetWidth + 28;
    if (y + tip.offsetHeight > box.height) y -= tip.offsetHeight + 28;

    tip.style.left = Math.max(4, x) + 'px';
    tip.style.top = Math.max(4, y) + 'px';
  }

  legend(lens: Lens, ranked: { row: Row; value: number }[]) {
    return (
      <div className="BouncerMap-legend">
        <span className="BouncerMap-ramp">
          {lens.percent ? '0%' : '0'} <i /> {lens.percent ? '100%' : this.count(ranked[0]?.value || 0)}
        </span>
        <span>
          <i className="BouncerMap-swatch BouncerMap-swatch--none" />
          {t('map.no_traffic')}
        </span>
        {this.data!.server ? (
          <span>
            <i className="BouncerMap-swatch BouncerMap-swatch--server" />
            {t('map.your_server')}
          </span>
        ) : null}
        <span>{t(lens.percent ? 'map.scale_linear' : 'map.scale_root')}</span>
      </div>
    );
  }

  ranking(lens: Lens, ranked: { row: Row; value: number }[]) {
    const max = ranked[0]?.value || 1;
    const shown = this.showAll ? ranked : ranked.slice(0, 10);

    if (!ranked.length) return <p className="helpText">{t('map.empty_ranking')}</p>;

    return [
      <h5>{t('map.ranking', { lens: t('map.lenses.' + lens.key) })}</h5>,
      <div className="BouncerMap-rank">
        {shown.map(({ row, value }) => (
          <button type="button" className="BouncerMap-row" onclick={() => this.pick(row.code)}>
            <span className="BouncerMap-code">{row.code === '--' ? '?' : row.code}</span>
            <span>
              <span className="BouncerMap-rowName">{this.name(row.code)}</span>
              <span className="BouncerMap-bar" style={{ width: Math.max(3, (value / max) * 100) + '%' }} />
            </span>
            <span className="BouncerMap-rowValue">{lens.percent ? value + '%' : this.count(value)}</span>
          </button>
        ))}
      </div>,
      ranked.length > 10 ? (
        <Button className="Button Button--link" onclick={() => (this.showAll = !this.showAll)}>
          {this.showAll ? t('map.top_ten') : t('map.show_all', { count: ranked.length })}
        </Button>
      ) : null,
    ];
  }

  dossierView() {
    const code = this.selected!;
    const row = this.rows.find((r) => r.code === code);
    const d = this.dossier?.country === code ? this.dossier : null;
    const parts: [string, number, string][] = row
      ? [
          ['people', row.people, 'var(--bm-people)'],
          ['search', row.search, 'var(--bm-search)'],
          ['ai', row.ai, 'var(--bm-ai)'],
          ['other', row.other, 'var(--bm-share)'],
          // AI crawlers turned away are already in the AI part.
          ['blocked', row.blocked - row.aiBlocked, 'var(--bm-blocked)'],
          ['probes', row.probes, 'var(--bm-probes)'],
        ]
      : [];
    const all = row?.all || 0;
    const pct = (n: number) => (all ? Math.round((n / all) * 100) + '%' : '');
    const change = row && row.previous ? Math.round((row.all / row.previous - 1) * 100) : null;
    const hours = (values: number[], color: string) => {
      const max = Math.max(1, ...values);

      return values.map((v, h) => (
        <i
          title={String(h).padStart(2, '0') + ':00 UTC'}
          style={{ background: `color-mix(in oklab, ${color} ${Math.round(10 + (v / max) * 90)}%, var(--bm-surface))` }}
        />
      ));
    };

    return (
      <div className="BouncerMap-dossier">
        <Button className="Button Button--link" onclick={() => this.close()}>
          {t('map.back')}
        </Button>
        <div className="BouncerMap-dossierHead">
          <h4>{this.name(code)}</h4>
          <span className="BouncerMap-code">{code === '--' ? '?' : code}</span>
        </div>
        {row ? (
          <p className="BouncerMap-dossierLine">
            {t('map.dossier_line', { requests: this.count(row.all), percent: all ? Math.round((row.bots / all) * 100) : 0 })}
            {change !== null ? ' · ' + extractText(t('map.change', { change: (change >= 0 ? '+' : '−') + Math.abs(change) + '%' })) : ''}
          </p>
        ) : (
          <p className="BouncerMap-dossierLine">{t('map.no_traffic')}</p>
        )}
        {row
          ? [
              <h6>{t('map.who')}</h6>,
              <div className="BouncerMap-stack">
                {parts
                  .filter((p) => p[1])
                  .map(([k, n, color]) => (
                    <i title={extractText(t('map.parts.' + k))} style={{ flex: n, background: color }} />
                  ))}
              </div>,
              <dl className="BouncerMap-kv">
                {parts.map(([k, n, color]) => [
                  <dt>
                    <i className="BouncerMap-swatch" style={{ background: color }} />
                    {t('map.parts.' + k)}
                  </dt>,
                  <dd>
                    {this.count(n)} <small>{pct(n)}</small>
                  </dd>,
                ])}
                <dt>{t('map.parts.members')}</dt>
                <dd>{this.count(row.members)}</dd>
              </dl>,
              row.impostors
                ? [
                    <h6>{t('map.impostors')}</h6>,
                    <dl className="BouncerMap-kv">
                      <dt>{t('map.fake')}</dt>
                      <dd>{this.count(row.fake)}</dd>
                      <dt>{t('map.datacentre')}</dt>
                      <dd>{this.count(row.datacentre)}</dd>
                    </dl>,
                  ]
                : null,
            ]
          : null}
        {!d ? (
          <LoadingIndicator size="small" />
        ) : (
          [
            d.bots.length
              ? [
                  <h6>{t('map.busiest')}</h6>,
                  <dl className="BouncerMap-kv">
                    {d.bots.map((b) => [
                      <dt>
                        {b.name} {b.ai ? <span className="BouncerMap-tag">{t('map.ai_tag')}</span> : null}
                      </dt>,
                      <dd>{this.count(b.hits)}</dd>,
                    ])}
                  </dl>,
                ]
              : null,
            <h6>{t('map.hours')}</h6>,
            <div className="BouncerMap-hours">
              <span>{t('map.parts.people')}</span>
              {hours(d.hours.people, 'var(--bm-people)')}
              <span>{t('map.bots')}</span>
              {hours(d.hours.bots, 'var(--bm-share)')}
              <span>{t('map.parts.blocked')}</span>
              {hours(d.hours.blocked, 'var(--bm-blocked)')}
            </div>,
            <h6>{t('map.fourteen')}</h6>,
            <div className="BouncerMap-spark BouncerMap-spark--tall">
              {d.trend.map((v) => (
                <i style={{ height: Math.max(4, (v / Math.max(1, ...d.trend)) * 100) + '%' }} />
              ))}
            </div>,
          ]
        )}
      </div>
    );
  }

  figures() {
    const total = (k: keyof Row) => this.rows.reduce((a, r) => a + (r[k] as number), 0);
    const all = total('all');
    const previous = total('previous');
    const change = previous ? Math.round((all / previous - 1) * 100) : null;
    const known = this.rows.filter((r) => r.code !== '--');
    const items: [Mithril.Children, Mithril.Children, Mithril.Children][] = [
      [t('map.fig.countries'), known.length, t('map.fig.countries_sub', { count: known.filter((r) => r.people).length })],
      [
        t('map.fig.requests'),
        this.count(all),
        change === null ? (
          ''
        ) : (
          <span className={change >= 0 ? 'is-up' : 'is-down'}>{t('map.change', { change: (change >= 0 ? '+' : '−') + Math.abs(change) + '%' })}</span>
        ),
      ],
      [t('map.fig.visits'), this.count(total('people')), t('map.fig.visits_sub', { count: this.count(total('members')) })],
      [t('map.fig.share'), (all ? Math.round((total('bots') / all) * 100) : 0) + '%', t('map.fig.share_sub', { count: this.count(total('search')) })],
      [t('map.fig.ai'), this.count(total('ai')), t('map.fig.ai_sub', { percent: all ? Math.round((total('ai') / all) * 100) : 0 })],
      [
        t(this.data!.monitor ? 'map.fig.blocked_monitor' : 'map.fig.blocked'),
        this.count(total('blocked')),
        t('map.fig.blocked_sub', { probes: this.count(total('probes')), impostors: this.count(total('impostors')) }),
      ],
    ];

    return (
      <div className="BouncerMap-figures">
        {items.map(([label, value, sub]) => (
          <div className="BouncerMap-figure">
            <small>{label}</small>
            <b>{value}</b>
            <span>{sub}</span>
          </div>
        ))}
      </div>
    );
  }

  insights() {
    const best = (fn: (r: Row) => number, keep: (r: Row) => boolean = () => true) =>
      this.rows.filter((r) => r.code !== '--' && keep(r) && fn(r) > 0).sort((a, b) => fn(b) - fn(a))[0];
    const cards: [LensKey, string, Row | undefined, (r: Row) => Mithril.Children][] = [
      [
        'blocked',
        this.data!.monitor ? 'blocked_monitor' : 'blocked',
        best((r) => r.blocked),
        (r) => t('map.cards.requests_text', { count: this.count(r.blocked) }),
      ],
      [
        'share',
        'share',
        best(
          (r) => r.bots / r.all,
          (r) => r.all >= 500
        ),
        (r) => t('map.cards.share_text', { percent: Math.round((r.bots / r.all) * 100), count: this.count(r.all) }),
      ],
      ['ai', 'ai', best((r) => r.ai), (r) => t('map.cards.requests_text', { count: this.count(r.ai) })],
      ['people', 'people', best((r) => r.people), (r) => t('map.cards.people_text', { count: this.count(r.people), members: this.count(r.members) })],
      ['probes', 'probes', best((r) => r.probes), (r) => t('map.cards.probes_text', { count: this.count(r.probes) })],
      ['impostors', 'impostors', best((r) => r.impostors), (r) => t('map.cards.impostors_text', { count: this.count(r.impostors) })],
    ];

    return (
      <div className="BouncerMap-insights">
        {cards.map(([lens, key, row, text]) =>
          row ? (
            <button type="button" className={'BouncerMap-insight BouncerMap-insight--' + lens} onclick={() => this.pick(row.code)}>
              <i />
              <span>
                <small>{t('map.cards.' + key)}</small>
                <b>{this.name(row.code)}</b>
                <span>{text(row)}</span>
              </span>
            </button>
          ) : null
        )}
      </div>
    );
  }

  period(days: number) {
    this.days = days;
    this.load();
  }

  pick(code: string) {
    this.selected = code;
    this.dossier = null;
    app
      .request<Dossier>({ method: 'GET', url: url('/country'), params: { filter: { code, days: this.days } } })
      .then((d) => {
        if (this.selected === code) this.dossier = d;
        m.redraw();
      })
      .catch(() => {
        /* app.request already showed the alert */
      });

    if (this.narrow)
      requestAnimationFrame(() => document.querySelector('.BouncerMap-side')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' }));
  }

  close() {
    this.selected = null;
    this.dossier = null;
  }

  download() {
    app
      .request<Overview['download']>({ method: 'POST', url: url('/download') })
      .then((state) => {
        this.data!.download = state;
        m.redraw();
      })
      .catch(() => {
        /* app.request already showed the alert */
      });
  }

  zoom(view: string) {
    this.zoomed = view;
    const from = this.box.slice();
    const to = VIEWS[view];
    const start = performance.now();
    const duration = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 420;

    cancelAnimationFrame(this.frame);

    const step = (now: number) => {
      const k = duration ? Math.min(1, (now - start) / duration) : 1;
      const e = 1 - (1 - k) ** 3;
      this.box = from.map((v, i) => v + (to[i] - v) * e);
      this.svg?.setAttribute('viewBox', this.box.join(' '));

      if (k < 1) this.frame = requestAnimationFrame(step);
      else m.redraw();
    };

    this.frame = requestAnimationFrame(step);
  }

  centre(code: string): [number, number] | null {
    const country = world!.countries.find((c) => c[0] === code);

    if (country) return country[3];

    const dot = world!.dots.find((c) => c[0] === code);

    return dot ? dot[2] : null;
  }

  name(code: string): string {
    if (code === '--') return extractText(t('map.unknown'));

    try {
      return this.names?.of(code) || code;
    } catch {
      return world?.countries.find((c) => c[0] === code)?.[1] || code;
    }
  }

  /** Small counts read as "fewer than 3", so a country with one member doesn't point at that member. */
  count(n: number): string {
    if (n > 0 && n < 3) return extractText(t('map.fewer'));

    return n >= 10000 ? (Math.round(n / 100) / 10).toLocaleString() + 'k' : Math.round(n).toLocaleString();
  }
}
