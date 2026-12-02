// Insights › Realtime: the last 30 minutes, refreshed every 30 seconds while the page is open.
import { useEffect } from 'react';
import { money } from '../../components/ui.jsx';
import { appUrl, useRouter, useUrl } from '../../router.jsx';
import { Bars, DataTable, InsightsPage } from './_shell.jsx';

const cols = [{ key: 'visitors', label: 'Visitors', format: 'int' }];

export default function Realtime(props) {
  const { live, currency } = props;
  const { visit } = useRouter();
  const url = useUrl();
  useEffect(() => {
    const t = setInterval(() => visit(appUrl(url), { preserveScroll: true, quiet: true }), 30000);
    return () => clearInterval(t);
  }, [url]);
  const ago = (s) => (s < 60 ? `${s}s ago` : `${Math.floor(s / 60)} min ago`);
  return (
    <InsightsPage title="Realtime" props={props}>
      <div className="in-stack">
        <s-section>
          <div className="in-grid2">
            <div>
              <p style={{ display: 'flex', alignItems: 'baseline', gap: 8, margin: '0 0 8px' }}><span className="in-dot" /><b style={{ fontSize: 40 }}>{live.visitors}</b><span className="in-muted">{live.visitors === 1 ? 'visitor' : 'visitors'} in the last 30 minutes</span></p>
              <Bars values={live.minutes} height={80} />
              <p className="in-muted in-small">Visitors per minute · updates every 30 seconds</p>
            </div>
            <DataTable first="Right now" rows={live.doing} columns={cols} empty="Nobody on the store right now." />
          </div>
        </s-section>
        <div className="in-grid2">
          <s-section heading="Pages they're on"><DataTable first="Page" rows={live.pages} columns={cols} empty="No page views in the last 30 minutes." /></s-section>
          <s-section heading="Where they came from"><DataTable first="Source / medium" rows={live.sources} columns={cols} empty="No visits in the last 30 minutes." /></s-section>
        </div>
        <div className="in-grid2">
          <s-section heading="Countries"><DataTable first="Country" rows={live.countries} columns={cols} empty="No visits in the last 30 minutes." /></s-section>
          <s-section heading="Latest activity">
            {live.latest.length ? (
              <table className="in-table"><tbody>
                {live.latest.map((e, i) => (
                  <tr key={i}>
                    <td><b>{e.label}</b>{e.detail && <span className="in-muted"> · {e.detail}</span>}{e.value ? <span className="in-muted"> · {money(e.value, currency)}</span> : null}{e.country && <span className="in-tag">{e.country}</span>}</td>
                    <td className="in-muted">{ago(e.ago)}</td>
                  </tr>
                ))}
              </tbody></table>
            ) : <p className="in-muted in-small">Nothing in the last 30 minutes.</p>}
          </s-section>
        </div>
      </div>
    </InsightsPage>
  );
}
