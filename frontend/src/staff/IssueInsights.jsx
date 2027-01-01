import { useCallback, useEffect, useState } from 'react';
import { staffApi } from './staffService';
import './IssueInsights.css';

/* KAN-40 "Frequent issues" (Issue Reports tab) and KAN-42 dashboard widgets. */

// Fixed column order, same ids as IssueReport::CATEGORIES on the backend
const CATEGORIES = [
  ['lighting', 'Lighting'], ['air_conditioning', 'Aircon'], ['furniture', 'Furniture'],
  ['power', 'Power'], ['display', 'Display'], ['wifi', 'Wi-Fi'],
  ['cleanliness', 'Cleaning'], ['other', 'Other'],
];
const PERIODS = [[7, '7 days'], [30, '30 days'], [90, '90 days']];
const ROOMS_SHOWN = 10;

// One hue, light -> dark: 1, 2, 3, 4, 5+ reports
const level = (n) => (n <= 0 ? 0 : Math.min(n, 5));

function niceDate(date) {
  return new Date(`${date}T00:00:00`).toLocaleDateString('en-MY', { day: 'numeric', month: 'short' });
}

function useInsights(token, days, refreshKey) {
  const [data, setData] = useState(null);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    try {
      setData(await staffApi.issueInsights(token, days));
      setError('');
    } catch (err) {
      setError(err.message);
    }
  }, [token, days]);

  useEffect(() => {
    load();
  }, [load, refreshKey]);

  return { data, error, reload: load };
}

function UrgentTag() {
  return <span className="ii-urgent"><span aria-hidden="true">!</span> Urgent</span>;
}

function HotspotList({ hotspots, limit, onPick }) {
  const items = hotspots.slice(0, limit);
  if (!items.length) return <p className="ii-empty">No repeated problems in this period.</p>;

  return (
    <ol className="ii-hotspots">
      {items.map((h) => (
        <li key={`${h.room_id}-${h.category}`}>
          <button type="button" onClick={() => onPick?.(h)} disabled={!onPick}>
            <span className="ii-hotspot-name">
              <strong>{h.room_code}</strong> · {h.label}
            </span>
            <span className="ii-hotspot-meta">
              {h.count} reports · {h.open ? `${h.open} open` : 'all resolved'} · last {niceDate(h.last_reported)}
            </span>
            {h.urgent && <UrgentTag />}
          </button>
        </li>
      ))}
    </ol>
  );
}

/* ---------------------------------------------------------------- KAN-40 */

