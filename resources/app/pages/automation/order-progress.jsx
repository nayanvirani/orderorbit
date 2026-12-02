// Automation › Order progress: one tracker for the store, shown on every order's page in customer
// accounts. The days from order to shipping are split between the merchant's steps and counted
// from each order's date; a fulfilled, shipped or delivered order shows every step done.
import { useMemo, useState } from 'react';
import { Page } from '../../components/ui.jsx';
import { route, useRouter, useShared } from '../../router.jsx';

const CSS = `
.op-grid{display:grid;grid-template-columns:minmax(0,1.45fr) minmax(320px,1fr);gap:16px;align-items:start}
@media(max-width:1100px){.op-grid{grid-template-columns:1fr}}
.op-side{position:sticky;top:12px;display:grid;gap:16px}
@media(max-width:1100px){.op-side{position:static}}
.op-stack{display:grid;gap:16px}
.op-hint{color:#616161;font-size:13px;margin:0}
.op-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
@media(max-width:700px){.op-fields{grid-template-columns:1fr}}
.op-field{display:grid;gap:4px;font-size:13px;font-weight:600;align-content:start}
.op-field small{font-weight:400;color:#616161}
.op-in{padding:7px 9px;border:1px solid #8a8a8a;border-radius:8px;font:inherit;font-weight:400;width:100%;background:#fff;box-sizing:border-box}
.op-in:disabled{background:#f6f6f6;color:#616161}
textarea.op-in{resize:vertical;min-height:54px;line-height:1.4}
.op-seg{display:inline-flex;border:1px solid #8a8a8a;border-radius:8px;overflow:hidden;width:max-content}
.op-seg button{border:0;background:#fff;padding:7px 12px;font:inherit;cursor:pointer;white-space:nowrap}
.op-seg button[aria-pressed=true]{background:#303030;color:#fff}
.op-steps{display:grid;gap:8px}
.op-steprow{display:grid;grid-template-columns:28px minmax(0,1fr) 96px 84px;gap:10px;align-items:center}
.op-steprow.head{font-size:12px;color:#616161;font-weight:600}
.op-num{width:24px;height:24px;border-radius:50%;background:#f1f1f1;display:grid;place-items:center;font-size:12px;font-weight:700}
.op-pill{display:inline-block;padding:4px 10px;border-radius:999px;font-size:12.5px;font-weight:600;background:#f1f1f1;text-align:center}
.op-foot{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.op-note{background:#f7f7f7;border-radius:10px;padding:10px 12px;font-size:13px}
.op-err{color:#8e1f0b;font-size:13px;margin:4px 0 0;font-weight:400}
.op-group{font-size:12px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#616161;margin:4px 0 0}
.op-label{display:grid;grid-template-columns:22px 180px minmax(0,1fr);gap:8px 10px;align-items:center;padding:8px 0;border-top:1px solid #f1f1f1;min-height:36px}
.op-label:first-of-type{border-top:0}
.op-label b{font-size:13px;font-weight:600}
.op-label .op-dash{color:#8a8a8a;font-size:13px}
@media(max-width:700px){.op-label{grid-template-columns:22px minmax(0,1fr)}.op-label>.op-in,.op-label>.op-dash{grid-column:2}}
.op-label.off b{color:#8a8a8a}
.op-controls{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.op-controls .op-field:last-child{grid-column:1/-1}
.op-ca{background:#fff;border:1px solid #e5e5e5;border-radius:12px;padding:18px}
.op-ca h3{font-size:16px;margin:0 0 2px}.op-sub{color:#707070;font-size:13px;margin:0 0 12px}
.op-bar{height:8px;border-radius:4px;background:#ececec;overflow:hidden;margin:6px 0 10px}.op-bar i{display:block;height:100%;background:#303030;border-radius:4px}
.op-bar i{background:var(--acc)}
.op-track{display:flex;margin:14px 0 4px}
.op-track .st{flex:1;min-width:0;text-align:center;position:relative;font-size:12px}
.op-track .st:before{content:"";position:absolute;top:13px;left:-50%;right:50%;height:3px;background:#e3e3e3}
.op-track .st:first-child:before{display:none}
.op-track .st.done:before,.op-track .st.now:before{background:var(--acc)}
.op-track .dot{width:28px;height:28px;border-radius:50%;margin:0 auto 6px;display:grid;place-items:center;font-weight:700;font-size:12px;position:relative;z-index:1;background:#fff;border:2px solid #d6d6d6;color:#9a9a9a;box-sizing:border-box}
.op-track .st.done .dot{background:var(--acc);border-color:var(--acc);color:#fff}
.op-track .st.now .dot{border-color:var(--acc);color:var(--acc);box-shadow:0 0 0 5px color-mix(in srgb,var(--acc) 15%,#fff)}
.op-track b{display:block;font-size:12.5px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;padding:0 2px}
.op-track .st.now b{color:var(--acc)}.op-track span{display:block;color:#707070;font-size:11.5px}
.op-col{display:grid;gap:0;margin:12px 0 4px}
.op-col .st{display:flex;gap:10px;align-items:flex-start;position:relative;padding-bottom:14px}
.op-col .st:not(:last-child):after{content:"";position:absolute;left:13px;top:28px;bottom:0;width:3px;background:#e3e3e3}
.op-col .st.done:not(:last-child):after{background:var(--acc)}
.op-col .dot{width:28px;height:28px;border-radius:50%;display:grid;place-items:center;font-weight:700;font-size:12px;background:#fff;border:2px solid #d6d6d6;color:#9a9a9a;box-sizing:border-box;flex:none;position:relative;z-index:1}
.op-col .st.done .dot{background:var(--acc);border-color:var(--acc);color:#fff}.op-col .st.now .dot{border-color:var(--acc);color:var(--acc);box-shadow:0 0 0 5px color-mix(in srgb,var(--acc) 15%,#fff)}
.op-col b{font-size:13px}.op-col .st.now b{color:var(--acc)}.op-col span{display:block;color:#707070;font-size:12px}
.op-msg{display:flex;gap:8px;background:color-mix(in srgb,var(--acc) 7%,#fff);border-radius:10px;padding:10px 12px;margin-top:12px;font-size:13.5px}
.op-color{display:flex;gap:8px;align-items:center}.op-color input[type=color]{width:42px;height:34px;border:1px solid #8a8a8a;border-radius:8px;padding:2px;background:#fff}
.op-status{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.op-status label{display:flex;gap:10px;align-items:center;font-weight:600}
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
export function Preview({ s, placed, today, status, phone }) {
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

  const steps = plan.map((p, i) => ({ ...p, cls: shipped || i < active ? 'done' : i === active ? 'now' : 'next' }));
  return (
    <div className="op-ca" style={{ '--acc': s.color || '#5b45f0', maxWidth: phone ? 340 : undefined, margin: phone ? '0 auto' : undefined }}>
      {on('title') && <h3>{t('title')}</h3>}
      {meta && <p className="op-sub">{meta}</p>}
      {(heading || on('percent')) && <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 13 }}><b>{heading}</b><span>{on('percent') ? `${pct}%` : ''}</span></div>}
      {on('bar') && <div className="op-bar"><i style={{ width: `${pct}%` }} /></div>}
      <div className={phone ? 'op-col' : 'op-track'}>
        {steps.map((p, i) => (
          <div key={i} className={`st ${p.cls}`}>
            <div className="dot">{p.cls === 'done' ? '✓' : i + 1}</div>
            <div style={{ minWidth: 0 }}><b>{p.name}</b>{on('dates') && <span>{fmt(p.from)} – {fmt(p.to)}</span>}</div>
          </div>
        ))}
      </div>
      {message && <div className="op-msg"><span>{shipped ? '📦' : late ? '⏳' : '✨'}</span><div>{message}</div></div>}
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
  const [phone, setPhone] = useState(false);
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

  const GROUPS = [['While it\'s being made', ['title', 'ordered', 'ship_by', 'current', 'percent', 'bar', 'dates', 'message', 'last_next', 'late']], ['Once it ships', ['done', 'done_message', 'track']]];
  const LONG = ['message', 'late', 'done_message'];

  return (
    <Page heading="Order progress" back={route('app.automation.index')} backLabel="Automation"
      primary={!readOnly && <s-button slot="primary-action" variant="primary" onClick={save}>Save</s-button>}>
      <style>{CSS}</style>
      <div className="op-stack">
        <s-section>
          <div className="op-status">
            <label><input type="checkbox" checked={s.active} disabled={readOnly} onChange={(e) => set('active', e.target.checked)} /> Show the tracker on customers' order pages</label>
            <s-badge tone={settings.active ? 'success' : 'neutral'}>{settings.active ? 'On' : 'Off'}</s-badge>
          </div>
          <p className="op-hint" style={{ marginTop: 8 }}>One tracker for your store, shown on every order's page in customer accounts and worked out from that order's date. In Shopify's customer accounts editor, add the Growvia block to the Order status page and choose block type <b>Order progress</b>.</p>
        </s-section>

        <div className="op-grid">
          <div className="op-stack">
            <s-section heading="Days and steps">
              <div className="op-stack">
                <div className="op-fields">
                  <label className="op-field">Days from order to shipping
                    <input className="op-in" type="number" min={1} max={365} value={total} disabled={readOnly || s.split === 'custom'} onChange={(e) => set('total_days', Math.max(1, Number(e.target.value) || 1))} />
                    {s.split === 'custom' && <small>The steps' days added up.</small>}
                    {err('total_days')}
                  </label>
                  <label className="op-field">Count
                    <select className="op-in" value={s.counting} disabled={readOnly} onChange={(e) => set('counting', e.target.value)}>
                      <option value="calendar">Every day</option><option value="business">Working days (Mon–Fri)</option>
                    </select>
                  </label>
                  <label className="op-field">Colour
                    <span className="op-color"><input type="color" value={s.color || '#5b45f0'} disabled={readOnly} onChange={(e) => set('color', e.target.value)} aria-label="Colour" />
                      <input className="op-in" type="text" maxLength={7} value={s.color || '#5b45f0'} disabled={readOnly} onChange={(e) => set('color', e.target.value)} style={{ maxWidth: 110 }} /></span>
                    {err('color')}
                  </label>
                  <div className="op-field">Split the days
                    <span className="op-seg" role="group" aria-label="Split the days">
                      <button type="button" aria-pressed={s.split === 'auto'} disabled={readOnly} onClick={() => switchSplit('auto')}>Evenly</button>
                      <button type="button" aria-pressed={s.split === 'custom'} disabled={readOnly} onClick={() => switchSplit('custom')}>Per step</button>
                    </span>
                  </div>
                </div>

                <div className="op-steps">
                  <div className="op-steprow head"><span /><span>Step name</span><span>Days</span><span /></div>
                  {s.steps.map((st, i) => (
                    <div className="op-steprow" key={i}>
                      <span className="op-num">{i + 1}</span>
                      <div><input className="op-in" type="text" maxLength={40} value={st.name} placeholder="Step name" disabled={readOnly} onChange={(e) => setStep(i, 'name', e.target.value)} aria-label={`Step ${i + 1} name`} />{err(`steps.${i}.name`)}</div>
                      {s.split === 'custom'
                        ? <input className="op-in" type="number" min={1} max={365} value={st.days} disabled={readOnly} onChange={(e) => setStep(i, 'days', Math.max(1, Number(e.target.value) || 1))} aria-label={`Step ${i + 1} days`} />
                        : <span className="op-pill">{days[i]} {days[i] === 1 ? 'day' : 'days'}</span>}
                      <span>{!readOnly && s.steps.length > 1 && <s-button variant="tertiary" tone="critical" onClick={() => set('steps', s.steps.filter((_, j) => j !== i))}>Remove</s-button>}</span>
                    </div>
                  ))}
                  {err('steps')}
                </div>
                <div className="op-foot">
                  {!readOnly && s.steps.length < 10 && <s-button onClick={() => set('steps', [...s.steps, { name: '', days: 2 }])}>Add step</s-button>}
                  <span className="op-hint">{s.split === 'auto' ? `${s.total_days} days split between ${s.steps.length} steps. Extra days go to the first steps.` : `The steps add up to ${total} days.`}</span>
                </div>
                <div className="op-note"><b>Fulfilled or shipped means all done.</b> As soon as an order is fulfilled in Shopify (or shipped or delivered), every step shows ✓, the bar is full and the shipped text shows, whatever the dates say.</div>
              </div>
            </s-section>

            <s-section heading="Text and what to show">
              <p className="op-hint">Untick to hide a part. In the text, {'{date}'} is a date, {'{step}'} the current step, {'{next}'} the next step, {'{n}'} and {'{total}'} the step number and count.</p>
              {GROUPS.map(([heading, keys]) => (
                <div key={heading} style={{ marginTop: 12 }}>
                  <p className="op-group">{heading}</p>
                  {keys.map((k) => {
                    const l = s.labels[k];
                    const hasText = l.text !== null && l.text !== undefined;
                    return (
                      <div key={k} className={`op-label ${l.show ? '' : 'off'}`}>
                        <input type="checkbox" checked={l.show} disabled={readOnly} onChange={(e) => setLabel(k, 'show', e.target.checked)} aria-label={`Show ${labelNames[k]}`} id={`op-l-${k}`} />
                        <label htmlFor={`op-l-${k}`}><b>{labelNames[k]}</b></label>
                        {hasText ? (LONG.includes(k)
                          ? <textarea className="op-in" rows={2} maxLength={200} value={l.text} disabled={readOnly || !l.show} onChange={(e) => setLabel(k, 'text', e.target.value)} aria-label={`${labelNames[k]} text`} />
                          : <input className="op-in" type="text" maxLength={200} value={l.text} disabled={readOnly || !l.show} onChange={(e) => setLabel(k, 'text', e.target.value)} aria-label={`${labelNames[k]} text`} />)
                          : <span className="op-dash">No text: show or hide only</span>}
                      </div>
                    );
                  })}
                </div>
              ))}
            </s-section>
            {!readOnly && <div><s-button variant="primary" onClick={save}>Save</s-button></div>}
          </div>

          <div className="op-side">
            <s-section heading="Preview">
              <div className="op-stack">
                <div className="op-controls">
                  <label className="op-field">Order placed<input className="op-in" type="date" value={placed} onChange={(e) => setPlaced(e.target.value)} /></label>
                  <label className="op-field">Today is<input className="op-in" type="date" value={today} onChange={(e) => setToday(e.target.value)} /></label>
                  <label className="op-field">Order status
                    <select className="op-in" value={status} onChange={(e) => setStatus(e.target.value)}>
                      <option value="open">Not fulfilled</option><option value="fulfilled">Fulfilled</option><option value="shipped">Shipped</option><option value="delivered">Delivered</option>
                    </select>
                  </label>
                </div>
                <span className="op-seg" role="group" aria-label="Screen">
                  <button type="button" aria-pressed={!phone} onClick={() => setPhone(false)}>Desktop</button>
                  <button type="button" aria-pressed={phone} onClick={() => setPhone(true)}>Phone</button>
                </span>
                <Preview s={{ ...s, total_days: total }} placed={placed} today={today} status={status} phone={phone} />
                <p className="op-hint">Customers see the bar and steps like this, in your colour, with your store's fonts for the texts. On narrow screens the steps stack.</p>
              </div>
            </s-section>
          </div>
        </div>
      </div>
    </Page>
  );
}

