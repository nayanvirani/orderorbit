// Insights reports: the bar every report shares (date range, compare, filters, export), the
// chart, the table and number formats.
import { useState } from 'react';
import { ago, money, Page, Upgrade } from '../../components/ui.jsx';
import { appUrl, download, useRouter, useUrl, withQuery } from '../../router.jsx';

export const CSS = `
.in-bar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 6px}
.in-seg{display:inline-flex;border:1px solid #c9c9c9;border-radius:8px;overflow:hidden;background:#fff}
.in-seg button,.in-seg a{border:0;background:#fff;padding:6px 10px;font:inherit;font-size:13px;cursor:pointer;color:#303030;text-decoration:none;white-space:nowrap}
.in-seg .on{background:#303030;color:#fff}
.in-chk{display:inline-flex;gap:6px;align-items:center;font-size:13px}
.in-chip{display:inline-flex;gap:6px;align-items:center;background:#f1f1f1;border-radius:999px;padding:3px 6px 3px 10px;font-size:12.5px}
.in-chip button{border:0;background:#e3e3e3;border-radius:50%;width:18px;height:18px;line-height:16px;cursor:pointer;font-size:12px;padding:0}
.in-add select{border:1px dashed #b5b5b5;border-radius:999px;padding:3px 8px;font:inherit;font-size:12.5px;background:#fff}
.in-dates input{padding:5px 7px;border:1px solid #c9c9c9;border-radius:8px;font:inherit;font-size:12.5px}
.in-fresh{color:#616161;font-size:12.5px;margin:0 0 12px}
.in-grid2{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:16px}.in-grid3{display:grid;grid-template-columns:minmax(0,2fr) minmax(0,1fr);gap:16px}
@media(max-width:1100px){.in-grid2,.in-grid3{grid-template-columns:1fr}}
.in-stack{display:grid;gap:16px}
.in-kpis{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));border:1px solid #e3e3e3;border-radius:10px;overflow:hidden;margin-bottom:12px}
@media(max-width:1100px){.in-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}}
.in-kpi{padding:11px 13px;border-right:1px solid #e3e3e3;border-bottom:1px solid #e3e3e3;cursor:pointer;position:relative;background:#fff;text-align:left;font:inherit;border-top:0;border-left:0}
.in-kpi.on{background:#f7f5ff}.in-kpi.on:after{content:"";position:absolute;left:0;right:0;top:0;height:3px;background:#5b45f0}
.in-kpi .l{font-size:12.5px;color:#616161}.in-kpi .v{font-size:21px;font-weight:650;margin:2px 0}.in-kpi .d{font-size:12px}
.in-up{color:#047b5d}.in-down{color:#8e1f0b}.in-muted{color:#616161}.in-small{font-size:12.5px}
.in-table{width:100%;border-collapse:collapse;font-size:13px}.in-table th,.in-table td{padding:8px 6px;border-bottom:1px solid #f1f1f1;text-align:right;white-space:nowrap}
.in-table th:first-child,.in-table td:first-child{text-align:left;white-space:normal;max-width:380px;overflow-wrap:anywhere}
.in-table th{color:#616161;font-weight:600;font-size:12px;cursor:pointer;user-select:none}.in-table th.s:after{content:" ↓"}.in-table th.s.asc:after{content:" ↑"}
.in-table tfoot td{font-weight:650;background:#fafafa}
.in-bar-cell{display:inline-block;height:6px;background:#a99cf7;border-radius:3px;vertical-align:middle;margin-left:6px}
.in-tag{display:inline-block;font-size:11px;padding:1px 6px;border-radius:999px;background:#f1f1f1;color:#616161;margin-left:6px}
.in-legend{display:flex;flex-wrap:wrap;gap:12px;font-size:12px;color:#616161;margin:6px 0 0}.in-legend i{display:inline-block;width:10px;height:3px;margin-right:5px;vertical-align:middle}
.in-tabs{display:flex;flex-wrap:wrap;gap:4px;margin-bottom:10px}.in-tabs a{background:#f1f1f1;border-radius:8px;padding:5px 10px;font-size:12.5px;color:#303030;text-decoration:none}.in-tabs a.on{background:#303030;color:#fff}
.in-dot{width:8px;height:8px;border-radius:50%;background:#1a9e6a;display:inline-block;animation:inp 1.6s infinite}@keyframes inp{50%{opacity:.3}}
.in-funnel{display:grid;gap:8px}.in-fstep{display:grid;grid-template-columns:160px 1fr 120px;gap:10px;align-items:center;font-size:13px}
.in-fbar{height:26px;background:#5b45f0;border-radius:6px;color:#fff;font-size:12px;padding:4px 8px;box-sizing:border-box;min-width:42px}
.in-def{background:#f6f6f6;border-radius:10px;padding:10px 12px;font-size:12.5px;color:#4a4a4a}
.in-find{display:flex;gap:10px;padding:10px 0;border-top:1px solid #f1f1f1;font-size:13px}.in-find:first-child{border-top:0}
.in-find .ic{width:28px;height:28px;border-radius:8px;background:#eeebff;display:grid;place-items:center;flex:none}
.in-split{display:flex;height:10px;border-radius:5px;overflow:hidden;background:#eee;margin:4px 0}
.in-pill{display:inline-block;border-radius:999px;padding:2px 9px;font-size:12px;color:#fff;white-space:nowrap}
.in-arr{color:#8a8a8a;margin:0 4px}
@media(max-width:700px){.in-fstep{grid-template-columns:110px 1fr 70px}}
`;

