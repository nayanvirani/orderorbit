// Automation › Order progress: one tracker for the store, shown on every order's page in customer
// accounts. The days from order to shipping are split between the merchant's steps and counted
// from each order's date; a fulfilled, shipped or delivered order shows every step done.
import { useMemo, useState } from 'react';
import { Page } from '../../components/ui.jsx';
import { route, useRouter, useShared } from '../../router.jsx';

const CSS = `
.op-grid{display:grid;grid-template-columns:minmax(0,1.1fr) minmax(0,1fr);gap:16px;align-items:start}
@media(max-width:1000px){.op-grid{grid-template-columns:1fr}}
.op-card{background:#fff;border:1px solid var(--p-color-border,#e3e3e3);border-radius:12px;padding:16px 18px;margin-bottom:16px}
.op-card h2{font-size:15px;margin:0 0 4px}.op-hint{color:#616161;font-size:13px;margin:0 0 12px}
.op-row{display:flex;gap:12px;flex-wrap:wrap}.op-row>label{flex:1;min-width:160px}
.op-card label.f{display:grid;gap:4px;font-weight:600;font-size:13px;margin-bottom:12px}
.op-card input[type=text],.op-card input[type=number],.op-card input[type=date],.op-card select{padding:7px 9px;border:1px solid #8a8a8a;border-radius:8px;font:inherit;width:100%;background:#fff}
.op-table{width:100%;border-collapse:collapse}.op-table th,.op-table td{text-align:left;padding:6px 4px;border-bottom:1px solid #f1f1f1;font-size:13px;vertical-align:middle}.op-table th{color:#616161;font-weight:600}
.op-seg{display:inline-flex;border:1px solid #8a8a8a;border-radius:8px;overflow:hidden}.op-seg button{border:0;background:#fff;padding:6px 12px;font:inherit;cursor:pointer}.op-seg button[aria-pressed=true]{background:#303030;color:#fff}
.op-pill{display:inline-block;padding:2px 8px;border-radius:999px;font-size:12px;font-weight:600;background:#f1f1f1}
.op-note{background:#f7f7f7;border-radius:10px;padding:10px 12px;font-size:13px}
.op-err{color:#8e1f0b;font-size:13px;margin:4px 0 0}
.op-ca{background:#fff;border:1px solid #e5e5e5;border-radius:12px;padding:18px}
.op-ca h3{font-size:16px;margin:0 0 2px}.op-sub{color:#707070;font-size:13px;margin:0 0 12px}
.op-bar{height:8px;border-radius:4px;background:#ececec;overflow:hidden;margin:6px 0 10px}.op-bar i{display:block;height:100%;background:#303030;border-radius:4px}
.op-step{display:flex;gap:10px;align-items:flex-start;padding:7px 0}
.op-dot{width:22px;height:22px;border-radius:50%;border:2px solid #d0d0d0;display:grid;place-items:center;font-size:12px;font-weight:700;color:#9a9a9a;flex:none;background:#fff}
.op-step.done .op-dot{background:#303030;border-color:#303030;color:#fff}.op-step.now .op-dot{border-color:#303030;color:#303030;box-shadow:0 0 0 4px #ececec}
.op-step.now b{font-weight:700}.op-step span{display:block;color:#707070;font-size:12.5px}
.op-msg{background:#f6f6f6;border-radius:10px;padding:10px 12px;margin-top:10px;font-size:13.5px}
.op-today{display:flex;gap:10px;align-items:center;flex-wrap:wrap;font-size:13px;margin-bottom:12px;background:#fff8db;border:1px solid #f1e2a6;border-radius:8px;padding:8px 10px}
.op-today input,.op-today select{width:auto!important}
`;

const iso = (d) => d.toISOString().slice(0, 10);
const addDays = (date, n, business) => {
  const d = new Date(date);
  let left = n;
  while (left > 0) {
    d.setDate(d.getDate() + 1);
    if (!business || d.getDay() % 6) left -= 1;
  }
  return d;
};
const fmt = (d) => d.toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
const fill = (text, vars) => String(text || '').replace(/\{(\w+)\}/g, (m, k) => (vars[k] !== undefined ? vars[k] : m));

/** Days per step: split evenly (extra days to the first steps) or each step's own. */
function stepDays(s) {
  if (s.split === 'custom') return s.steps.map((x) => Math.max(1, Number(x.days) || 1));
  const n = Math.max(1, s.steps.length);
  const base = Math.floor(s.total_days / n);
  const extra = s.total_days % n;
  return s.steps.map((x, i) => Math.max(1, base + (i < extra ? 1 : 0)));
}

