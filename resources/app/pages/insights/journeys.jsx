// Insights › Customer journeys: headline numbers, routes to a first order, where buyers started
// and finished, and shoppers by group with a strip of their visits.
import { Fragment, useState } from 'react';
import { ago } from '../../components/ui.jsx';
import { appUrl, route, useRouter, useUrl, withQuery } from '../../router.jsx';
import { DataTable, Delta, InsightsPage, QueryTabs, fmt, format } from './_shell.jsx';

const pill = (c, colors) => <span className="in-pill" style={{ background: colors[c] || '#9a9a9a' }}>{c}</span>;

export default function Journeys(props) {
  const { summary, routes, startFinish, segments, segment, q, list, channels, currency, period } = props;
  const { visit } = useRouter();
  const url = useUrl();
  const [search, setSearch] = useState(q || '');
  const open = (row) => appUrl(route('app.insights.journey', { visitor: row.visitor }));
  const k = summary ? [
    ['Shoppers', 'shoppers', 'int'], ['Bought', 'buyers', 'int'], ['Bought again', 'repeat', 'int'],
    ['Visits before first order', 'visits_to_order', 'num', true], ['Days to first order', 'days_to_order', 'num', true],
  ] : [];
  return (
    <InsightsPage title="Customer journeys" props={props}>
      <div className="in-stack">
        <s-section>
          <p className="in-muted" style={{ marginTop: 0 }}>Every shopper's visits, from the first click to their latest order.</p>
          <div className="in-kpis">
            {k.map(([label, key, kind, inverse]) => (
              <div className="in-kpi" key={key} style={{ cursor: 'default' }}>
                <div className="l">{label}</div>
                <div className="v">{format(kind, summary.now[key])}{key === 'repeat' && summary.now.buyers ? <span className="in-muted" style={{ fontSize: 14 }}> · {fmt.pct(summary.now.repeat_rate)}</span> : null}</div>
                {period.compare && <div className="d"><Delta now={summary.now[key]} prev={summary.prev[key]} inverse={inverse} /></div>}
              </div>
            ))}
          </div>
        </s-section>

        <div className="in-grid2">
          <s-section heading="Common routes to a first order">
            <p className="in-muted in-small" style={{ marginTop: 0 }}>How buyers came, visit by visit (repeated channels count once).</p>
            {!routes.length ? <p className="in-muted in-small">No first orders in this period yet.</p> : routes.map((r, i) => (
              <div key={i} style={{ display: 'flex', alignItems: 'center', flexWrap: 'wrap', gap: 4, padding: '8px 0', borderTop: i ? '1px solid #f1f1f1' : 0 }}>
                {r.route.map((c, j) => <Fragment key={j}>{j > 0 && <span className="in-arr">→</span>}{pill(c, channels)}</Fragment>)}
                <span className="in-arr">→</span><span className="in-pill" style={{ background: '#047b5d' }}>Order</span>
                <span style={{ flex: 1 }} /><b className="in-small">{r.buyers} {r.buyers === 1 ? 'buyer' : 'buyers'}</b><span className="in-muted in-small"> · {r.days} days</span>
              </div>
            ))}
          </s-section>
          <s-section heading="Where buyers started and finished">
            <p className="in-muted in-small" style={{ marginTop: 0 }}>The channel of each buyer's first visit, and of the visit they ordered in.</p>
            <DataTable first="Channel" rows={startFinish} colors={channels} currency={currency} empty="No first orders in this period yet."
              columns={[{ key: 'first', label: 'First visit', format: 'int' }, { key: 'last', label: 'Ordering visit', format: 'int' }, { key: 'revenue', label: 'First orders', format: 'money' }]} />
          </s-section>
        </div>

        <s-section heading="Shoppers">
          <QueryTabs param="segment" current={segment} tabs={segments.map((s) => ({ key: s.key, label: `${s.label} · ${fmt.int(s.count)}` }))} />
          <form onSubmit={(e) => { e.preventDefault(); visit(appUrl(withQuery(url, { q: search || null, page: null }))); }} style={{ display: 'flex', gap: 8, maxWidth: 420, marginBottom: 10 }}>
            <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Customer number or order number" aria-label="Find a shopper"
              style={{ flex: 1, padding: '6px 9px', border: '1px solid #8a8a8a', borderRadius: 8, font: 'inherit' }} />
            <s-button type="submit">Find</s-button>
          </form>
          {!list.rows.length ? <p className="in-muted in-small">No shoppers in this group for these dates.</p> : (
            <div style={{ overflowX: 'auto' }}>
              <table className="in-table">
                <thead><tr><th>Shopper</th><th style={{ textAlign: 'left' }}>Visits (colour: how they came · $: order)</th><th>Orders</th><th>Revenue</th><th>To first order</th><th>Last active</th></tr></thead>
                <tbody>
                  {list.rows.map((r) => (
                    <tr key={r.visitor}>
                      <td>
                        <a href={open(r)}><b>{r.name || (r.customer ? `Customer ${r.customer}` : `Visitor ${r.visitor.slice(0, 8)}`)}</b></a>
                        {r.name && <div className="in-muted in-small">Customer {r.customer}</div>}
                        {r.tags.length > 0 && <div>{r.tags.map((t) => <span key={t} className="in-tag" style={{ marginLeft: 0, marginRight: 4 }}>{t}</span>)}</div>}
                      </td>
                      <td style={{ textAlign: 'left' }}>
                        <span style={{ display: 'inline-flex', gap: 3, alignItems: 'center', flexWrap: 'wrap' }}>
                          {r.strip.map((s, i) => (
                            <Fragment key={i}>
                              <span title={`${s.channel} · ${new Date(s.at).toLocaleDateString()}`} style={{ width: 12, height: 12, borderRadius: '50%', background: channels[s.channel] || '#9a9a9a', display: 'inline-block' }} />
                              {s.order && <span title="Order" style={{ width: 14, height: 14, borderRadius: 3, background: '#047b5d', color: '#fff', fontSize: 9, display: 'inline-grid', placeItems: 'center' }}>$</span>}
                            </Fragment>
                          ))}
                          {r.visits > r.strip.length && <span className="in-muted in-small">+{r.visits - r.strip.length}</span>}
                        </span>
                      </td>
                      <td>{fmt.int(r.orders)}</td>
                      <td>{r.orders ? format('money', r.revenue, currency) : '—'}</td>
                      <td>{r.to_first === null ? '—' : r.to_first < 0.1 ? 'same visit' : `${r.to_first} days`}</td>
                      <td>{ago(r.last)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          {list.pages > 1 && (
            <div style={{ display: 'flex', gap: 8, alignItems: 'center', marginTop: 10 }}>
              {list.page > 1 && <s-button href={appUrl(withQuery(url, { page: list.page - 1 }))}>Previous</s-button>}
              <span className="in-muted in-small">Page {list.page} of {list.pages} · {fmt.int(list.total)} shoppers</span>
              {list.page < list.pages && <s-button href={appUrl(withQuery(url, { page: list.page + 1 }))}>Next</s-button>}
            </div>
          )}
          <div className="in-legend">{Object.entries(channels).map(([c, col]) => <span key={c}><i style={{ background: col, height: 10, width: 10, borderRadius: '50%' }} />{c}</span>)}</div>
          <p className="in-muted in-small" style={{ marginBottom: 0 }}>Growvia keeps only Shopify's anonymous visitor id and, once they sign in or buy, the customer number. Names are read from Shopify when the page opens, if Growvia is allowed to see them.</p>
        </s-section>
      </div>
    </InsightsPage>
  );
}
