// Insights › Retention: of the people who first visited in a week, how many came back later.
import { InsightsPage, fmt } from './_shell.jsx';

export default function Retention(props) {
  const { cohorts } = props;
  const weeks = cohorts[0]?.rates.length || 8;
  return (
    <InsightsPage title="Retention" props={props}>
      <s-section>
        <p className="in-muted" style={{ marginTop: 0 }}>People grouped by the week of their first visit; each cell is the share that visited again in that week. Last 8 weeks, whatever the date range.</p>
        {!cohorts.length ? <p className="in-muted in-small">Retention shows once visitors have been recorded for a week or more.</p> : (
          <div style={{ overflowX: 'auto' }}>
            <table className="in-table">
              <thead><tr><th>First visit</th><th>People</th>{Array.from({ length: weeks }, (_, i) => <th key={i}>Week {i}</th>)}</tr></thead>
              <tbody>
                {cohorts.map((c) => (
                  <tr key={c.week}>
                    <td>Week of {c.label}</td><td>{fmt.int(c.users)}</td>
                    {c.rates.map((r, i) => (
                      <td key={i} style={r === null ? {} : { textAlign: 'center', background: `rgba(91,69,240,${i === 0 ? 0.85 : Math.min(0.85, r / 25).toFixed(2)})`, color: i === 0 || r > 50 ? '#fff' : '#303030' }}>{r === null ? '' : fmt.pct(r)}</td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </s-section>
    </InsightsPage>
  );
}
