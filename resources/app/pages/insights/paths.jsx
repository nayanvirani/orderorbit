// Insights › Paths: the commonest page sequences of visits that ordered, or that left with a cart.
import { Fragment } from 'react';
import { InsightsPage, QueryTabs, fmt } from './_shell.jsx';

export default function Paths(props) {
  const { paths, tab } = props;
  return (
    <InsightsPage title="Paths" props={props}>
      <s-section>
        <QueryTabs tabs={[{ key: null, label: 'Visits that ordered' }, { key: 'left', label: 'Visits that left with a cart' }]} current={tab === 'left' ? 'left' : null} />
        {!paths.length ? <p className="in-muted in-small">Paths show from visits recorded after this update (they need page paths).</p> : paths.map((p, i) => (
          <div key={i} style={{ display: 'flex', alignItems: 'center', flexWrap: 'wrap', gap: 4, padding: '8px 0', borderTop: i ? '1px solid #f1f1f1' : 0, fontSize: 13 }}>
            {p.steps.map((s, j) => (
              <Fragment key={j}>
                {j > 0 && <span className="in-arr">→</span>}
                <span style={{ background: s.startsWith('✓') ? '#e0f5ee' : s.startsWith('✕') ? '#fdecea' : '#f1f1f1', borderRadius: 6, padding: '2px 7px' }}>{s}</span>
              </Fragment>
            ))}
            <span style={{ flex: 1 }} /><b>{fmt.int(p.sessions)} {p.sessions === 1 ? 'visit' : 'visits'}</b>
          </div>
        ))}
        <p className="in-muted in-small" style={{ marginBottom: 0 }}>The last 6 pages before the order (or the end of the visit); repeated pages count once.</p>
      </s-section>
    </InsightsPage>
  );
}