/** Issue Reports tab: which rooms keep having which problems. Clicking filters the table below. */
export function FrequentIssues({ token, refreshKey, filter, onFilter }) {
  const [days, setDays] = useState(30);
  const [showAll, setShowAll] = useState(false);
  const { data, error } = useInsights(token, days, refreshKey);

  const columns = data
    ? CATEGORIES.filter(([id]) => data.categories.some((c) => c.category === id))
    : [];
  const rooms = data ? (showAll ? data.rooms : data.rooms.slice(0, ROOMS_SHOWN)) : [];
  const pick = (room, category, labelText) =>
    onFilter({ room_id: room.room_id, room_code: room.room_code, category, label: labelText });

  return (
    <section className="staff-panel ii-panel">
      <div className="staff-panel-heading">
        <div>
          <h2>Frequent issues</h2>
          <p className="staff-muted">
            {data ? `${data.total} ${data.total === 1 ? 'report' : 'reports'} from ${niceDate(data.from)} to ${niceDate(data.to)}, by room and problem.` : 'Loading…'}
          </p>
        </div>
        <div className="ii-periods" role="group" aria-label="Period">
          {PERIODS.map(([value, text]) => (
            <button
              key={value}
              type="button"
              className={days === value ? 'active' : ''}
              aria-pressed={days === value}
              onClick={() => setDays(value)}
            >
              {text}
            </button>
          ))}
        </div>
      </div>

      {error && <p className="ii-error" role="alert">{error}</p>}

      {data && data.total === 0 && <p className="ii-empty">No issue reports in this period.</p>}

      {data && data.total > 0 && (
        <div className="ii-layout">
          <div>
            <h3 className="ii-subhead">Repeated problems</h3>
            <HotspotList
              hotspots={data.hotspots}
              limit={6}
              onPick={(h) => pick(h, h.category, h.label)}
            />
            <h3 className="ii-subhead">By problem</h3>
            <ul className="ii-bars">
              {data.categories.map((c) => (
                <li key={c.category}>
                  <span>{c.label}</span>
                  <span className="ii-bar-track" aria-hidden="true">
                    <span style={{ width: `${(c.count / data.categories[0].count) * 100}%` }} />
                  </span>
                  <strong>{c.count}</strong>
                </li>
              ))}
            </ul>
          </div>

          <div className="ii-heat-wrap">
            <h3 className="ii-subhead">Room × problem</h3>
            <div className="staff-table-scroll">
              <table className="ii-heat">
                <thead>
                  <tr>
                    <th scope="col">Room</th>
                    {columns.map(([id, name]) => <th key={id} scope="col" title={name}>{name}</th>)}
                    <th scope="col">Total</th>
                  </tr>
                </thead>
                <tbody>
                  {rooms.map((room) => (
                    <tr key={room.room_id}>
                      <th scope="row" title={room.room_name}>{room.room_code}</th>
                      {columns.map(([id, name]) => {
                        const n = room.counts[id] ?? 0;
                        const active = filter && filter.room_id === room.room_id && filter.category === id;
                        return (
                          <td key={id}>
                            {n > 0 ? (
                              <button
                                type="button"
                                className={`ii-cell ii-l${level(n)} ${active ? 'is-active' : ''}`}
                                data-tip={`${room.room_code} · ${name}: ${n} report${n === 1 ? '' : 's'}`}
                                aria-label={`${room.room_code}, ${name}: ${n} reports. Show them.`}
                                onClick={() => pick(room, id, name)}
                              >
                                {n}
                              </button>
                            ) : (
                              <span className="ii-cell ii-l0" aria-label="none">·</span>
                            )}
                          </td>
                        );
                      })}
                      <td className="ii-total">
                        {room.total}
                        {room.open > 0 && <small>{room.open} open</small>}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="ii-legend" aria-hidden="true">
              <span>Fewer</span>
              {[1, 2, 3, 4, 5].map((n) => <i key={n} className={`ii-l${n}`} />)}
              <span>More (5+)</span>
            </div>
            {data.rooms.length > ROOMS_SHOWN && (
              <button type="button" className="staff-text-button" onClick={() => setShowAll((v) => !v)}>
                {showAll ? 'Show fewer rooms' : `Show all ${data.rooms.length} rooms`}
              </button>
            )}
          </div>
        </div>
      )}
    </section>
  );
}

/* ---------------------------------------------------------------- KAN-42 */

function MiniStat({ label, value, hint, tone, onClick }) {
  return (
    <button type="button" className={`ii-mini ${tone ?? ''}`} onClick={onClick}>
      <strong>{value}</strong>
      <span>{label}</span>
      {hint && <small>{hint}</small>}
    </button>
  );
}

/** Staff dashboard: facility issue numbers + the latest AI summary. */
export function IssueWidgets({ token, refreshKey, onGo, onPickHotspot }) {
  const { data, error, reload } = useInsights(token, 30, refreshKey);
  const [working, setWorking] = useState(false);
  const [genError, setGenError] = useState('');

  async function generateWeek() {
    const today = data?.to;
    if (!today) return;
    const start = new Date(`${today}T00:00:00Z`);
    start.setUTCDate(start.getUTCDate() - 6);
    setWorking(true);
    setGenError('');
    try {
      await staffApi.generateReportSummary(token, start.toISOString().slice(0, 10), today);
      await reload();
    } catch (err) {
      setGenError(err.message);
    } finally {
      setWorking(false);
    }
  }

  const w = data?.widgets;
  const s = data?.latest_summary;
  const dash = (v) => (data ? v : '…');

  return (
    <div className="staff-grid-two ii-widgets">
      <section className="staff-panel">
        <div className="staff-panel-heading">
          <h2>Facility issues</h2>
          <button className="staff-text-button" type="button" onClick={() => onGo('reports')}>
            All reports →
          </button>
        </div>
        {error && <p className="ii-error" role="alert">{error}</p>}

        <div className="ii-minis">
          <MiniStat label="Open" value={dash(w?.open)} hint={w ? `${w.in_progress} in progress` : ''} onClick={() => onGo('reports')} />
          <MiniStat label="Urgent" value={dash(w?.urgent_open)} hint="High severity, open" tone={w?.urgent_open ? 'is-urgent' : ''} onClick={() => onGo('reports')} />
          <MiniStat label="Needs review" value={dash(w?.needs_review)} hint="AI was unsure" tone={w?.needs_review ? 'is-review' : ''} onClick={() => onGo('analyzer')} />
          <MiniStat label="New this week" value={dash(w?.new_week)} hint={w ? `${w.new_today} today` : ''} onClick={() => onGo('reports')} />
        </div>

        <h3 className="ii-subhead">Repeated problems · last 30 days</h3>
        {data ? (
          <HotspotList hotspots={data.hotspots} limit={3} onPick={onPickHotspot} />
        ) : (
          <p className="ii-empty">Loading…</p>
        )}
      </section>

      <section className="staff-panel ii-summary">
        <div className="staff-panel-heading">
          <h2>Latest AI summary</h2>
          <button className="staff-text-button" type="button" onClick={() => onGo('analyzer')}>
            AI Report Analyzer →
          </button>
        </div>

        {!data && <p className="ii-empty">Loading…</p>}

        {data && s && (
          <>
            <p className="ii-summary-meta">
              <span className={`ii-source ${s.source === 'ai' ? 'is-ai' : ''}`}>
                {s.source === 'ai' ? '✦ AI' : 'Rule-based'}
              </span>
              {niceDate(s.period_start)} – {niceDate(s.period_end)} · {s.total} {s.total === 1 ? 'report' : 'reports'}
            </p>
            <p className="ii-summary-text">{s.summary}</p>
            {s.actions.length > 0 && (
              <>
                <h3 className="ii-subhead">Suggested next steps</h3>
                <ul className="ii-actions">
                  {s.actions.slice(0, 3).map((a) => <li key={a}>{a}</li>)}
                </ul>
              </>
            )}
            <button type="button" className="staff-text-button" disabled={working} onClick={generateWeek}>
              {working ? 'Summarising…' : '↻ Summarise the last 7 days'}
            </button>
          </>
        )}

        {data && !s && (
          <div className="ii-summary-empty">
            <p>No AI summary yet. Summarise the last 7 days of reports to see trends and suggested actions here.</p>
            <button type="button" className="staff-primary" disabled={working} onClick={generateWeek}>
              {working ? 'Summarising…' : 'Summarise last 7 days'}
            </button>
          </div>
        )}
        {genError && <p className="ii-error" role="alert">{genError}</p>}
      </section>
    </div>
  );
}