/** The tracker as the customer sees it (same rules as the customer account block). */
export function Preview({ s, placed, today, status }) {
  const business = s.counting === 'business';
  const days = stepDays(s);
  const start = new Date(`${placed}T12:00`);
  let cursor = start;
  const plan = s.steps.map((x, i) => {
    const from = addDays(cursor, 1, business);
    const to = addDays(cursor, days[i], business);
    cursor = to;
    return { name: x.name || `Step ${i + 1}`, from, to };
  });
  if (!plan.length) return null;
  const now = new Date(`${today}T12:00`);
  const shipped = status !== 'open';
  const last = plan[plan.length - 1];
  let active = plan.findIndex((p) => now <= p.to);
  const late = !shipped && active === -1;
  if (active === -1) active = plan.length - 1;
  const pct = shipped ? 100 : Math.min(late ? 96 : 100, Math.max(3, Math.round(((now - start) / (last.to - start)) * 100)));
  const L = s.labels;
  const on = (k) => L[k] && L[k].show;
  const t = (k, v = {}) => fill(L[k] && L[k].text, v);
  const next = active < plan.length - 1 ? plan[active + 1].name : t('last_next');
  const meta = [on('ordered') ? t('ordered', { date: fmt(start) }) : '', !shipped && on('ship_by') ? t('ship_by', { date: fmt(last.to) }) : ''].filter(Boolean).join(' · ');
  const heading = shipped ? (on('done') ? t('done') : '') : (on('current') ? t('current', { step: plan[active].name }) : '');
  let message = null;
  if (shipped) message = (on('done_message') || on('track')) ? <>{on('done_message') ? t('done_message') : ''} {on('track') ? <u>{t('track')}</u> : null}</> : null;
  else if (late) message = on('late') ? t('late') : null;
  else message = on('message') ? t('message', { step: plan[active].name, n: active + 1, total: plan.length, next }) : null;

  return (
    <div className="op-ca">
      {on('title') && <h3>{t('title')}</h3>}
      {meta && <p className="op-sub">{meta}</p>}
      {(heading || on('percent')) && <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 13 }}><b>{heading}</b><span>{on('percent') ? `${pct}%` : ''}</span></div>}
      {on('bar') && <div className="op-bar"><i style={{ width: `${pct}%` }} /></div>}
      {plan.map((p, i) => {
        const cls = shipped || i < active ? 'done' : i === active ? 'now' : '';
        return (
          <div key={i} className={`op-step ${cls}`}>
            <div className="op-dot">{cls === 'done' ? '✓' : i + 1}</div>
            <div><b>{p.name}</b>{on('dates') && <span>{fmt(p.from)} – {fmt(p.to)}</span>}</div>
          </div>
        );
      })}
      {message && <div className="op-msg">{message}</div>}
    </div>
  );
}

