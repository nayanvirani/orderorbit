// Insights › Shopping and checkout: where shoppers leave, for all visits or one device.
import { Funnel, InsightsPage, QueryTabs, fmt } from './_shell.jsx';

export default function Checkout(props) {
  const { steps, byDevice, tab } = props;
  return (
    <InsightsPage title="Shopping and checkout" props={props}>
      <div className="in-stack">
        <s-section>
          <QueryTabs tabs={[{ key: null, label: 'All devices' }, ...byDevice.map((d) => ({ key: d.key, label: d.label }))]} current={tab} />
          <Funnel steps={steps} showLeft />
          <p className="in-muted in-small" style={{ marginBottom: 0 }}>Visits that reached each step, and the share that left before the next one.</p>
        </s-section>
        <s-section heading="By device">
          <table className="in-table">
            <thead><tr><th>Step</th>{byDevice.map((d) => <th key={d.key}>{d.label}</th>)}</tr></thead>
            <tbody>
              {(byDevice[0]?.steps || []).map((s, i) => (
                <tr key={s.key}><td>{s.label}</td>{byDevice.map((d) => <td key={d.key}>{fmt.int(d.steps[i].count)} <span className="in-muted">· {fmt.pct(d.steps[i].share)}</span></td>)}</tr>
              ))}
            </tbody>
          </table>
        </s-section>
      </div>
    </InsightsPage>
  );
}
