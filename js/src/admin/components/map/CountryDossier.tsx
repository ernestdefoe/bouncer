import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import extractText from 'flarum/common/utils/extractText';
import { t } from '../../common';
import { count, countryName } from './model';
import type { Dossier, Row } from './model';

export interface CountryDossierAttrs extends ComponentAttrs {
  code: string;
  row: Row | undefined;
  dossier: Dossier | null;
  onclose: () => void;
}

/** One country: who came, its impostors, its busiest crawlers, its hours of day and its last 14 days. */
export default class CountryDossier extends Component<CountryDossierAttrs> {
  view() {
    const { code, row, dossier } = this.attrs;
    const d = dossier?.country === code ? dossier : null;
    const change = row && row.previous ? Math.round((row.all / row.previous - 1) * 100) : null;

    return (
      <div className="BouncerMap-dossier">
        <Button className="Button Button--link" onclick={() => this.attrs.onclose()}>
          {t('map.back')}
        </Button>
        <div className="BouncerMap-dossierHead">
          <h4>{countryName(code)}</h4>
          <span className="BouncerMap-code">{code === '--' ? '?' : code}</span>
        </div>
        <p className="BouncerMap-dossierLine">
          {row
            ? t('map.dossier_line', { requests: count(row.all), percent: row.all ? Math.round((row.bots / row.all) * 100) : 0 })
            : t('map.no_traffic')}
          {change !== null ? ' · ' + extractText(t('map.change', { change: (change >= 0 ? '+' : '−') + Math.abs(change) + '%' })) : ''}
        </p>
        {row ? this.breakdown(row) : null}
        {d ? this.details(d) : <LoadingIndicator size="small" />}
      </div>
    );
  }

  /** Who came from the country, as one stacked bar and its numbers, and its impostors. */
  breakdown(row: Row) {
    const parts: [string, number, string][] = [
      ['people', row.people, 'var(--bm-people)'],
      ['search', row.search, 'var(--bm-search)'],
      ['ai', row.ai, 'var(--bm-ai)'],
      ['other', row.other, 'var(--bm-share)'],
      // AI crawlers turned away are already in the AI part.
      ['blocked', row.blocked - row.aiBlocked, 'var(--bm-blocked)'],
      ['probes', row.probes, 'var(--bm-probes)'],
    ];
    const pct = (n: number) => (row.all ? Math.round((n / row.all) * 100) + '%' : '');

    return [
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
            {count(n)} <small>{pct(n)}</small>
          </dd>,
        ])}
        <dt>{t('map.parts.members')}</dt>
        <dd>{count(row.members)}</dd>
      </dl>,
      row.impostors
        ? [
            <h6>{t('map.impostors')}</h6>,
            <dl className="BouncerMap-kv">
              <dt>{t('map.fake')}</dt>
              <dd>{count(row.fake)}</dd>
              <dt>{t('map.datacentre')}</dt>
              <dd>{count(row.datacentre)}</dd>
            </dl>,
          ]
        : null,
    ];
  }

  /** The country's busiest crawlers, its hours of day and its last 14 days, loaded when it's picked. */
  details(d: Dossier) {
    const hours = (values: number[], color: string) => {
      const max = Math.max(1, ...values);

      return values.map((v, h) => (
        <i
          title={String(h).padStart(2, '0') + ':00 UTC'}
          style={{ background: `color-mix(in oklab, ${color} ${Math.round(10 + (v / max) * 90)}%, var(--bm-surface))` }}
        />
      ));
    };
    const top = Math.max(1, ...d.trend);

    return [
      d.bots.length
        ? [
            <h6>{t('map.busiest')}</h6>,
            <dl className="BouncerMap-kv">
              {d.bots.map((b) => [
                <dt>
                  {b.name} {b.ai ? <span className="BouncerMap-tag">{t('map.ai_tag')}</span> : null}
                </dt>,
                <dd>{count(b.hits)}</dd>,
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
          <i style={{ height: Math.max(4, (v / top) * 100) + '%' }} />
        ))}
      </div>,
    ];
  }
}