export default function OrderProgress({ settings, labelNames }) {
  const { submit } = useRouter();
  const { can } = useShared();
  const [s, setS] = useState(settings);
  const [errors, setErrors] = useState({});
  const [placed, setPlaced] = useState(() => iso(new Date(Date.now() - 6 * 864e5)));
  const [today, setToday] = useState(() => iso(new Date()));
  const [status, setStatus] = useState('open');
  const set = (k, v) => setS((x) => ({ ...x, [k]: v }));
  const setStep = (i, k, v) => setS((x) => ({ ...x, steps: x.steps.map((st, j) => (j === i ? { ...st, [k]: v } : st)) }));
  const setLabel = (k, part, v) => setS((x) => ({ ...x, labels: { ...x.labels, [k]: { ...x.labels[k], [part]: v } } }));
  const days = useMemo(() => stepDays(s), [s]);
  const readOnly = !can.manage_settings;

  const switchSplit = (split) => setS((x) => (split === 'custom' ? { ...x, split, steps: x.steps.map((st, i) => ({ ...st, days: stepDays(x)[i] })) } : { ...x, split }));
  const save = async () => {
    const total = s.split === 'custom' ? days.reduce((a, b) => a + b, 0) : Number(s.total_days);
    const r = await submit(route('app.automation.progress.save'), { ...s, total_days: total });
    setErrors(r.errors || {});
  };
  const err = (k) => errors[k] && <p className="op-err">{errors[k]}</p>;
  const total = s.split === 'custom' ? days.reduce((a, b) => a + b, 0) : s.total_days;

  return (
    <Page heading="Order progress" back={route('app.automation.index')} backLabel="Automation"
      primary={!readOnly && <s-button slot="primary-action" variant="primary" onClick={save}>Save</s-button>}>
      <style>{CSS}</style>
      <p className="op-hint">One tracker for your store. It shows on every order's page in customer accounts, worked out from that order's date. Add the Growvia block with block type <b>Order progress</b> to the Order status page in Shopify's customer accounts editor.</p>
      <div className="op-grid">
        <div>
          <div className="op-card">
            <label style={{ display: 'flex', gap: 8, alignItems: 'center', fontWeight: 600, marginBottom: 12 }}>
              <input type="checkbox" checked={s.active} disabled={readOnly} onChange={(e) => set('active', e.target.checked)} /> Show the tracker on customers' order pages
            </label>
            <div className="op-row">
              <label className="f">Days from order to shipping
                {s.split === 'custom'
                  ? <input type="number" value={total} disabled />
                  : <input type="number" min={1} max={365} value={s.total_days} disabled={readOnly} onChange={(e) => set('total_days', Math.max(1, Number(e.target.value) || 1))} />}
                {err('total_days')}
              </label>
              <label className="f">Count
                <select value={s.counting} disabled={readOnly} onChange={(e) => set('counting', e.target.value)}>
                  <option value="calendar">Every day</option><option value="business">Working days (skip Saturday and Sunday)</option>
                </select>
              </label>
            </div>
            <div className="f" style={{ marginBottom: 12 }}>
              <div style={{ fontWeight: 600, fontSize: 13, marginBottom: 4 }}>Split the days</div>
              <span className="op-seg" role="group" aria-label="Split the days">
                <button type="button" aria-pressed={s.split === 'auto'} disabled={readOnly} onClick={() => switchSplit('auto')}>Evenly between steps</button>
                <button type="button" aria-pressed={s.split === 'custom'} disabled={readOnly} onClick={() => switchSplit('custom')}>I'll set each step</button>
              </span>
            </div>
            <table className="op-table">
              <thead><tr><th style={{ width: 24 }}>#</th><th>Step name</th><th style={{ width: 90 }}>Days</th><th /></tr></thead>
              <tbody>
                {s.steps.map((st, i) => (
                  <tr key={i}>
                    <td>{i + 1}</td>
                    <td><input type="text" maxLength={40} value={st.name} disabled={readOnly} onChange={(e) => setStep(i, 'name', e.target.value)} aria-label={`Step ${i + 1} name`} />{err(`steps.${i}.name`)}</td>
                    <td>{s.split === 'custom'
                      ? <input type="number" min={1} max={365} value={st.days} disabled={readOnly} onChange={(e) => setStep(i, 'days', Math.max(1, Number(e.target.value) || 1))} aria-label={`Step ${i + 1} days`} />
                      : <span className="op-pill">{days[i]}</span>}</td>
                    <td>{!readOnly && s.steps.length > 1 && <s-button variant="tertiary" tone="critical" onClick={() => set('steps', s.steps.filter((_, j) => j !== i))}>Remove</s-button>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
            {err('steps')}
            <div style={{ display: 'flex', gap: 10, alignItems: 'center', marginTop: 10 }}>
              {!readOnly && s.steps.length < 10 && <s-button onClick={() => set('steps', [...s.steps, { name: '', days: 2 }])}>Add step</s-button>}
              <span className="op-hint" style={{ margin: 0 }}>{s.split === 'auto' ? `${s.total_days} days ÷ ${s.steps.length} steps. Extra days go to the first steps.` : `Steps add up to ${total} days.`}</span>
            </div>
            <div className="op-note" style={{ marginTop: 14 }}><b>Fulfilled or shipped means all done.</b> As soon as an order is fulfilled in Shopify (or shipped or delivered), every step shows ✓, the bar is full and the shipped text shows, whatever the dates say.</div>
          </div>

          <div className="op-card">
            <h2>Text and what to show</h2>
            <p className="op-hint">Change any text, or hide any part. In the text, {'{date}'} is a date, {'{step}'} the current step, {'{next}'} the next step, {'{n}'} and {'{total}'} the step number and count.</p>
            <table className="op-table">
              <thead><tr><th style={{ width: 48 }}>Show</th><th style={{ width: 170 }}>Part</th><th>Text</th></tr></thead>
              <tbody>
                {Object.entries(labelNames).map(([k, name]) => (
                  <tr key={k}>
                    <td><input type="checkbox" checked={s.labels[k].show} disabled={readOnly} onChange={(e) => setLabel(k, 'show', e.target.checked)} aria-label={`Show ${name}`} /></td>
                    <td>{name}</td>
                    <td>{s.labels[k].text === null || s.labels[k].text === undefined ? <span className="op-hint">—</span>
                      : <input type="text" maxLength={200} value={s.labels[k].text} disabled={readOnly} onChange={(e) => setLabel(k, 'text', e.target.value)} aria-label={`${name} text`} />}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>

        <div style={{ position: 'sticky', top: 12 }}>
          <div className="op-card">
            <h2>Preview</h2>
            <div className="op-today">
              Order placed <input type="date" value={placed} onChange={(e) => setPlaced(e.target.value)} aria-label="Sample order date" />
              · today <input type="date" value={today} onChange={(e) => setToday(e.target.value)} aria-label="Pretend today is" />
              <select value={status} onChange={(e) => setStatus(e.target.value)} aria-label="Order status">
                <option value="open">Not fulfilled</option><option value="fulfilled">Fulfilled</option><option value="shipped">Shipped</option><option value="delivered">Delivered</option>
              </select>
            </div>
            <Preview s={{ ...s, total_days: total }} placed={placed} today={today} status={status} />
            <p className="op-hint" style={{ marginTop: 10 }}>Shown on the order page in customer accounts, in Shopify's own style and colours.</p>
          </div>
        </div>
      </div>
    </Page>
  );
}