export const fmt = {
  int: (v) => (v === null || v === undefined ? '—' : new Intl.NumberFormat().format(v)),
  num: (v) => (v === null || v === undefined ? '—' : new Intl.NumberFormat(undefined, { maximumFractionDigits: 2 }).format(v)),
  pct: (v) => (v === null || v === undefined ? '—' : `${Number(v).toFixed(1)}%`),
  secs: (v) => (v === null || v === undefined ? '—' : v >= 60 ? `${Math.floor(v / 60)}m ${Math.round(v % 60)}s` : `${Math.round(v)}s`),
  text: (v) => v ?? '—',
};
export const format = (kind, v, currency) => (kind === 'money' ? money(v, currency) : (fmt[kind] || fmt.text)(v));

/** Change against the previous period: ▲ 12.3% (green when it's good). */
export function Delta({ now, prev, inverse }) {
  if (!prev) return <span className="in-muted">—</span>;
  const d = ((now - prev) / Math.abs(prev)) * 100;
  if (!isFinite(d)) return <span className="in-muted">—</span>;
  const good = inverse ? d < 0 : d > 0;
  return <span className={Math.abs(d) < 0.05 ? 'in-muted' : good ? 'in-up' : 'in-down'}>{d > 0 ? '▲' : d < 0 ? '▼' : ''} {Math.abs(d).toFixed(1)}%</span>;
}

const FILTER_LABELS = { device: 'Device', country: 'Country', channel: 'Channel', source: 'Source', campaign: 'Campaign' };

