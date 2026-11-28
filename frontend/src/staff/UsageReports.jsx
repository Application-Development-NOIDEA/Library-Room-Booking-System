import { useCallback, useEffect, useState } from 'react';
import { staffUsageApi } from './staffService';
import './UsageReports.css';

const TZ = 'Asia/Kuala_Lumpur';
const TODAY = new Intl.DateTimeFormat('en-CA', { timeZone: TZ }).format(new Date());

function daysBefore(date, days) {
  const d = new Date(`${date}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() - days);
  return d.toISOString().slice(0, 10);
}

const PERIODS = [
  { id: '7', label: 'Last 7 days', range: () => [daysBefore(TODAY, 6), TODAY] },
  { id: '30', label: 'Last 30 days', range: () => [daysBefore(TODAY, 29), TODAY] },
  { id: 'month', label: 'This month', range: () => [`${TODAY.slice(0, 8)}01`, TODAY] },
  { id: 'custom', label: 'Custom' },
];

const ROOM_TYPES = [
  ['', 'All room types'],
  ['discussion', 'Discussion Rooms'],
  ['carrel', 'Carrel Rooms'],
  ['seminar', 'Seminar Room'],
  ['viewing', 'Viewing Room'],
  ['lab', 'Information Searching Lab'],
];

const shortDate = (iso) =>
  new Date(`${iso}T00:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
const hourLabel = (h) => (h === 12 ? '12 PM' : h > 12 ? `${h - 12} PM` : `${h} AM`);

/**
 * A single-series bar chart: one hue, thin bars with a 2px gap, rounded tops,
 * a hover tooltip, and only the highest bar labelled.
 */
function BarChart({ data, label, height = 160, everyNthLabel = 1 }) {
  const [hover, setHover] = useState(null);
  const max = Math.max(1, ...data.map((d) => d.value));
  const peak = data.findIndex((d) => d.value === max && d.value > 0);

  return (
    <figure className="ur-chart" aria-label={label}>
      <div className="ur-chart-plot" style={{ height }}>
        <span className="ur-chart-max">{max}</span>
        <div className="ur-chart-bars" onMouseLeave={() => setHover(null)}>
          {data.map((d, i) => (
            <div
              key={d.key}
              className={`ur-bar-slot ${hover === i ? 'is-hover' : ''}`}
              onMouseEnter={() => setHover(i)}
              onFocus={() => setHover(i)}
              onBlur={() => setHover(null)}
              tabIndex={0}
              aria-label={`${d.tip}: ${d.value}`}
            >
              <div className="ur-bar" style={{ height: `${(d.value / max) * 100}%` }}>
                {i === peak && <span className="ur-bar-peak">{d.value}</span>}
              </div>
              {hover === i && (
                <div className="ur-tooltip" role="tooltip">
                  <strong>{d.value}</strong> {d.unit ?? 'bookings'}
                  <span>{d.tip}</span>
                </div>
              )}
            </div>
          ))}
        </div>
      </div>
      <div className="ur-chart-axis">
        {data.map((d, i) => (
          <span key={d.key}>{i % everyNthLabel === 0 ? d.label : ''}</span>
        ))}
      </div>
    </figure>
  );
}

function toCsv(rows, columns) {
  const escape = (v) => `"${String(v ?? '').replace(/"/g, '""')}"`;
  return [columns.map(([, title]) => escape(title)).join(','), ...rows.map((r) => columns.map(([key]) => escape(r[key])).join(','))].join('\n');
}

/** Staff "Usage Reports": how rooms are used over a period, with charts and a CSV download. */
export default function UsageReports({ token }) {
  const [period, setPeriod] = useState('30');
  const [from, setFrom] = useState(daysBefore(TODAY, 29));
  const [to, setTo] = useState(TODAY);
  const [type, setType] = useState('');
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      setData(await staffUsageApi.usage(token, { from, to, type }));
    } catch (e) {
      setError(e.message);
    } finally {
      setLoading(false);
    }
  }, [token, from, to, type]);

  useEffect(() => {
    load();
  }, [load]);

  function choosePeriod(id) {
    setPeriod(id);
    const option = PERIODS.find((p) => p.id === id);
    if (option.range) {
      const [start, end] = option.range();
      setFrom(start);
      setTo(end);
    }
  }

  function downloadCsv() {
    if (!data) return;
    const csv = [
      `PSZ Room Booking usage report,${data.from} to ${data.to}`,
      '',
      'By room type',
      toCsv(data.by_type, [['label', 'Room type'], ['rooms', 'Rooms'], ['bookings', 'Bookings'], ['hours', 'Hours booked'], ['occupancy', 'Occupancy %'], ['no_shows', 'No-shows'], ['cancelled', 'Cancelled']]),
      '',
      'Most used rooms',
      toCsv(data.top_rooms, [['room_name', 'Room'], ['room_code', 'Code'], ['bookings', 'Bookings'], ['hours', 'Hours booked'], ['occupancy', 'Occupancy %'], ['no_shows', 'No-shows']]),
      '',
      'Bookings per day',
      toCsv(data.daily, [['date', 'Date'], ['bookings', 'Bookings']]),
    ].join('\n');

    const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = `psz-usage-${data.from}-to-${data.to}.csv`;
    link.click();
    URL.revokeObjectURL(url);
  }

  const t = data?.totals;
  const dailyStep = data ? Math.max(1, Math.ceil(data.daily.length / 10)) : 1;

  return (
    <section className="staff-panel usage-reports">
      <div className="staff-panel-heading">
        <div>
          <h2>Usage Reports</h2>
          <p className="staff-muted">How the rooms are used: bookings, busy times, no-shows and the most used rooms.</p>
        </div>
        <button type="button" className="staff-secondary" onClick={downloadCsv} disabled={!data || loading}>
          Download CSV
        </button>
      </div>

      {/* Filters */}
      <div className="ur-filters">
        <div className="ur-periods" role="group" aria-label="Period">
          {PERIODS.map((p) => (
            <button key={p.id} type="button" className={`ur-chip ${period === p.id ? 'is-active' : ''}`} onClick={() => choosePeriod(p.id)}>
              {p.label}
            </button>
          ))}
        </div>
        {period === 'custom' && (
          <div className="ur-dates">
            <input className="staff-input" type="date" value={from} max={to} onChange={(e) => e.target.value && setFrom(e.target.value)} aria-label="From" />
            <span>to</span>
            <input className="staff-input" type="date" value={to} min={from} max={TODAY} onChange={(e) => e.target.value && setTo(e.target.value)} aria-label="To" />
          </div>
        )}
        <select className="staff-input ur-type" value={type} onChange={(e) => setType(e.target.value)} aria-label="Room type">
          {ROOM_TYPES.map(([id, name]) => (
            <option key={id} value={id}>{name}</option>
          ))}
        </select>
      </div>

      {error && <div className="staff-notice" role="alert">{error}</div>}
      {loading && !data && <div className="staff-empty">Loading usage…</div>}

      {data && (
        <div className={loading ? 'ur-body is-loading' : 'ur-body'}>
          <p className="staff-muted ur-period">
            {shortDate(data.from)} – {shortDate(data.to)} · {data.days} days
          </p>

          {/* Headline numbers */}
          <div className="ur-kpis">
            <div><strong>{t.bookings}</strong><span>Bookings</span></div>
            <div><strong>{t.hours}</strong><span>Hours booked</span></div>
            <div><strong>{t.occupancy}%</strong><span>Occupancy</span></div>
            <div><strong>{t.no_show_rate}%</strong><span>No-show rate ({t.no_shows})</span></div>
            <div><strong>{t.cancel_rate}%</strong><span>Cancelled ({t.cancelled})</span></div>
            <div><strong>{t.students}</strong><span>Students</span></div>
          </div>

          {t.bookings === 0 ? (
            <div className="staff-empty">No bookings in this period.</div>
          ) : (
            <>
              <div className="ur-card">
                <h3>Bookings per day</h3>
                <BarChart
                  label="Bookings per day"
                  everyNthLabel={dailyStep}
                  data={data.daily.map((d) => ({ key: d.date, label: shortDate(d.date), tip: shortDate(d.date), value: d.bookings }))}
                />
              </div>

              <div className="ur-grid">
                <div className="ur-card">
                  <h3>Busiest hours</h3>
                  <p className="ur-note">Bookings running in each hour</p>
                  <BarChart
                    label="Busiest hours"
                    height={140}
                    everyNthLabel={2}
                    data={data.by_hour.map((h) => ({ key: h.hour, label: hourLabel(h.hour), tip: `${hourLabel(h.hour)} – ${hourLabel(h.hour + 1)}`, value: h.bookings }))}
                  />
                </div>
                <div className="ur-card">
                  <h3>Busiest days</h3>
                  <p className="ur-note">Bookings by day of the week</p>
                  <BarChart
                    label="Busiest days"
                    height={140}
                    data={data.by_weekday.map((d) => ({ key: d.day, label: d.day, tip: d.day, value: d.bookings }))}
                  />
                </div>
              </div>

              <div className="ur-grid">
                <div className="ur-card">
                  <h3>By room type</h3>
                  <table className="staff-table ur-table">
                    <thead>
                      <tr><th>Room type</th><th>Bookings</th><th>Hours</th><th>Occupancy</th><th>No-shows</th></tr>
                    </thead>
                    <tbody>
                      {data.by_type.map((r) => (
                        <tr key={r.type}>
                          <td>{r.label}<small>{r.rooms} {r.rooms === 1 ? 'room' : 'rooms'}</small></td>
                          <td>{r.bookings}</td>
                          <td>{r.hours}</td>
                          <td>
                            <div className="ur-meter" aria-hidden="true"><div style={{ width: `${Math.min(100, r.occupancy)}%` }} /></div>
                            {r.occupancy}%
                          </td>
                          <td>{r.no_shows}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>

                <div className="ur-card">
                  <h3>Most used rooms</h3>
                  <table className="staff-table ur-table">
                    <thead>
                      <tr><th>Room</th><th>Bookings</th><th>Hours</th><th>Occupancy</th></tr>
                    </thead>
                    <tbody>
                      {data.top_rooms.map((r) => (
                        <tr key={r.room_code}>
                          <td>{r.room_name}<small>{r.room_code}</small></td>
                          <td>{r.bookings}</td>
                          <td>{r.hours}</td>
                          <td>{r.occupancy}%</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            </>
          )}
        </div>
      )}
    </section>
  );
}