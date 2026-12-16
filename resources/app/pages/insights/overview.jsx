// Insights › Overview: headline numbers against the previous period, one chart for the chosen
// number, realtime, findings, channels, pages, countries, devices and the purchase steps.
import { useState } from 'react';
import { appUrl, route } from '../../router.jsx';
import { DataTable, Delta, Funnel, InsightsPage, LineChart, format } from './_shell.jsx';

const KPIS = [
  ['users', 'Users', 'int'], ['new_users', 'New users', 'int'], ['sessions', 'Visits', 'int'], ['engagement_rate', 'Engagement rate', 'pct'], ['engagement_time', 'Time per user', 'secs'],
  ['conversion_rate', 'Conversion rate', 'pct'], ['orders', 'Orders', 'int'], ['revenue', 'Revenue', 'money'], ['aov', 'Average order', 'money'], ['revenue_per_user', 'Revenue per user', 'money'],
];
const HELP = {
  users: 'People (browsers) who visited.', new_users: 'People on their first visit.', sessions: 'A visit ends after 30 minutes without activity.',
  engagement_rate: 'Visits of 10 seconds or more, with 2 or more pages, or an order.', engagement_time: 'Time from the first to the last activity of each visit, per user.',
  conversion_rate: 'Visits with an order.', orders: 'Orders placed in a recorded visit.', revenue: 'Order totals.', aov: 'Revenue per order.', revenue_per_user: 'Revenue per user.',
};

export default function Overview(props) {
  const { kpis, daily, channels, pages, countries, devices, funnel, live, findings, currency, period } = props;
  const bots = props.bots || [];
  const botVisits = bots.reduce((n, b) => n + b.visits, 0);
  const [metric, setMetric] = useState('sessions');
  const kind = KPIS.find((k) => k[0] === metric)[2];
  const totalVisits = Math.max(1, kpis.now.sessions);
  const deviceTotal = Math.max(1, devices.reduce((s, d) => s + d.sessions, 0));
  const view = (report) => appUrl(route('app.insights.view', { report }));
  return (
    <InsightsPage title="Insights" props={props}>
      <div className="in-stack">
        <s-section heading="Store overview">
          <div className="in-kpis">
            {KPIS.map(([key, label, k]) => (
              <button type="button" key={key} className={`in-kpi ${metric === key ? 'on' : ''}`} onClick={() => setMetric(key)} title={HELP[key]}>
                <div className="l">{label}</div>
                <div className="v">{format(k, kpis.now[key], currency)}</div>
                {period.compare && <div className="d"><Delta now={kpis.now[key]} prev={kpis.prev[key]} /> <span className="in-muted">vs {format(k, kpis.prev[key], currency)}</span></div>}
              </button>
            ))}
          </div>
          <LineChart days={daily.days} values={daily.now.map((d) => d[metric])} prev={period.compare ? daily.prev.map((d) => d[metric]) : null} kind={kind} currency={currency} label={KPIS.find((k) => k[0] === metric)[1]} />
        </s-section>

        <div className="in-grid3">
          <s-section heading="Realtime">
            <p style={{ display: 'flex', alignItems: 'baseline', gap: 8, margin: '0 0 8px' }}><span className="in-dot" /><b style={{ fontSize: 34 }}>{live}</b><span className="in-muted">{live === 1 ? 'visitor' : 'visitors'} in the last 30 minutes</span></p>
            <s-button href={appUrl(route('app.insights.realtime'))}>Open Realtime</s-button>
          </s-section>
          <s-section heading="Insights for you">
            {findings.length ? findings.map((f, i) => (
              <div className="in-find" key={i}><div className="ic" aria-hidden="true">{f.icon}</div><div><b>{f.title}</b> {f.text}</div></div>
            )) : <p className="in-muted in-small">Findings show here once there are enough visits to compare (about 30 per channel or device).</p>}
          </s-section>
        </div>

        <s-section heading="Bots left out">
          <p className="in-small" style={{ marginTop: 0 }}>
            {botVisits ? <><b>{format('int', botVisits)}</b> {botVisits === 1 ? 'visit' : 'visits'} from crawlers, page checkers and headless browsers in this period. They aren't counted in any report, as in Shopify's sessions. </>
              : 'No bot visits in this period. '}
            <span className="in-muted">Bots are recognised by their user agent from December 16, 2026 on; a bot that poses as an ordinary browser can't be told apart.</span>
          </p>
          {bots.length > 0 && <DataTable first="Bot" barColumn={1} rows={bots.map((b) => ({ key: b.label, label: b.label, group: b.group, visits: b.visits, pageviews: b.pageviews }))} currency={currency}
            columns={[{ key: 'group', label: 'Kind' }, { key: 'visits', label: 'Visits', format: 'int' }, { key: 'pageviews', label: 'Page views', format: 'int' }]} />}
        </s-section>

        <div className="in-grid2">
          <s-section heading="How shoppers find you">
            <DataTable first="Channel" rows={channels.slice(0, 7)} currency={currency} colors={props.channelColors}
              columns={[{ key: 'sessions', label: 'Visits', format: 'int' }, { key: 'conversion_rate', label: 'Conv. rate', format: 'pct' }, { key: 'revenue', label: 'Revenue', format: 'money' }]} />
            <p className="in-small"><a href={view('traffic')}>Traffic and channels</a></p>
          </s-section>
          <s-section heading="Top pages">
            <DataTable first="Page" rows={pages} columns={[{ key: 'views', label: 'Views', format: 'int' }, { key: 'users', label: 'Users', format: 'int' }]} empty="Pages show here from new visits on (page paths are recorded from this update)." />
            <p className="in-small"><a href={view('pages')}>Pages</a></p>
          </s-section>
        </div>

        <div className="in-grid2">
          <s-section heading="Where visitors are">
            {countries.length ? countries.map((c) => (
              <div key={c.key ?? 'unknown'} style={{ marginBottom: 6 }}>
                <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 13 }}><span>{c.label}</span><span className="in-muted">{format('int', c.users)} users · {format('pct', (100 * c.sessions) / totalVisits)}</span></div>
                <div className="in-split"><span style={{ width: `${(100 * c.sessions) / totalVisits}%`, background: '#5b45f0' }} /></div>
              </div>
            )) : <p className="in-muted in-small">No visits yet.</p>}
            <p className="in-small"><a href={view('geo')}>Countries</a></p>
          </s-section>
          <s-section heading="Devices">
            {devices.map((d) => (
              <div key={d.key ?? 'unknown'} style={{ marginBottom: 8 }}>
                <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 13 }}><b>{d.label}</b><span className="in-muted">{format('pct', (100 * d.sessions) / deviceTotal)} of visits · converts {format('pct', d.conversion_rate)}</span></div>
                <div className="in-split"><span style={{ width: `${(100 * d.sessions) / deviceTotal}%`, background: '#a99cf7' }} /></div>
              </div>
            ))}
            <p className="in-small"><a href={view('tech')}>Devices</a></p>
          </s-section>
        </div>

        <s-section heading="Purchase journey">
          <p className="in-muted in-small" style={{ marginTop: 0 }}>Visits that reached each step.</p>
          <Funnel steps={funnel} />
          <p className="in-small"><a href={appUrl(route('app.insights.checkout'))}>Shopping and checkout</a></p>
        </s-section>
      </div>
    </InsightsPage>
  );
}