/** The page: heading, shared bar, freshness line and (for plans without it) the upgrade banner. */
export function InsightsPage({ title, props, children, back, backLabel, exportable, hideBar }) {
  const { period, locked, lockedFeature, freshest, docsUrl } = props;
  return (
    <Page heading={title} back={back} backLabel={backLabel}>
      <style>{CSS}</style>
      {!hideBar && <Bar period={period} options={props.filterOptions} exportable={exportable && !locked} />}
      {!hideBar && <p className="in-fresh">
        {period.from === period.to ? period.from : `${period.from} to ${period.to}`}{period.compare ? ` · compared with ${period.prevFrom} to ${period.prevTo}` : ''} · data as of {freshest ? ago(freshest) : 'no events yet'} · shoppers who allow analytics · days in {period.tz || 'UTC'} · <a href={docsUrl} target="_blank" rel="noreferrer">How it's counted</a>
      </p>}
      {locked && <div style={{ marginBottom: 16 }}><Upgrade feature={lockedFeature}>Your store's visits are already being recorded, so this report is full from the day you upgrade.</Upgrade></div>}
      {!locked && children}
    </Page>
  );
}

function Bar({ period, options = {}, exportable }) {
  const url = useUrl();
  const { visit } = useRouter();
  const [custom, setCustom] = useState({ from: period.from, to: period.to });
  const [showCustom, setShowCustom] = useState(period.range === 'custom');
  const go = (params) => visit(appUrl(withQuery(url, { page: null, ...params })));
  const filters = period.filters || {};
  const setFilter = (key, value) => {
    const u = new URL(url, window.location.origin);
    [...u.searchParams.keys()].filter((k) => k.startsWith('f[')).forEach((k) => u.searchParams.delete(k));
    Object.entries({ ...filters, [key]: value }).forEach(([k, v]) => v && u.searchParams.set(`f[${k}]`, v));
    u.searchParams.delete('page');
    visit(appUrl(u.pathname + u.search));
  };
  const name = (key, value) => ((options[key] || []).find((o) => o.value === value) || {}).label || value;
  const unused = Object.keys(FILTER_LABELS).filter((k) => !filters[k] && (options[k] || []).length);
  return (
    <div className="in-bar">
      <div className="in-seg" role="group" aria-label="Date range">
        {Object.entries(period.ranges).map(([k, label]) => (
          <button key={k} type="button" className={period.range === k ? 'on' : ''} onClick={() => (k === 'custom' ? setShowCustom(true) : go({ range: k, from: null, to: null }))}>{label}</button>
        ))}
      </div>
      {showCustom && (
        <span className="in-dates">
          <input type="date" value={custom.from} max={custom.to} onChange={(e) => setCustom({ ...custom, from: e.target.value })} aria-label="From" />
          {' – '}
          <input type="date" value={custom.to} onChange={(e) => setCustom({ ...custom, to: e.target.value })} aria-label="To" />
          {' '}<s-button onClick={() => go({ range: 'custom', ...custom })}>Apply</s-button>
        </span>
      )}
      <label className="in-chk"><input type="checkbox" checked={period.compare} onChange={(e) => go({ compare: e.target.checked ? null : '0' })} /> Compare to previous period</label>
      {Object.entries(filters).map(([k, v]) => (
        <span key={k} className="in-chip"><b>{FILTER_LABELS[k]}:</b> {k === 'country' ? name(k, v) : name(k, v)}<button type="button" aria-label={`Remove ${FILTER_LABELS[k]} filter`} onClick={() => setFilter(k, null)}>×</button></span>
      ))}
      {unused.length > 0 && (
        <span className="in-add">
          <select value="" aria-label="Add filter" onChange={(e) => { const [k, v] = e.target.value.split('::'); if (k) setFilter(k, v); }}>
            <option value="">+ Add filter</option>
            {unused.map((k) => (
              <optgroup key={k} label={FILTER_LABELS[k]}>
                {options[k].map((o) => <option key={o.value} value={`${k}::${o.value}`}>{o.label}</option>)}
              </optgroup>
            ))}
          </select>
        </span>
      )}
      <span style={{ flex: 1 }} />
      {exportable && <s-button variant="tertiary" onClick={() => download(withQuery(url, { export: 'csv' }))}>Export CSV</s-button>}
    </div>
  );
}

/** A line chart of one series, with the previous period dashed. */
export function LineChart({ days, values, prev, kind = 'int', currency, label, height = 220 }) {
  const W = 760, H = height, L = 46, R = 10, T = 10, B = 24;
  const all = [...values, ...(prev || [])].filter((v) => v !== null && v !== undefined);
  const max = Math.max(1, ...all) * 1.1;
  const x = (i) => L + (values.length < 2 ? (W - L - R) / 2 : (i * (W - L - R)) / (values.length - 1));
  const y = (v) => T + (H - T - B) * (1 - v / max);
  const pts = (s) => s.map((v, i) => `${x(i).toFixed(1)},${y(v || 0).toFixed(1)}`).join(' ');
  const ticks = [0, 0.25, 0.5, 0.75, 1];
  const every = Math.max(1, Math.ceil(days.length / 6));
  const short = (d) => new Date(`${d}T00:00:00Z`).toLocaleDateString('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' });
  return (
    <div>
      <svg viewBox={`0 0 ${W} ${H}`} width="100%" role="img" aria-label={label}>
        {ticks.map((t) => (
          <g key={t}>
            <line x1={L} x2={W - R} y1={y(max * t / 1.1 * 1.1)} y2={y(max * t / 1.1 * 1.1)} stroke="#eee" />
            <text x={L - 6} y={y(max * t) + 3} fontSize="10" fill="#8a8a8a" textAnchor="end">{kind === 'money' ? money(Math.round(max * t), currency).replace(/\.00$/, '') : format(kind === 'pct' ? 'pct' : kind === 'secs' ? 'secs' : 'num', kind === 'num' || kind === 'int' ? Math.round(max * t) : max * t)}</text>
          </g>
        ))}
        {days.map((d, i) => (i % every === 0 || i === days.length - 1) && <text key={d} x={x(i)} y={H - 6} fontSize="10" fill="#8a8a8a" textAnchor="middle">{short(d)}</text>)}
        {prev && <polyline points={pts(prev)} fill="none" stroke="#a99cf7" strokeWidth="2" strokeDasharray="5 4" />}
        {values.length > 1 && <polygon points={`${x(0)},${y(0)} ${pts(values)} ${x(values.length - 1)},${y(0)}`} fill="#5b45f01f" />}
        <polyline points={pts(values)} fill="none" stroke="#5b45f0" strokeWidth="2.5" />
        {values.length === 1 && <circle cx={x(0)} cy={y(values[0] || 0)} r="4" fill="#5b45f0" />}
      </svg>
      <div className="in-legend"><span><i style={{ background: '#5b45f0' }} />This period</span>{prev && <span><i style={{ background: '#a99cf7' }} />Previous period</span>}</div>
    </div>
  );
}

