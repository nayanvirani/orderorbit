// Insights › Customer journeys › one shopper: facts, a timeline of visits and orders, each visit
// with what happened, how they found you, what they looked at and what Growvia did.
import { useState } from 'react';
import { money } from '../../components/ui.jsx';
import { appUrl, route, useShared } from '../../router.jsx';
import { InsightsPage, fmt } from './_shell.jsx';

const ICON = { order: '$', automation: '⚙', offer: '★', page: '·', product: '◆', search: '⌕', cart: '🛒' };
const BG = { order: '#047b5d', automation: '#e3f1fd', offer: '#eeebff', cart: '#fde7c2', search: '#f1f1f1', page: '#f1f1f1', product: '#f1f1f1' };
const KINDS = { page: 'Pages', product: 'Products', search: 'Searches', cart: 'Cart and checkout', offer: 'Growvia offers', automation: 'Automations', order: 'Orders' };
const when = (v) => new Date(v).toLocaleString('en-US', { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZone: 'UTC' });
const time = (v) => new Date(v).toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: 'UTC' });
const day = (v) => new Date(v).toLocaleDateString('en-US', { month: 'short', day: 'numeric', timeZone: 'UTC' });
const dur = (s) => (s >= 3600 ? `${Math.floor(s / 3600)} h ${Math.round((s % 3600) / 60)} min` : s >= 60 ? `${Math.round(s / 60)} min` : `${s}s`);

const CSS = `
.jy-who{display:flex;gap:12px;align-items:center}.jy-av{width:44px;height:44px;border-radius:50%;background:#eeebff;color:#5b45f0;display:grid;place-items:center;font-weight:700}
.jy-facts{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));border:1px solid #e3e3e3;border-radius:10px;overflow:hidden;margin-top:14px}
.jy-facts div{padding:10px 12px;border-right:1px solid #e3e3e3;border-bottom:1px solid #e3e3e3}.jy-facts span{display:block;font-size:12px;color:#616161}.jy-facts b{font-size:15px}
@media(max-width:900px){.jy-facts{grid-template-columns:repeat(2,minmax(0,1fr))}}
.jy-tl{position:relative;height:84px;margin:6px 8px 0}.jy-axis{position:absolute;left:0;right:0;top:40px;height:2px;background:#e3e3e3}
.jy-ev{position:absolute;top:32px;width:18px;height:18px;border-radius:50%;border:3px solid #fff;box-shadow:0 0 0 1px #ddd;transform:translateX(-50%);cursor:pointer;padding:0}
.jy-ord{top:28px;width:24px;height:24px;border-radius:7px;background:#047b5d;color:#fff;font-size:12px;display:grid;place-items:center;box-shadow:none;border:0}
.jy-lab{position:absolute;top:62px;font-size:11px;color:#616161;transform:translateX(-50%);white-space:nowrap}.jy-lab.up{top:8px}
.jy-visit{border:1px solid #e3e3e3;border-radius:10px;margin-bottom:10px;overflow:hidden;background:#fff}
.jy-visit summary{list-style:none;display:flex;gap:10px;align-items:center;padding:10px 12px;cursor:pointer}.jy-visit summary::-webkit-details-marker{display:none}
.jy-visit[open] summary{background:#fafafa;border-bottom:1px solid #e3e3e3}.jy-meta{color:#616161;font-size:12.5px}
.jy-visit ul{list-style:none;margin:0;padding:8px 12px 10px}.jy-visit li{display:grid;grid-template-columns:44px 22px 1fr;gap:6px;align-items:start;padding:4px 0;font-size:13px}
.jy-visit li .t{color:#8a8a8a;font-size:12px;padding-top:2px}.jy-visit li .i{width:20px;height:20px;border-radius:50%;display:grid;place-items:center;font-size:11px}
.jy-kinds{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:10px}.jy-kinds label{font-size:12.5px;display:flex;gap:4px;align-items:center;background:#f6f6f6;border-radius:999px;padding:3px 9px}
.jy-row{display:flex;gap:10px;align-items:center;padding:7px 0;border-top:1px solid #f1f1f1;font-size:13px}.jy-row:first-child{border-top:0}
`;

