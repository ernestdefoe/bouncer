import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import type Mithril from 'mithril';
import { t } from '../../common';
import { count, countryName } from './model';
import type { LensKey, Row } from './model';

export interface MapFiguresAttrs extends ComponentAttrs {
  rows: Row[];
  monitor: boolean;
  onpick: (code: string) => void;
}

/** The six figures under the map, and the insight cards that open a country. */
export default class MapFigures extends Component<MapFiguresAttrs> {
  view() {
    return [this.figures(), this.insights()];
  }

  figures() {
    const total = (k: keyof Row) => this.attrs.rows.reduce((a, r) => a + (r[k] as number), 0);
    const all = total('all');
    const previous = total('previous');
    const change = previous ? Math.round((all / previous - 1) * 100) : null;
    const known = this.attrs.rows.filter((r) => r.code !== '--');
    const items: [Mithril.Children, Mithril.Children, Mithril.Children][] = [
      [t('map.fig.countries'), known.length, t('map.fig.countries_sub', { count: known.filter((r) => r.people).length })],
      [
        t('map.fig.requests'),
        count(all),
        change === null ? (
          ''
        ) : (
          <span className={change >= 0 ? 'is-up' : 'is-down'}>{t('map.change', { change: (change >= 0 ? '+' : '−') + Math.abs(change) + '%' })}</span>
        ),
      ],
      [t('map.fig.visits'), count(total('people')), t('map.fig.visits_sub', { count: count(total('members')) })],
      [t('map.fig.share'), (all ? Math.round((total('bots') / all) * 100) : 0) + '%', t('map.fig.share_sub', { count: count(total('search')) })],
      [t('map.fig.ai'), count(total('ai')), t('map.fig.ai_sub', { percent: all ? Math.round((total('ai') / all) * 100) : 0 })],
      [
        t(this.attrs.monitor ? 'map.fig.blocked_monitor' : 'map.fig.blocked'),
        count(total('blocked')),
        t('map.fig.blocked_sub', { probes: count(total('probes')), impostors: count(total('impostors')) }),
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
      this.attrs.rows.filter((r) => r.code !== '--' && keep(r) && fn(r) > 0).sort((a, b) => fn(b) - fn(a))[0];
    const cards: [LensKey, string, Row | undefined, (r: Row) => Mithril.Children][] = [
      [
        'blocked',
        this.attrs.monitor ? 'blocked_monitor' : 'blocked',
        best((r) => r.blocked),
        (r) => t('map.cards.requests_text', { count: count(r.blocked) }),
      ],
      [
        'share',
        'share',
        best(
          (r) => r.bots / r.all,
          (r) => r.all >= 500
        ),
        (r) => t('map.cards.share_text', { percent: Math.round((r.bots / r.all) * 100), count: count(r.all) }),
      ],
      ['ai', 'ai', best((r) => r.ai), (r) => t('map.cards.requests_text', { count: count(r.ai) })],
      ['people', 'people', best((r) => r.people), (r) => t('map.cards.people_text', { count: count(r.people), members: count(r.members) })],
      ['probes', 'probes', best((r) => r.probes), (r) => t('map.cards.probes_text', { count: count(r.probes) })],
      ['impostors', 'impostors', best((r) => r.impostors), (r) => t('map.cards.impostors_text', { count: count(r.impostors) })],
    ];

    return (
      <div className="BouncerMap-insights">
        {cards.map(([lens, key, row, text]) =>
          row ? (
            <button type="button" className={'BouncerMap-insight BouncerMap-insight--' + lens} onclick={() => this.attrs.onpick(row.code)}>
              <i />
              <span>
                <small>{t('map.cards.' + key)}</small>
                <b>{countryName(row.code)}</b>
                <span>{text(row)}</span>
              </span>
            </button>
          ) : null
        )}
      </div>
    );
  }
}
