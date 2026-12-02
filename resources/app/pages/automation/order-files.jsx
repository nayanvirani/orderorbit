// Automation › Order files: the kinds of file the store gives customers (warranty card, IGI
// certificate…), where customers see them, and opening an order to add files to its items.
import { useState } from 'react';
import { ago, Page } from '../../components/ui.jsx';
import { appUrl, route, useRouter } from '../../router.jsx';

export const FILES_CSS = `
.of-page{display:grid;gap:16px}.of-hint{color:#616161;font-size:13px;margin:0 0 12px}
.of-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:16px;align-items:start}
@media(max-width:1000px){.of-grid{grid-template-columns:1fr}}
.of-table{width:100%;border-collapse:collapse}.of-table th,.of-table td{text-align:left;padding:7px 4px;border-bottom:1px solid #f1f1f1;font-size:13px;vertical-align:middle}.of-table th{color:#616161;font-weight:600}
.of-page input[type=text],.of-page input[type=search],.of-page select{padding:7px 9px;border:1px solid #8a8a8a;border-radius:8px;font:inherit;font-weight:400;width:100%;background:#fff;box-sizing:border-box}
.of-checks{display:grid;grid-template-columns:1fr 1fr;gap:8px 16px;font-size:13px}@media(max-width:700px){.of-checks{grid-template-columns:1fr}}
.of-checks label{display:flex;gap:8px;align-items:flex-start}
.of-fields{display:grid;grid-template-columns:1fr 1fr;gap:10px 14px;margin-top:12px}@media(max-width:700px){.of-fields{grid-template-columns:1fr}}
.of-fields label{display:grid;gap:4px;font-weight:600;font-size:13px}
.of-err{color:#8e1f0b;font-size:13px;margin:4px 0 0}
.of-copy{display:flex;gap:8px;align-items:center}.of-copy code{flex:1;background:#f6f6f6;border-radius:6px;padding:7px 9px;font-size:12.5px;overflow-wrap:anywhere}
.of-lock{background:#f6f6f6;border-radius:10px;padding:10px 12px;font-size:13px}
`;

const ACCEPTS = { 'pdf,image': 'PDF or image', pdf: 'PDF', image: 'Image (JPG, PNG, WebP)' };

