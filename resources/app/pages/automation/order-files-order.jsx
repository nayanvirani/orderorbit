// Automation › Order files › one order: each item with a slot per file type. A file belongs to this
// order and this item only.
import { useState } from 'react';
import { ago, date, Page } from '../../components/ui.jsx';
import { route, useRouter } from '../../router.jsx';
import { FILES_CSS } from './order-files.jsx';

const CSS = `
.oi-item{display:flex;gap:14px;padding:14px 0;border-top:1px solid #f1f1f1}.oi-item:first-of-type{border-top:0}
.oi-item img,.oi-noimg{width:56px;height:56px;border-radius:8px;object-fit:cover;background:#f3f3f3;flex:none}
.oi-slot{display:grid;grid-template-columns:170px 1fr;gap:10px;align-items:center;padding:7px 0;border-top:1px dashed #ececec;font-size:13px}
@media(max-width:700px){.oi-slot{grid-template-columns:1fr}}
.oi-file{display:flex;align-items:center;gap:10px;border:1px solid #e6e6e6;border-radius:8px;padding:6px 8px;margin-bottom:4px}
.oi-file .nm{flex:1;min-width:0;overflow-wrap:anywhere}.oi-file small{display:block;color:#707070}
.oi-drop{display:flex;align-items:center;gap:8px;border:1px dashed #b5b5b5;border-radius:8px;padding:6px 10px;color:#616161;cursor:pointer}
.oi-drop input{font-size:12px}
.oi-badge{display:inline-block;padding:1px 7px;border-radius:999px;font-size:11.5px;font-weight:600;background:#f1f1f1;margin-left:6px}
`;

const accepts = (t) => (t.accepts === 'pdf' ? '.pdf' : t.accepts === 'image' ? '.jpg,.jpeg,.png,.webp' : '.pdf,.jpg,.jpeg,.png,.webp');

export default function OrderFilesOrder({ order, lines, types, pending, emailOn, maxMb }) {
  const { submit } = useRouter();
  const [errors, setErrors] = useState({});

  const upload = async (line, type, file, input) => {
    if (!file) return;
    if (file.size > maxMb * 1024 * 1024) {
      setErrors({ [`${line}:${type}`]: `Use a file of ${maxMb} MB or less.` });
      input.value = '';
      return;
    }
    const body = new FormData();
    body.append('line_id', line);
    body.append('type_id', type);
    body.append('file', file);
    const r = await submit(route('app.automation.files.upload', { order: order.id }), body);
    setErrors(r.errors ? { [`${line}:${type}`]: r.errors.file || r.errors.type_id || r.errors.line_id } : {});
    input.value = '';
  };
  const remove = (file) => submit(route('app.automation.files.remove', { order: order.id, file: file.id }), {}, { confirm: `Remove ${file.name}? The customer can't download it any more.` });
  const notify = (email) => submit(route('app.automation.files.notify', { order: order.id }), { email });

  return (
    <Page heading={`Order ${order.name} · Files`} back={route('app.automation.files')} backLabel="Order files"
      primary={pending > 0 && (emailOn
        ? <s-button slot="primary-action" variant="primary" onClick={() => notify(true)}>Email the customer</s-button>
        : null)}>
      <style>{FILES_CSS + CSS}</style>
      <div className="of-page">
      <p className="of-hint">
        Ordered {date(order.created_at)}{order.fulfillment ? ` · ${order.fulfillment.toLowerCase().replace(/_/g, ' ')}` : ''}{order.cancelled ? ' · cancelled' : ''}
        {order.notified_at ? ` · customer last emailed ${ago(order.notified_at)}` : ''}
      </p>
      {!order.has_email && <s-banner tone="warning">This order has no email address, so the customer can't be emailed or find the files as a guest. Signed-in customers still see them.</s-banner>}
      {!order.has_customer && <s-banner tone="info">This order isn't linked to a customer account, so the customer finds the files on the guest page (email, order number and a code).</s-banner>}
      {types.length === 0 && <s-banner tone="warning">Add file types first (Warranty card, IGI certificate…) on the Order files page.</s-banner>}
      {pending > 0 && (
        <s-banner tone="info">
          {pending} new {pending === 1 ? 'file' : 'files'} not emailed yet. {emailOn ? 'Add everything for this order, then press Email the customer.' : 'Emails to customers are off in Order files settings.'}
          {' '}<s-button variant="tertiary" onClick={() => notify(false)}>Save without email</s-button>
        </s-banner>
      )}

      <s-section>
        {lines.map((l) => {
          const extra = l.files.filter((f) => !types.some((t) => t.id === f.type_id));
          return (
            <div className="oi-item" key={l.id}>
              {l.image ? <img src={l.image} alt="" /> : <div className="oi-noimg" />}
              <div style={{ flex: 1, minWidth: 0 }}>
                <b>{l.title}</b>{l.variant && <span className="of-hint"> · {l.variant}</span>}<span className="oi-badge">Qty {l.quantity}</span>
                {types.map((t) => {
                  const files = l.files.filter((f) => f.type_id === t.id);
                  const key = `${l.id}:${t.id}`;
                  return (
                    <div className="oi-slot" key={t.id}>
                      <span>{t.name}</span>
                      <div>
                        {files.map((f) => (
                          <div className="oi-file" key={f.id}>
                            <div className="nm">{f.name}<small>Added {ago(f.added)} · {f.size} · {f.downloads} {f.downloads === 1 ? 'download' : 'downloads'}{f.notified ? ' · emailed' : ''}</small></div>
                            <s-button variant="tertiary" tone="critical" onClick={() => remove(f)}>Remove</s-button>
                          </div>
                        ))}
                        <label className="oi-drop">{files.length ? 'Add another' : 'Choose a file'}
                          <input type="file" accept={accepts(t)} onChange={(e) => upload(l.id, t.id, e.target.files[0], e.target)} aria-label={`${t.name} for ${l.title}`} />
                        </label>
                        {errors[key] && <p className="of-err">{errors[key]}</p>}
                      </div>
                    </div>
                  );
                })}
                {extra.map((f) => (
                  <div className="oi-slot" key={f.id}><span>{f.type}</span>
                    <div className="oi-file"><div className="nm">{f.name}<small>{f.size} · type removed, still shown to the customer</small></div>
                      <s-button variant="tertiary" tone="critical" onClick={() => remove(f)}>Remove</s-button></div></div>
                ))}
              </div>
            </div>
          );
        })}
      </s-section>
      <p className="of-hint">PDF and images up to {maxMb} MB. Files show to this order's customer only: signed in on their order page, or as a guest after a code sent to the order's email.</p>
      </div>
    </Page>
  );
}
