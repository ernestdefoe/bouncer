import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import extractText from 'flarum/common/utils/extractText';
import type Mithril from 'mithril';
import { t } from '../common';
import CountryDossier from './map/CountryDossier';
import MapFigures from './map/MapFigures';
import { LENSES, VIEWS, count, countryName, toRows } from './map/model';
import type { Dossier, Lens, LensKey, Overview, Ranked, Row, World } from './map/model';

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
  observer: ResizeObserver | null = null;
  frame = 0;
  box = VIEWS.world.slice() as number[];

  oninit(vnode: Mithril.Vnode) {
    super.oninit(vnode);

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
    this.rows = toRows(data);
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
        {this.head(lens, ranked)}
        {this.lensBar()}
        <div className="BouncerMap-body">
          <div>
            {this.map(lens, ranked)}
            {this.legend(lens, ranked)}
          </div>
          <aside className="BouncerMap-side" aria-live="polite">
            {this.selected ? (
              <CountryDossier
                code={this.selected}
                row={this.rows.find((r) => r.code === this.selected)}
                dossier={this.dossier}
                onclose={() => this.close()}
              />
            ) : (
              this.ranking(lens, ranked)
            )}
          </aside>
        </div>
        <MapFigures rows={this.rows} monitor={this.data.monitor} onpick={(code: string) => this.pick(code)} />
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

  head(lens: Lens, ranked: Ranked) {
    return (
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
    );
  }

  lensBar() {
    return (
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

  headline(lens: Lens, ranked: Ranked) {
    const top = ranked[0];

    if (!top) return t(this.rows.length ? 'map.empty_lens' : 'map.empty', { lens: t('map.lenses.' + lens.key) });

    const total = (k: keyof Row) => this.rows.reduce((a, r) => a + (r[k] as number), 0);
    const all = total('all');
    const share = (part: number, whole: number) => (whole ? Math.round((part / whole) * 100) : 0);
    const name = countryName(top.row.code);

    switch (lens.key) {
      case 'blocked':
        return t(this.data!.monitor ? 'map.head.blocked_monitor' : 'map.head.blocked', { name, percent: share(top.value, total('blocked')) });
      case 'share':
        return t('map.head.share', { percent: share(total('bots'), all), name, top: top.value });
      case 'ai':
        return t('map.head.ai', { count: count(total('ai')), name, percent: share(top.value, total('ai')) });
      case 'people':
        return t('map.head.people', { count: count(total('people')), countries: ranked.length, name });
      case 'probes':
        return t('map.head.probes', { count: count(total('probes')), name });
      default:
        return t('map.head.impostors', { count: count(total('impostors')), name });
    }
  }

  map(lens: Lens, ranked: Ranked) {
    const max = ranked[0]?.value || 1;
    const byCode = new Map(ranked.map((x) => [x.row.code, x.value]));
    const fill = (code: string) => {
      const v = byCode.get(code);

      if (!v) return 'var(--bm-none)';

      const k = lens.percent ? v / 100 : Math.sqrt(v / max);

      return `color-mix(in oklab, var(--bm-lens) ${Math.round(14 + 86 * k)}%, var(--bm-surface))`;
    };
    const scale = this.box[2] / 1000;

    return (
      <div className="BouncerMap-map" onmousemove={(e: MouseEvent) => this.hover(e)} onmouseleave={(e: MouseEvent) => this.hover(e)}>
        <svg
          viewBox={this.box.join(' ')}
          role="img"
          aria-label={extractText(t('map.map_label'))}
          oncreate={(v: Mithril.VnodeDOM) => (this.svg = v.dom as SVGSVGElement)}
        >
          {this.shapes(fill, scale)}
          {this.routeLines(ranked, scale)}
        </svg>
        {this.tools()}
        <div className="BouncerMap-tip" oncreate={(v: Mithril.VnodeDOM) => (this.tip = v.dom as HTMLElement)} />
      </div>
    );
  }

  /** Countries, and dots for the small ones that have traffic. */
  shapes(fill: (code: string) => string, scale: number) {
    const shape = (code: string) => ({
      className: 'BouncerMap-country' + (code === this.selected ? ' is-selected' : ''),
      'data-code': code,
      style: { fill: fill(code) },
      onclick: () => code && this.pick(code),
    });

    return [
      <g>
        {world!.countries.map(([code, , d]) => (
          <path d={d} {...shape(code)} />
        ))}
      </g>,
      <g>
        {world!.dots
          .filter(([code]) => this.rows.some((r) => r.code === code))
          .map(([code, , [x, y]]) => (
            <circle cx={x} cy={y} r={3.6 * scale + 0.8} {...shape(code)} />
          ))}
      </g>,
    ];
  }

  /** Dashed lines from the lens's top 8 countries to "your server". */
  routeLines(ranked: Ranked, scale: number) {
    const server = this.data!.server ? this.centre(this.data!.server) : null;

    if (!server) return null;

    const r = 4 * scale + 0.5;
    const lines = this.routes
      ? ranked.slice(0, 8).map(({ row }) => {
          const from = this.centre(row.code);

          if (!from) return null;

          const [x1, y1] = from;
          const [x2, y2] = server;
          const cy = Math.min(y1, y2) - Math.abs(x1 - x2) * 0.22 - 20;

          return [<path d={`M${x1},${y1} Q${(x1 + x2) / 2},${cy} ${x2},${y2}`} />, <circle cx={x1} cy={y1} r={2.6 * scale + 0.5} />];
        })
      : [];

    return [
      <g className="BouncerMap-routes">{lines}</g>,
      <circle className="BouncerMap-ping" cx={server[0]} cy={server[1]} r={r} />,
      <circle className="BouncerMap-server" cx={server[0]} cy={server[1]} r={r} />,
    ];
  }

  tools() {
    return (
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
      `<b>${esc(countryName(code))}</b>` +
      (row
        ? `<div class="BouncerMap-tipValue">${value === null ? '–' : esc(lens.percent ? value + '%' : count(value))}</div>` +
          `<div>${esc(extractText(t(value === null ? 'map.too_few' : 'map.lenses.' + lens.key + '_unit')))}</div>` +
          `<div>${esc(extractText(t('map.tip_line', { requests: count(row.all), visits: count(row.people), percent: row.all ? Math.round((row.bots / row.all) * 100) : 0 })))}</div>` +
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

  legend(lens: Lens, ranked: Ranked) {
    return (
      <div className="BouncerMap-legend">
        <span className="BouncerMap-ramp">
          {lens.percent ? '0%' : '0'} <i /> {lens.percent ? '100%' : count(ranked[0]?.value || 0)}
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

  ranking(lens: Lens, ranked: Ranked) {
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
              <span className="BouncerMap-rowName">{countryName(row.code)}</span>
              <span className="BouncerMap-bar" style={{ width: Math.max(3, (value / max) * 100) + '%' }} />
            </span>
            <span className="BouncerMap-rowValue">{lens.percent ? value + '%' : count(value)}</span>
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
}
