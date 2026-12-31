import { useEffect, useState } from 'react';
import { listAuditLogs } from './staffService';
import './AuditLogs.css';

const EMPTY_FILTERS = { from: '', to: '', action: '', search: '' };
const TIME_ZONE = 'Asia/Kuala_Lumpur';

function localDate(value) {
  const parts = new Intl.DateTimeFormat('en-GB', {
    timeZone: TIME_ZONE, year: 'numeric', month: '2-digit', day: '2-digit',
  }).formatToParts(value);
  const get = key => parts.find(part => part.type === key)?.value;
  return `${get('year')}-${get('month')}-${get('day')}`;
}

function formatDateTime(value) {
  if (!value) return { date: 'Not recorded', time: '' };
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return { date: 'Not recorded', time: '' };
  return {
    date: new Intl.DateTimeFormat('en-GB', {
      timeZone: TIME_ZONE, day: 'numeric', month: 'short', year: 'numeric',
    }).format(date),
    time: new Intl.DateTimeFormat('en-GB', {
      timeZone: TIME_ZONE, hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true,
    }).format(date).toUpperCase(),
  };
}

export function auditFiltersFromUrl() {
  const params = new URLSearchParams(window.location.search);
  return {
    ...EMPTY_FILTERS,
    ...Object.fromEntries(Object.keys(EMPTY_FILTERS).map(key => [key, params.get(key) || ''])),
  };
}

function FilterIcon() {
  return <svg viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true"><path d="M3 6h18M7 12h10M10 18h4" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round"/></svg>;
}

function Stat({ label, value, hint, attention = false }) {
  return (
    <div className={`audit-stat ${attention ? 'audit-stat-attention' : ''}`}>
      <span>{label}</span>
      <strong>{value == null ? '—' : Number(value).toLocaleString('en-MY')}</strong>
      <small>{hint}</small>
    </div>
  );
}

function actionStyle(action) {
  if (['login_failed', 'login_locked', 'no_show', 'extension_rejected', 'extension_declined'].includes(action)) return 'attention';
  if (['login', 'check_in', 'check_out', 'extension_approved'].includes(action)) return 'success';
  return 'neutral';
}

