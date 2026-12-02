// Insights › a table report (Traffic and channels, Campaigns, Pages, Landing pages, Site search,
// Product performance, Sales, Countries, Devices, New and returning): chart, tabs, table.
import { InsightsPage, LineChart, DataTable, QueryTabs } from './_shell.jsx';

const NOTES = {
  traffic: 'Channels: UTM tags first (utm_medium cpc or paid → paid search or social, email → Email), then click ids (gclid → Paid search, fbclid → social), then the referring site (search engines → Organic search; Instagram, Facebook, TikTok, Pinterest… → Organic social; ChatGPT, Perplexity, Gemini, Copilot, Claude → AI assistants; any other site → Referral). No referrer → Direct.',
  campaigns: 'Add ?utm_source=…&utm_medium=…&utm_campaign=… to the links in your ads and emails to see them here.',
  search: '"No results" is known for searches recorded from this update on.',
  pages: 'Page paths are recorded from this update on. Checkout, order and account pages are grouped (their addresses hold private codes).',
  landing: 'Bounce: a visit that wasn\'t engaged (under 10 seconds, one page, no order).',
  geo: 'From the market at checkout when there is one, else the country of the visitor\'s time zone. Visits before this update show as Unknown.',
  tech: 'Browser, system and screen width are recorded for visits from this update on.',
  products: 'Added to cart and Bought: share of the visits that viewed the product.',
  loyalty: 'A returning visitor visited before (on the same browser).',
};

export default function Report(props) {
  const { report, title, description, tabs, tab, columns, rows, totals, first, daily, chartMetric, currency, period, colors } = props;
  const chartKind = chartMetric === 'revenue' ? 'money' : 'int';
  return (
    <InsightsPage title={title} props={props} exportable>
      <div className="in-stack">
        <s-section>
          <p className="in-muted" style={{ marginTop: 0 }}>{description}</p>
          {tabs.length > 0 && <QueryTabs tabs={tabs} current={tab} />}
          {daily && (
            <LineChart days={daily.days} values={daily.now.map((d) => d[chartMetric])} prev={period.compare ? daily.prev.map((d) => d[chartMetric]) : null}
              kind={chartKind} currency={currency} label={chartMetric === 'revenue' ? 'Revenue' : 'Visits'} height={180} />
          )}
        </s-section>
        <s-section>
          <DataTable first={first} columns={columns} rows={rows} totals={totals} currency={currency} colors={colors || null} />
          {NOTES[report] && <p className="in-muted in-small" style={{ marginBottom: 0 }}>{NOTES[report]}</p>}
        </s-section>
      </div>
    </InsightsPage>
  );
}