export default function OrderFiles({ types, settings, orders, guestUrl, downloads, notFound }) {
  const { submit, visit } = useRouter();
  const [list, setList] = useState(types.length ? types : [{ id: null, name: '', accepts: 'pdf,image', notify: true }]);
  const [s, setS] = useState(settings);
  const [errors, setErrors] = useState({});
  const [search, setSearch] = useState('');
  const setType = (i, k, v) => setList((l) => l.map((t, j) => (j === i ? { ...t, [k]: v } : t)));
  const setText = (k, v) => setS((x) => ({ ...x, text: { ...x.text, [k]: v } }));

  const saveTypes = async () => setErrors((await submit(route('app.automation.files.types'), { types: list.filter((t) => t.name.trim() || t.id) })).errors || {});
  const saveSettings = async () => setErrors((await submit(route('app.automation.files.settings'), s)).errors || {});
  const open = (name) => name.trim() && visit(route('app.automation.files.order', { order: name.trim() }));
  const copy = () => { navigator.clipboard?.writeText(guestUrl); window.shopify?.toast?.show('Link copied'); };

  return (
    <Page heading="Order files" back={route('app.automation.index')} backLabel="Automation">
      <style>{FILES_CSS}</style>
      <div className="of-page">
      <p className="of-hint">Documents for each item of an order: warranty cards, appraisal or IGI certificates, engraving images. Only that order's customer can see them.</p>

      <s-section heading="Add files to an order">
        <form onSubmit={(e) => { e.preventDefault(); open(search); }} style={{ display: 'flex', gap: 8, maxWidth: 480 }}>
          <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Order number, e.g. #1042" aria-label="Order number" />
          <s-button type="submit" variant="primary">Open order</s-button>
        </form>
        {notFound && <p className="of-err">We couldn't find order {notFound}. Orders older than 60 days need the "All orders" access, which Profit asks for.</p>}
        {orders.length > 0 && (
          <table className="of-table" style={{ marginTop: 12 }}>
            <thead><tr><th>Order</th><th>Files</th><th>Last change</th></tr></thead>
            <tbody>{orders.map((o) => (
              <tr key={o.name}><td><a href={appUrl(route('app.automation.files.order', { order: o.name }))}>{o.name}</a></td><td>{o.files}</td><td>{ago(o.updated)}</td></tr>
            ))}</tbody>
          </table>
        )}
        <p className="of-hint" style={{ marginTop: 10, marginBottom: 0 }}>{downloads} {downloads === 1 ? 'download' : 'downloads'} by customers in the last 30 days.</p>
      </s-section>

      <div className="of-grid">
        <s-section heading="File types">
          <p className="of-hint">The documents you give customers with an item. Removing a type keeps the files already added.</p>
          <table className="of-table">
            <thead><tr><th>Name customers see</th><th style={{ width: 170 }}>Files allowed</th><th style={{ width: 80 }}>Email</th><th /></tr></thead>
            <tbody>{list.map((t, i) => (
              <tr key={t.id || `new${i}`}>
                <td><input type="text" maxLength={80} value={t.name} placeholder="Warranty card" onChange={(e) => setType(i, 'name', e.target.value)} aria-label="File type name" />{errors[`types.${i}.name`] && <p className="of-err">{errors[`types.${i}.name`]}</p>}</td>
                <td><select value={t.accepts} onChange={(e) => setType(i, 'accepts', e.target.value)} aria-label="Files allowed">{Object.entries(ACCEPTS).map(([v, l]) => <option key={v} value={v}>{l}</option>)}</select></td>
                <td><input type="checkbox" checked={t.notify} onChange={(e) => setType(i, 'notify', e.target.checked)} aria-label="Email the customer when added" /></td>
                <td><s-button variant="tertiary" tone="critical" onClick={() => setList((l) => l.filter((_, j) => j !== i))}>Remove</s-button></td>
              </tr>
            ))}</tbody>
          </table>
          <p className="of-hint" style={{ marginTop: 6 }}>Email: tell the customer when a file of this type is added.</p>
          <div style={{ display: 'flex', gap: 8 }}>
            <s-button onClick={() => setList((l) => [...l, { id: null, name: '', accepts: 'pdf,image', notify: true }])}>Add file type</s-button>
            <s-button variant="primary" onClick={saveTypes}>Save file types</s-button>
          </div>
        </s-section>

        <s-section heading="Who can see a file">
          <div className="of-lock">
            <p style={{ margin: '0 0 6px' }}><b>Signed in:</b> the order must be in the customer's account, their email must be the order's email, and the order number must match.</p>
            <p style={{ margin: '0 0 6px' }}><b>Guests:</b> the order email and order number must match the same order, then a 6-digit code goes to that email. Files show only after the code.</p>
            <p style={{ margin: 0 }}><b>Downloads:</b> each link works for 5 minutes. Every download is counted. Removing a file stops it at once.</p>
          </div>
          <p className="of-hint" style={{ margin: '12px 0 6px' }}>"Find your documents" page for guests. Link to it from your store, for example in the footer or the order confirmation email:</p>
          {settings.guest
            ? <div className="of-copy"><code>{guestUrl}</code><s-button onClick={copy}>Copy</s-button></div>
            : <s-banner tone="warning">The guest page is off, so this link shows "page not found". Turn on "Let guests find their documents" in Settings and text below, then save.</s-banner>}
        </s-section>
      </div>

      <s-section heading="Settings and text">
        <div className="of-checks">
          <label><input type="checkbox" checked={s.account} onChange={(e) => setS({ ...s, account: e.target.checked })} /> Show "{s.text.title}" on the order page in customer accounts</label>
          <label><input type="checkbox" checked={s.guest} onChange={(e) => setS({ ...s, guest: e.target.checked })} /> Let guests find their documents with email and order number</label>
          <label><input type="checkbox" checked disabled /> Send a code to the order email before showing files to guests (always on)</label>
          <label><input type="checkbox" checked={s.show_empty} onChange={(e) => setS({ ...s, show_empty: e.target.checked })} /> Show items that have no files yet</label>
          <label><input type="checkbox" checked={s.email} onChange={(e) => setS({ ...s, email: e.target.checked })} /> Email customers when files are added</label>
          <label><input type="checkbox" checked={s.show_size} onChange={(e) => setS({ ...s, show_size: e.target.checked })} /> Show the file size</label>
        </div>
        <div className="of-fields">
          {[['title', 'Box title'], ['intro', 'Under the title'], ['button', 'Button'], ['empty', 'No files yet'], ['guest_title', 'Guest page title']].map(([k, label]) => (
            <label key={k}>{label}<input type="text" maxLength={200} value={s.text[k]} onChange={(e) => setText(k, e.target.value)} />{errors[`text.${k}`] && <span className="of-err">{errors[`text.${k}`]}</span>}</label>
          ))}
        </div>
        <div style={{ marginTop: 12 }}><s-button variant="primary" onClick={saveSettings}>Save settings</s-button></div>
        <p className="of-hint" style={{ marginTop: 10, marginBottom: 0 }}>Add the Growvia block with block type <b>Order files</b> to the Order status page in Shopify's customer accounts editor.</p>
      </s-section>
      </div>
    </Page>
  );
}