export default function AuditLogs({ token, initialFilters = {}, refreshKey = 0 }) {
  const [filters, setFilters] = useState(() => ({ ...EMPTY_FILTERS, ...initialFilters }));
  const [searchDraft, setSearchDraft] = useState(filters.search);
  const [page, setPage] = useState(1);
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [retry, setRetry] = useState(0);
  const [loadedRefreshKey, setLoadedRefreshKey] = useState(refreshKey);
  const refreshing = loading || loadedRefreshKey !== refreshKey;
  const invalidRange = Boolean(filters.from && filters.to && filters.from > filters.to);

  useEffect(() => {
    if (invalidRange) return;
    let active = true;
    listAuditLogs(token, { ...filters, page })
      .then(result => {
        if (!active) return;
        if (page > result.last_page) {
          setPage(result.last_page);
          return;
        }
        setData(result);
        setError('');
        setLoading(false);
        setLoadedRefreshKey(refreshKey);
      })
      .catch(err => {
        if (!active) return;
        setData(null);
        setError(err.message);
        setLoading(false);
        setLoadedRefreshKey(refreshKey);
      });
    return () => { active = false; };
  }, [token, filters, page, refreshKey, retry, invalidRange]);

  function update(changes) {
    setLoading(true);
    setError('');
    setPage(1);
    setFilters(previous => ({ ...previous, ...changes }));
  }

  function clear() {
    setSearchDraft('');
    update(EMPTY_FILTERS);
  }

  function datePreset(which) {
    const today = new Date();
    const date = localDate(today);
    const day = new Date(`${date}T12:00:00Z`);
    if (which === 'yesterday') {
      day.setUTCDate(day.getUTCDate() - 1);
      const yesterday = day.toISOString().slice(0, 10);
      update({ from: yesterday, to: yesterday });
    } else {
      update({ from: date, to: date });
    }
  }

  function go(next) {
    setLoading(true);
    setError('');
    setPage(next);
  }

  const options = data?.actions ?? [];
  const hasFilters = Boolean(filters.from || filters.to || filters.action || filters.search);
  const records = data?.records ?? [];

  return (
    <div className="audit-view">
      <div className="audit-stats" aria-label="Audit activity overview">
        <Stat label="Total audit records" value={data?.stats?.total} hint="All recorded events" />
        <Stat label="Today's activity" value={data?.stats?.today} hint="Recorded today (MYT)" />
        <Stat label="Failed logins today" value={data?.stats?.failed_today} hint="Unsuccessful sign-ins" attention />
      </div>

      <section className="staff-panel audit-panel" aria-labelledby="audit-title">
        <div className="staff-panel-heading audit-panel-heading">
          <div>
            <div className="audit-title-row"><span className="audit-title-icon"><FilterIcon /></span><h2 id="audit-title">Audit history</h2></div>
            <p className="staff-muted audit-intro">Read-only records, newest first. Times are shown in Malaysia time (MYT).</p>
          </div>
          <span className="audit-private"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2" stroke="currentColor" strokeWidth="1.8"/><path d="M8 10V6a4 4 0 0 1 8 0v4" stroke="currentColor" strokeWidth="1.8"/></svg> Staff only</span>
        </div>

        <div className="audit-filters">
          <form className="audit-search-form" onSubmit={event => { event.preventDefault(); update({ search: searchDraft.trim() }); }}>
            <label htmlFor="audit-search">Search records</label>
            <div className="audit-search-box">
              <svg viewBox="0 0 24 24" width="18" height="18" fill="none" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5" stroke="currentColor" strokeWidth="1.8"/><path d="m16 16 4 4" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round"/></svg>
              <input id="audit-search" value={searchDraft} onChange={event => setSearchDraft(event.target.value)} maxLength={120} placeholder="Actor, action or record ID" />
              <button type="submit">Search</button>
            </div>
          </form>
          <label className="audit-filter-field">Action
            <select value={filters.action} onChange={event => update({ action: event.target.value })}>
              <option value="">All actions</option>
              {filters.action && !options.some(option => option.value === filters.action) && (
                <option value={filters.action}>{filters.action.replaceAll('_', ' ')}</option>
              )}
              {options.map(option => <option key={option.value} value={option.value}>{option.label}</option>)}
            </select>
          </label>
          <label className="audit-filter-field">From
            <input type="date" value={filters.from} onChange={event => update({ from: event.target.value })} />
          </label>
          <label className="audit-filter-field">To
            <input type="date" value={filters.to} onChange={event => update({ to: event.target.value })} />
          </label>
        </div>
        <div className="audit-filter-tools">
          <button type="button" className="audit-filter-chip" onClick={() => datePreset('today')}>Today</button>
          <button type="button" className="audit-filter-chip" onClick={() => datePreset('yesterday')}>Yesterday</button>
          {hasFilters && <button type="button" className="staff-text-button" onClick={clear}>Clear filters</button>}
          <span className="audit-filter-count">{!refreshing && !error && !invalidRange && data ? `${data.total.toLocaleString('en-MY')} matching records` : ''}</span>
        </div>
        {invalidRange ? (
          <div className="audit-error" role="alert">The end date must be on or after the start date.</div>
        ) : error ? (
          <div className="audit-error" role="alert">{error}<button className="staff-secondary" onClick={() => { setError(''); setLoading(true); setRetry(value => value + 1); }}>Try again</button></div>
        ) : refreshing ? (
          <div className="staff-empty audit-loading" role="status">Loading audit records…</div>
        ) : records.length === 0 ? (
          <div className="staff-empty audit-empty"><strong>No matching audit records</strong><span>{hasFilters ? 'Try clearing or changing your filters.' : 'Audited activities will appear here as they are recorded.'}</span></div>
        ) : (
          <div className="staff-table-scroll">
            <table className="staff-table audit-table">
              <thead><tr><th scope="col">Record</th><th scope="col">Date & time (MYT)</th><th scope="col">Action</th><th scope="col">Actor</th><th scope="col">Subject</th></tr></thead>
              <tbody>
                {records.map(record => {
                  const dateTime = formatDateTime(record.created_at);
                  return (
                    <tr key={record.id}>
                      <td><span className="audit-record-id">#{record.id}</span></td>
                      <td><strong>{dateTime.date}</strong>{dateTime.time && <small>{dateTime.time}</small>}</td>
                      <td><span className={`audit-action audit-action-${actionStyle(record.action)}`}>{record.action_label}</span>{record.change && <small>{record.change}</small>}</td>
                      <td><strong>{record.actor_name}</strong><small>{record.actor_role || 'Not recorded'}</small></td>
                      <td>{record.subject_type ? <>{record.subject_type}{record.subject_id != null && <small>#{record.subject_id}</small>}</> : <span className="staff-muted">—</span>}</td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}

        {!refreshing && !error && !invalidRange && data?.total > 0 && (
          <div className="audit-pagination">
            <span>Showing {data.first_item}–{data.last_item} of {data.total.toLocaleString('en-MY')} records</span>
            <div>
              <button type="button" className="staff-secondary" disabled={page <= 1} onClick={() => go(page - 1)}>‹ Previous</button>
              <span aria-live="polite">Page {page} of {data.last_page}</span>
              <button type="button" className="staff-secondary" disabled={page >= data.last_page} onClick={() => go(page + 1)}>Next ›</button>
            </div>
          </div>
        )}
      </section>
    </div>
  );
}