export default function Journey(props) {
  const { adminUrl } = useShared();
  const { journey: j, experiences, currency: storeCurrency } = props;
  const f = j.facts;
  const currency = f.currency || storeCurrency;
  const [kinds, setKinds] = useState(Object.keys(KINDS));
  const [showAll, setShowAll] = useState(j.visits.length <= 8);
  const [open, setOpen] = useState(() => {
    const ordered = j.visits.filter((v) => v.orders > 0).map((v) => v.n);
    return ordered.length ? [ordered[0]] : [j.visits[j.visits.length - 1].n];
  });
  const name = j.name || (j.customer ? `Customer ${j.customer}` : `Visitor ${j.visitor.slice(0, 8)}`);
  const initials = name.split(/\s+/).map((w) => w[0]).join('').slice(0, 2).toUpperCase();
  const t0 = new Date(j.timeline.from).getTime();
  const span = Math.max(3600e3, new Date(j.timeline.to).getTime() - t0);
  const pos = (at) => `${(2 + ((new Date(at).getTime() - t0) / span) * 96).toFixed(2)}%`;
  const visits = showAll ? j.visits : j.visits.slice(-8);
  const jump = (n) => { setShowAll(true); setOpen((o) => [...new Set([...o, n])]); setTimeout(() => document.getElementById(`visit-${n}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' }), 50); };
  const offerName = (h) => experiences[h]?.name || h;
  const repeat = f.orders > 1;

  return (
    <InsightsPage title={name} props={{ ...props, locked: false }} back={route('app.insights.journeys')} backLabel="Customer journeys" hideBar>
      <style>{CSS}</style>
      <div className="in-stack">
        <s-section>
          <div className="jy-who">
            <div className="jy-av">{initials || '?'}</div>
            <div>
              <b style={{ fontSize: 16 }}>{name}</b>{repeat && <span className="in-tag">Repeat</span>}{f.orders === 0 && <span className="in-tag">Hasn't ordered</span>}
              <div className="in-muted in-small">
                {[j.customer && j.name ? `Customer ${j.customer}` : null, f.country, f.devices.join(' and '), j.visitors.length > 1 ? `${j.visitors.length} browsers` : null].filter(Boolean).join(' · ')}
                {j.customer && <> · <s-link href={`${adminUrl}/customers/${j.customer}`} target="_top">Open in Shopify</s-link></>}
              </div>
            </div>
          </div>
          <div className="jy-facts">
            {[
              ['First seen', `${day(f.first_seen)} · ${f.first_channel}`],
              ['First order', f.first_order ? `${day(f.first_order)} · ${f.days_to_order < 0.1 ? 'same visit' : `${f.days_to_order} days`}, ${f.visits_to_order} ${f.visits_to_order === 1 ? 'visit' : 'visits'}` : 'Not yet'],
              ['Orders', fmt.int(f.orders)],
              ['Revenue', f.orders ? f.order_values.map((v) => money(v, currency)).join(' + ') : '—'],
              ['Visits', fmt.int(f.visits)],
              ['Pages viewed', fmt.int(f.pages)],
              ['Time on store', dur(f.seconds)],
              ['Growvia offers', `${f.offers_taken} taken of ${f.offers_seen} seen`],
            ].map(([l, v]) => <div key={l}><span>{l}</span><b>{v}</b></div>)}
          </div>
        </s-section>

        <s-section heading="Timeline">
          <p className="in-muted in-small" style={{ marginTop: 0 }}>{day(j.timeline.from)} to {day(j.timeline.to)} · click a dot to open that visit</p>
          <div className="jy-tl">
            <div className="jy-axis" />
            {j.timeline.visits.map((v) => <button type="button" key={`v${v.n}`} className="jy-ev" style={{ left: pos(v.at), background: v.color }} title={`Visit ${v.n} · ${v.channel} · ${when(v.at)}`} onClick={() => jump(v.n)} aria-label={`Visit ${v.n}`} />)}
            {j.timeline.orders.map((o) => <span key={`o${o.n}`} className="jy-ev jy-ord" style={{ left: pos(o.at) }} title={`Order ${o.n} · ${money(o.value, currency)} · ${when(o.at)}`}>$</span>)}
            <span className="jy-lab" style={{ left: '2%' }}>{day(j.timeline.from)}</span>
            {j.timeline.orders.map((o, i) => <span key={`l${o.n}`} className={`jy-lab ${i % 2 ? '' : 'up'}`} style={{ left: pos(o.at) }}>{day(o.at)} · {money(o.value, currency)}</span>)}
            <span className="jy-lab" style={{ left: '98%' }}>{day(j.timeline.to)}</span>
          </div>
          <div className="in-legend">{[...new Set(j.timeline.visits.map((v) => v.channel))].map((c) => <span key={c}><i style={{ background: j.channels[c] || '#9a9a9a', height: 10, width: 10, borderRadius: '50%' }} />{c}</span>)}<span><i style={{ background: '#047b5d', height: 10, width: 10 }} />Order</span></div>
        </s-section>

        <div className="in-grid3">
          <s-section heading="Visits">
            <div className="jy-kinds">
              {Object.entries(KINDS).map(([k, l]) => (
                <label key={k}><input type="checkbox" checked={kinds.includes(k)} onChange={(e) => setKinds((ks) => (e.target.checked ? [...ks, k] : ks.filter((x) => x !== k)))} /> {l}</label>
              ))}
            </div>
            {!showAll && <p><s-button onClick={() => setShowAll(true)}>Show the {j.visits.length - 8} earlier visits</s-button></p>}
            {visits.map((v) => (
              <details key={v.n} id={`visit-${v.n}`} className="jy-visit" open={open.includes(v.n)} onToggle={(e) => setOpen((o) => (e.target.open ? [...new Set([...o, v.n])] : o.filter((x) => x !== v.n)))}>
                <summary>
                  <span style={{ width: 12, height: 12, borderRadius: '50%', background: v.color, flex: 'none' }} />
                  <div style={{ flex: 1, minWidth: 0 }}>
                    <b>Visit {v.n} · {v.channel}</b>{v.orders > 0 && <span className="in-tag" style={{ background: '#e0f5ee', color: '#047b5d' }}>Ordered {money(v.revenue, currency)}</span>}
                    <div className="jy-meta">{v.from}</div>
                  </div>
                  <div className="jy-meta" style={{ textAlign: 'right', flex: 'none' }}>{when(v.started)}<br />{[v.device, v.browser, dur(v.duration), `${v.pages} ${v.pages === 1 ? 'page' : 'pages'}`].filter(Boolean).join(' · ')}</div>
                </summary>
                <ul>
                  {v.events.filter((e) => kinds.includes(e.kind)).map((e, i) => (
                    <li key={i}>
                      <span className="t">{time(e.at)}</span>
                      <span className="i" style={{ background: BG[e.kind], color: e.kind === 'order' ? '#fff' : '#303030' }} aria-hidden="true">{ICON[e.kind]}</span>
                      <span>
                        {e.kind === 'order' ? <b>{e.text}</b> : e.text}
                        {e.experience && <span className="in-muted"> · {offerName(e.experience)}</span>}
                        {e.value ? <span className="in-muted"> · {money(e.value, currency)}</span> : null}
                        {e.run && <> · <s-link href={appUrl(route('app.automation.runs.show', { run: e.run }))}>Run #{e.run}</s-link></>}
                      </span>
                    </li>
                  ))}
                  {!v.events.some((e) => kinds.includes(e.kind)) && <li><span /><span /><span className="in-muted">Nothing of the chosen kinds.</span></li>}
                </ul>
              </details>
            ))}
            {j.automations.length > 0 && kinds.includes('automation') && (
              <details className="jy-visit">
                <summary><span style={{ width: 12, height: 12, borderRadius: '50%', background: '#2c6ecb' }} /><b>Automations outside a visit</b><span className="jy-meta">· {j.automations.length}</span></summary>
                <ul>{j.automations.map((e, i) => <li key={i}><span className="t">{day(e.at)}</span><span className="i" style={{ background: BG.automation }}>⚙</span><span>{e.text}{e.run && <> · <s-link href={appUrl(route('app.automation.runs.show', { run: e.run }))}>Run #{e.run}</s-link></>}</span></li>)}</ul>
              </details>
            )}
            <p className="in-muted in-small" style={{ marginBottom: 0 }}>Times in UTC.</p>
          </s-section>

          <div className="in-stack" style={{ alignContent: 'start' }}>
            <s-section heading="How they found you">
              <div className="in-def">
                <div><b>First visit:</b> {j.found.first_channel} · {j.found.first}</div>
                {j.found.ordering && <div style={{ marginTop: 4 }}><b>Ordering visit:</b> {j.found.ordering_channel} · {j.found.ordering}</div>}
                {Object.keys(j.found.credit).length > 0 && <div style={{ marginTop: 4 }}><b>Visits before the first order:</b> {Object.entries(j.found.credit).map(([c, p]) => `${c} ${p}%`).join(' · ')}</div>}
              </div>
            </s-section>
            <s-section heading="Interested in">
              {!j.interests.length ? <p className="in-muted in-small">No product views recorded.</p> : j.interests.map((p) => (
                <div className="jy-row" key={p.product}><span style={{ flex: 1 }}>{p.title}</span><span className="in-muted">{p.views} {p.views === 1 ? 'view' : 'views'}</span>{p.state && <span className="in-tag">{p.state}</span>}</div>
              ))}
            </s-section>
            {j.searches.length > 0 && (
              <s-section heading="Searches"><p style={{ margin: 0 }}>{j.searches.map((s) => `"${s}"`).join(' · ')}</p></s-section>
            )}
            <s-section heading="Growvia">
              {!j.growvia.offers.length && !j.growvia.runs.length ? <p className="in-muted in-small">No Growvia offers or automations for this shopper.</p> : (
                <>
                  {j.growvia.offers.map((o) => <div className="jy-row" key={o.handle}><span style={{ flex: 1 }}>{offerName(o.handle)}</span><span className="in-muted">{o.taken ? 'taken' : o.seen ? 'seen' : 'shown'}</span></div>)}
                  {j.growvia.runs.length > 0 && <p className="in-small">Automations: {j.growvia.runs.map((r, i) => <span key={r}>{i > 0 && ', '}<s-link href={appUrl(route('app.automation.runs.show', { run: r }))}>Run #{r}</s-link></span>)}</p>}
                </>
              )}
            </s-section>
          </div>
        </div>
      </div>
    </InsightsPage>
  );
}