/** Bars (e.g. visitors per minute). */
export function Bars({ values, height = 60 }) {
  const max = Math.max(1, ...values);
  const w = 100 / Math.max(1, values.length);
  return (
    <svg viewBox={`0 0 100 ${height}`} preserveAspectRatio="none" width="100%" height={height} aria-hidden="true">
      {values.map((v, i) => <rect key={i} x={i * w + 0.3} y={height - (v / max) * height} width={w - 0.6} height={(v / max) * height} fill="#5b45f0" rx="0.6" />)}
    </svg>
  );
}

/** A sortable table: first column is the row's label, the others are formatted numbers. */
export function DataTable({ first, columns, rows, totals, currency, link, colors, barColumn = 0, limit, empty = 'Nothing recorded in this period yet.' }) {
  const [sort, setSort] = useState({ key: null, asc: false });
  if (!rows || rows.length === 0) return <p className="in-muted in-small">{empty}</p>;
  const sorted = sort.key ? [...rows].sort((a, b) => ((a[sort.key] ?? -Infinity) > (b[sort.key] ?? -Infinity) ? 1 : -1) * (sort.asc ? 1 : -1)) : rows;
  const shown = limit ? sorted.slice(0, limit) : sorted;
  const barKey = columns[barColumn]?.key;
  const max = Math.max(1, ...rows.map((r) => r[barKey] || 0));
  const click = (key) => setSort((s) => ({ key, asc: s.key === key ? !s.asc : false }));
  return (
    <div style={{ overflowX: 'auto' }}>
      <table className="in-table">
        <thead><tr>
          <th>{first}</th>
          {columns.map((c, i) => <th key={c.key} className={(sort.key === c.key || (!sort.key && i === barColumn)) ? `s ${sort.asc ? 'asc' : ''}` : ''} onClick={() => click(c.key)}>{c.label}</th>)}
        </tr></thead>
        <tbody>
          {shown.map((r, ri) => (
            <tr key={r.key ?? ri}>
              <td>
                {colors && colors[r.label] && <span style={{ display: 'inline-block', width: 9, height: 9, borderRadius: '50%', background: colors[r.label], marginRight: 6 }} />}
                {link ? <a href={link(r)}>{r.label}</a> : r.label}
                {r.path && r.path !== r.label && <span className="in-tag">{r.path}</span>}
              </td>
              {columns.map((c) => (
                <td key={c.key}>{format(c.format, r[c.key], currency)}{c.key === barKey && <span className="in-bar-cell" style={{ width: `${Math.round(((r[c.key] || 0) / max) * 56)}px` }} />}</td>
              ))}
            </tr>
          ))}
        </tbody>
        {totals && <tfoot><tr><td>Total</td>{columns.map((c) => <td key={c.key}>{format(c.format, totals[c.key], currency)}</td>)}</tr></tfoot>}
      </table>
    </div>
  );
}

/** Tabs that change a query parameter. */
export function QueryTabs({ tabs, current, param = 'tab' }) {
  const url = useUrl();
  return (
    <nav className="in-tabs">
      {tabs.map((t) => <a key={t.key ?? 'all'} href={appUrl(withQuery(url, { [param]: t.key, page: null }))} className={current === t.key ? 'on' : ''}>{t.label}</a>)}
    </nav>
  );
}

/** Purchase steps as bars. */
export function Funnel({ steps, showLeft }) {
  const top = Math.max(1, steps[0]?.count || 0);
  return (
    <div className="in-funnel">
      {steps.map((s) => (
        <div className="in-fstep" key={s.key}>
          <span>{s.label}</span>
          <div><div className="in-fbar" style={{ width: `${Math.max(4, (s.count / top) * 100)}%` }}>{fmt.int(s.count)}</div></div>
          <span>{fmt.pct(s.share)}{showLeft && s.left !== null && <><br /><span className="in-down in-small">{fmt.pct(s.left)} left</span></>}</span>
        </div>
      ))}
    </div>
  );
}
