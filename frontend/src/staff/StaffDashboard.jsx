import { useCallback, useEffect, useMemo, useState } from 'react';
import ReservationsPanel from './ReservationsPanel';
import LibraryChat from '../components/LibraryChat';
import AuditLogs, { auditFiltersFromUrl } from './AuditLogs';
import ScanDesk from './ScanDesk';
import KeyRecord from './KeyRecord';
import ReportAnalyzer from './ReportAnalyzer';
import UsageReports from './UsageReports';
import { FrequentIssues, IssueWidgets } from './IssueInsights';
import ReportUpdateDialog from './ReportUpdateDialog';
import RebookDialog from './RebookDialog';
import './IssueTable.css';
import { staffApi } from './staffService';
import { tokenStore } from '../auth/authService';
import './StaffDashboard.css';

/* Same PSZ mark as the student site: an open book with a bookmark ribbon */
function PszLogo() {
  return (
    <svg viewBox="0 0 32 32" className="staff-logo" aria-hidden="true">
      <path
        d="M16 9.5C13.2 7.6 9.6 7 5.5 7.4v15.4c4.1-.4 7.7.2 10.5 2.1 2.8-1.9 6.4-2.5 10.5-2.1V7.4C22.4 7 18.8 7.6 16 9.5Z"
        fill="none"
        stroke="currentColor"
        strokeWidth="1.8"
        strokeLinejoin="round"
      />
      <path d="M16 9.5v15.4" stroke="currentColor" strokeWidth="1.8" />
      <path d="M20 8.4v6.4l1.8-1.3 1.8 1.3V8" fill="currentColor" />
    </svg>
  );
}

function greeting(date) {
  const hour = date.getHours();
  if (hour < 12) return 'Good morning';
  if (hour < 18) return 'Good afternoon';
  return 'Good evening';
}

const NAVIGATION = [
  ['dashboard', '▦', 'Dashboard'],
  ['reservations', '▤', 'Reservations'],
  ['checkin', '▣', 'QR / Check-in Desk'],
  ['rooms', '▥', 'Room Management'],
  ['waitlist', '◷', 'Waiting List'],
  ['extensions', '↗', 'Extensions'],
  ['reports', '✎', 'Issue Reports'],
  ['analyzer', '✦', 'AI Report Analyzer'],
  ['usage', '▨', 'Usage Reports'],
  ['audit-logs', '≡', 'Audit Logs'],
];

const TAB_LEAD = {
  reservations: 'Every booking, filtered by date or status, plus walk-ins for students without a booking.',
  checkin: 'Scan a student’s QR code or type the booking reference to check them in and out.',
  rooms: 'Switch rooms in and out of maintenance. Existing bookings are not cancelled.',
  waitlist: 'Students waiting for a room. Offers go out automatically when a room frees up.',
  extensions: 'Students asking for extra time. Approve only if nobody needs the room next.',
  reports: 'Problems students reported after using a room, with the AI’s classification.',
  analyzer: 'Reports the AI could not classify with confidence, waiting for your decision.',
};

const STATUS_LABELS = {
  confirmed: 'Confirmed', held: 'Held', checked_in: 'Checked In', checked_out: 'Checked Out',
  cancelled: 'Cancelled', no_show: 'No Show', waiting: 'Waiting', offered: 'Offered',
  fulfilled: 'Fulfilled', expired: 'Expired', submitted: 'Submitted', in_progress: 'In Progress',
  resolved: 'Resolved', active: 'Active', maintenance: 'Maintenance', pending: 'Pending',
  approved: 'Approved', rejected: 'Rejected',
};

const label = (status) => STATUS_LABELS[status] ?? status;
const statusClass = (status) =>
  `staff-status staff-status--${String(label(status)).toLowerCase().replace(/[^a-z]+/g, '-')}`;

const CATEGORY_OPTIONS = [
  ['lighting', 'Lighting'], ['air_conditioning', 'Air conditioning'], ['furniture', 'Furniture'],
  ['power', 'Power'], ['display', 'Display'], ['wifi', 'Wi-Fi'],
  ['cleanliness', 'Cleanliness'], ['other', 'Other'],
];
const SEVERITY_OPTIONS = ['low', 'medium', 'high'];
const AI_STATE_LABELS = { auto_accepted: 'AI accepted', needs_review: 'Needs review', staff_reviewed: 'Staff reviewed' };
const REASON_LABELS = {
  ai_error: 'The AI was unavailable',
  invalid_output: 'The AI gave an invalid answer',
  low_confidence: 'The AI was not confident',
};
const categoryLabel = (id) => CATEGORY_OPTIONS.find(([value]) => value === id)?.[1] ?? id;

/* Current time in Kuala Lumpur as HH:MM, for the walk-in form defaults */
function nowKL() {
  return new Intl.DateTimeFormat('en-GB', {
    timeZone: 'Asia/Kuala_Lumpur', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  }).format(new Date());
}

function defaultWalkIn() {
  const start = nowKL();
  const endHour = Math.min(Number(start.slice(0, 2)) + 2, 23);
  const end = endHour === 23 && Number(start.slice(0, 2)) >= 22 ? '23:59' : `${String(endHour).padStart(2, '0')}:${start.slice(3)}`;
  return { matric: '', room_id: '', start, end };
}

function Stat({ label: title, value, helper, onClick }) {
  return (
    <button type="button" className="staff-stat" onClick={onClick}>
      <span className="staff-stat-label">{title}</span>
      <strong>{value}</strong>
      <span className="staff-stat-hint">{helper}</span>
    </button>
  );
}

function BookingTable({ bookings, onSelect }) {
  return (
    <div className="staff-table-scroll">
      <table className="staff-table">
        <thead>
          <tr>
            <th>Booking / Student</th>
            <th>Room</th>
            <th>Time</th>
            <th>Status</th>
            <th>Key record</th>
            <th>Action</th>
          </tr>
        </thead>
        <tbody>
          {bookings.length === 0 ? (
            <tr><td colSpan={6}>No bookings for today.</td></tr>
          ) : (
            bookings.map((b) => (
              <tr key={b.id}>
                <td>
                  <strong>{b.reference}</strong>
                  <small>{b.student}{b.matric ? ` · ${b.matric}` : ''}</small>
                </td>
                <td>{b.room_code}</td>
                <td>{b.start_time}–{b.end_time}</td>
                <td><span className={statusClass(b.status)}>{label(b.status)}</span></td>
                <td><KeyRecord booking={b} /></td>
                <td>
                  <button className="staff-mini-button" type="button" onClick={() => onSelect(b)}>
                    Open
                  </button>
                </td>
              </tr>
            ))
          )}
        </tbody>
      </table>
    </div>
  );
}

export default function StaffDashboard({ token, user }) {
  const [tab, setTab] = useState(() => new URLSearchParams(window.location.search).get('tab') === 'audit-logs' ? 'audit-logs' : 'dashboard');
  const [auditFilters, setAuditFilters] = useState(auditFiltersFromUrl);
  const [auditSelection, setAuditSelection] = useState(0);
  const [auditRefresh, setAuditRefresh] = useState(0);
  const [data, setData] = useState({ bookings: [], rooms: [], waitlist: [], extensions: [], reports: [] });
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const [queue, setQueue] = useState({ pending_count: 0, items: [] });
  const [drafts, setDrafts] = useState({});

  const [selected, setSelected] = useState(null); // booking opened on the check-in desk from another tab
  const [walkIn, setWalkIn] = useState(defaultWalkIn);
  const [summary, setSummary] = useState(null);
  const [menuOpen, setMenuOpen] = useState(false);
  const [now, setNow] = useState(new Date());
  const [refreshKey, setRefreshKey] = useState(0); // bumps after each refresh so the issue widgets reload too
  const [reportFilter, setReportFilter] = useState(null); // { room_id, room_code, category, label } from Frequent issues
  const [reportUpdate, setReportUpdate] = useState(null); // { report, status } waiting for the staff note
  const [rebookFor, setRebookFor] = useState(null); // urgent report whose room staff want to close

  const pendingExtensions = data.extensions.filter((x) => x.status === 'pending').length;

  // Keep the greeting / date fresh without a reload
  useEffect(() => {
    // Every 15 s, so the desk buttons switch on/off right when check-in opens or closes
    const clock = window.setInterval(() => setNow(new Date()), 15 * 1000);
    return () => window.clearInterval(clock);
  }, []);

  const load = useCallback(async () => {
    try {
      const [snapshot, reviewQueue] = await Promise.all([
        staffApi.dashboard(token),
        staffApi.reviewQueue(token),
      ]);
      setData(snapshot);
      setQueue(reviewQueue);
      setRefreshKey((k) => k + 1);
      setLoadError('');
    } catch (err) {
      setLoadError(err.message);
    } finally {
      setLoading(false);
    }
  }, [token]);

  useEffect(() => {
    load();
  }, [load]);

    // Pick up new reports, requests and bookings without pressing Refresh (only while the tab is visible)
  useEffect(() => {
    const timer = window.setInterval(() => {
      if (document.visibilityState === 'visible') load();
    }, 60 * 1000);
    return () => window.clearInterval(timer);
  }, [load]);

  // Extension requests arrive in the last 15 minutes of a booking, so keep the list fresh while it is open
  useEffect(() => {
    if (tab !== 'extensions') return undefined;
    const timer = window.setInterval(load, 30 * 1000);
    return () => window.clearInterval(timer);
  }, [tab, load]);

  /* Run a staff action, show the result, then refresh everything from the server. */
  async function act(task, okMessage) {
    setBusy(true);
    setNotice('');
    try {
      const result = await task();
      setNotice(typeof okMessage === 'function' ? okMessage(result) : okMessage);
      await load();
      return result;
    } catch (err) {
      setNotice(err.message);
      return null;
    } finally {
      setBusy(false);
    }
  }

  function selectBooking(booking) {
    setSelected(booking);
    setNotice('');
    setTab('checkin');
  }

  const activeRooms = data.rooms.filter((room) => room.status === 'active');

  async function registerWalkIn(event) {
    event.preventDefault();
    const roomId = walkIn.room_id || activeRooms[0]?.id;
    const result = await act(
      () =>
        staffApi.walkIn(token, {
          matric: walkIn.matric.trim(),
          room_id: Number(roomId),
          start: walkIn.start,
          end: walkIn.end,
        }),
      (r) => `Walk-in ${r.booking.reference} created for ${r.booking.student}.`
    );
    if (result) setWalkIn((old) => ({ ...old, matric: '' }));
  }

  function toggleRoom(room) {
    const next = room.status === 'active' ? 'maintenance' : 'active';
    act(
      () => staffApi.setRoomStatus(token, room.id, next),
      (r) =>
        r.affected_bookings
          ? `${room.name} is now in maintenance. ${r.affected_bookings} upcoming booking(s) still use it, so please contact those students.`
          : `${room.name} is now ${label(next)}.`
    );
  }

  function runWaitlist() {
    act(
      () => staffApi.processWaitlist(token),
      ({ result }) =>
        `Checked. No-shows released: ${result.no_shows} · New offers: ${result.offers} · Expired offers: ${result.expired_offers}.`
    );
  }

  function decideExtension(item, decision) {
    act(() => staffApi.decideExtension(token, item.id, decision), `Extension ${decision}.`);
  }

  // Urgent = the AI's (or staff's) trusted severity is high
  const isUrgent = (r) => Boolean(r.ai && r.ai.state !== 'needs_review' && r.ai.severity === 'high');
  const roomStatus = (id) => data.rooms.find((room) => room.id === id)?.status;

  // In progress / Resolved: ask for an optional note first, then the student is notified
  function changeReportStatus(report, status) {
    if (status === 'in_progress' || status === 'resolved') {
      setReportUpdate({ report, status });
      return;
    }
    saveReportStatus(report, status, '');
  }

  async function saveReportStatus(report, status, note) {
    setSummary(null);
    const result = await act(
      () => staffApi.setReportStatus(token, report.id, status, note),
      (res) => `${report.reference} is now ${label(status)}.${res?.notified ? ' The student has been notified.' : ''}`
    );
    setReportUpdate(null); // on error the message shows in the notice bar
    return result;
  }

  function generateSummary() {
    const categories = {};
    const recurring = {};
    const severities = {};

    data.reports.forEach((r) => {
      // Use the AI's / staff's category once it is trusted, otherwise the student's own
      const trusted = r.ai && r.ai.state !== 'needs_review';
      const category = trusted && r.ai.category ? categoryLabel(r.ai.category) : r.category;

      categories[category] = (categories[category] || 0) + 1;
      recurring[`${r.room} · ${category}`] = (recurring[`${r.room} · ${category}`] || 0) + 1;
      if (trusted && r.ai.severity) severities[r.ai.severity] = (severities[r.ai.severity] || 0) + 1;
    });

    setSummary({
      count: data.reports.length,
      pending: queue.pending_count,
      categories: Object.entries(categories).sort((a, b) => b[1] - a[1]),
      severities: Object.entries(severities),
      recurring: Object.entries(recurring).filter(([, count]) => count > 1),
    });
  }

  function draftFor(item) {
    return (
      drafts[item.report_id] ?? {
        category:
          item.ai_suggestion?.category ??
          (CATEGORY_OPTIONS.some(([id]) => id === item.student_category) ? item.student_category : 'other'),
        severity: item.ai_suggestion?.severity ?? 'medium',
        summary: item.ai_suggestion?.summary ?? item.description.trim().slice(0, 200),        note: '',
      }
    );
  }

  function editDraft(item, field, value) {
    setDrafts((old) => ({ ...old, [item.report_id]: { ...draftFor(item), [field]: value } }));
  }

  function submitReview(item) {
    setSummary(null);
    act(() => staffApi.reviewReport(token, item.report_id, draftFor(item)), `${item.reference} reviewed.`);
  }

  function signOut() {
    tokenStore.clear();
    window.location.href = '/';
  }

  const stats = useMemo(
    () => ({
      today: data.bookings.filter((b) => !['cancelled', 'no_show'].includes(b.status)).length,
      checkedIn: data.bookings.filter((b) => b.status === 'checked_in').length,
      waiting: data.waitlist.filter((w) => w.status === 'waiting').length,
      openReports: data.reports.filter((r) => r.status !== 'resolved').length,
    }),
    [data]
  );

    // Numbers shown on the sidebar so staff can see what needs attention
  const badges = {
    waitlist: stats.waiting,
    extensions: data.extensions.filter((x) => x.status === 'pending').length,
    reports: stats.openReports,
    analyzer: queue.pending_count,
  };

  // Next student still to arrive (earliest confirmed booking today)
  const nextArrival = useMemo(
    () =>
      data.bookings
        .filter((b) => b.status === 'confirmed')
        .sort((a, b) => String(a.start_time).localeCompare(String(b.start_time)))[0],
    [data.bookings]
  );

  // Room availability grouped by room type, same idea as the student dashboard
  const roomAvailability = useMemo(() => {
    const groups = {};
    data.rooms.forEach((room) => {
      const key = room.type || 'Other';
      groups[key] = groups[key] || { type: key, open: 0, total: 0 };
      groups[key].total += 1;
      if (room.status === 'active') groups[key].open += 1;
    });
    return Object.values(groups);
  }, [data.rooms]);

  // Issue Reports table, optionally narrowed to one room + problem picked in "Frequent issues"
  const shownReports = reportFilter
    ? data.reports.filter((r) => r.room_id === reportFilter.room_id && r.category_key === reportFilter.category)
    : data.reports;

  function showHotspot(h) {
    setReportFilter({ room_id: h.room_id, room_code: h.room_code, category: h.category, label: h.label });
    go('reports');
  }

  const tabName = NAVIGATION.find(([id]) => id === tab)?.[2] ?? 'Dashboard';
  const initials = (user?.name || 'Library Staff').split(' ').map((w) => w[0]).slice(0, 2).join('').toUpperCase();

  function openAuditLogs(filters = {}) {
    setAuditFilters(filters);
    setAuditSelection(value => value + 1);
    go('audit-logs');
  }

  function go(id) {
    setTab(id);
    setNotice('');
    setMenuOpen(false);
  }

  return (
    <div className="staff-app">
      <a className="staff-skip" href="#staff-main">Skip to content</a>

      <aside id="staff-sidebar" className={`staff-sidebar ${menuOpen ? 'is-open' : ''}`} aria-label="Staff navigation">
        <div className="staff-brand">
          <span className="staff-brand-mark" aria-hidden="true">
            <PszLogo />
          </span>
          <div>
            <strong>PSZ</strong>
            <small>Perpustakaan Sultanah Zanariah</small>
          </div>
        </div>

        <p className="staff-nav-label">STAFF WORKSPACE</p>

        <nav className="staff-nav">
          {NAVIGATION.map(([id, symbol, name]) => (
            <button
              key={id}
              type="button"
              className={tab === id ? 'staff-nav-link active' : 'staff-nav-link'}
              aria-current={tab === id ? 'page' : undefined}
              onClick={() => go(id)}
            >
              <span aria-hidden="true">{symbol}</span>
              {name}
              {id === 'extensions' && pendingExtensions > 0 && (
                <em className="staff-nav-badge">{pendingExtensions}</em>
              )}
              {badges[id] > 0 && <em className="staff-nav-badge">{badges[id]}</em>}
            </button>
          ))}
        </nav>

        <div className="staff-sidebar-foot">
          <p>Staff Portal</p>
          <span>Room allocation · Key collection · Facility reports</span>
        </div>
      </aside>

      {menuOpen && (
        <button type="button" className="staff-overlay" aria-label="Close navigation" onClick={() => setMenuOpen(false)} />
      )}

      <div className="staff-main">
        <header className="staff-topbar">
          <div className="staff-topbar-start">
            <button
              type="button"
              className="staff-menu-button"
              aria-label={menuOpen ? 'Close navigation' : 'Open navigation'}
              aria-expanded={menuOpen}
              aria-controls="staff-sidebar"
              onClick={() => setMenuOpen(!menuOpen)}
            >
              <span aria-hidden="true">☰</span>
            </button>
            <div className="staff-topbar-title">
              <span className="staff-topbar-system">PSZ Room Booking</span>
              <span className="staff-topbar-crumb"><span aria-hidden="true">›</span> {tabName}</span>
            </div>
          </div>

          <div className="staff-profile">
            <span className="staff-avatar" aria-hidden="true">{initials || 'S'}</span>
            <span className="staff-profile-text">
              <strong>{user?.name || 'Library Staff'}</strong>
              <small>Front Desk</small>
            </span>
            <button className="staff-signout" type="button" onClick={signOut}>Sign out</button>
          </div>
        </header>

        <main id="staff-main" className="staff-content" tabIndex={-1}>
          <div className="staff-heading">
            <div>
              <p className="staff-eyebrow">STAFF WORKSPACE</p>
              <h1>{tab === 'dashboard' ? `${greeting(now)}, ${(user?.name || 'Staff').trim().split(/\s+/)[0]}` : tabName}</h1>
              <p className="staff-lead">
                {tab === 'dashboard'
                  ? `${now.toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })} · Perpustakaan Sultanah Zanariah`
                  : TAB_LEAD[tab] ?? 'Manage reservations, keys, waiting lists and library facilities in one place.'}              </p>
            </div>
            <div className="staff-mode">
              <span className="staff-demo-indicator">Live data · connected to the library database</span>
              <button className="staff-refresh" type="button" onClick={tab === 'audit-logs' ? () => setAuditRefresh(value => value + 1) : load} disabled={busy}>↻ Refresh</button>
            </div>
          </div>

          {loadError && tab !== 'audit-logs' && (
            <div className="staff-notice is-error" role="alert">
              {loadError}
              <button type="button" onClick={load}>Retry</button>
            </div>
          )}

          {notice && (
            <div className="staff-notice" role="status">
              {notice}
              <button type="button" onClick={() => setNotice('')} aria-label="Dismiss message">×</button>
            </div>
          )}

          {/* DASHBOARD */}
          {tab === 'dashboard' && (
            <>
              <section className={`staff-hero ${nextArrival ? '' : 'is-quiet'}`}>
                <div className="staff-hero-top">
                  <span className="staff-hero-kicker">{nextArrival ? 'NEXT ARRIVAL' : 'FRONT DESK'}</span>
                  {nextArrival && <span className="staff-hero-pill">{label(nextArrival.status)}</span>}
                </div>
                {nextArrival ? (
                  <>
                    <h2>{nextArrival.room_code} · {nextArrival.start_time}–{nextArrival.end_time}</h2>
                    <p className="staff-hero-meta">
                      {nextArrival.student}{nextArrival.matric ? ` · ${nextArrival.matric}` : ''}
                      <span> · {nextArrival.reference}</span>
                    </p>
                    <div className="staff-hero-actions">
                      <button type="button" className="staff-hero-primary" onClick={() => selectBooking(nextArrival)}>
                        Open check-in
                      </button>
                      <button type="button" className="staff-hero-secondary" onClick={() => go('reservations')}>
                        All reservations
                      </button>
                    </div>
                  </>
                ) : (
                  <>
                    <h2>{loading ? 'Loading today…' : 'No students waiting to check in'}</h2>
                    <p className="staff-hero-meta">
                      {loading ? 'Fetching the latest bookings.' : 'Everyone booked for today has arrived, or nothing is booked yet.'}
                    </p>
                    <div className="staff-hero-actions">
                      <button type="button" className="staff-hero-primary" onClick={() => go('checkin')}>
                        Open check-in desk
                      </button>
                    </div>
                  </>
                )}
              </section>

              <div className="staff-stats">
                <Stat label="Today's Bookings" value={loading ? '…' : stats.today} helper="Excluding cancelled →" onClick={() => go('reservations')} />
                <Stat label="Checked In" value={loading ? '…' : stats.checkedIn} helper="In a room right now →" onClick={() => go('checkin')} />
                <Stat label="Waiting Students" value={loading ? '…' : stats.waiting} helper="Same-day queue →" onClick={() => go('waitlist')} />
                <Stat label="Open Reports" value={loading ? '…' : stats.openReports} helper="Not yet resolved →" onClick={() => go('reports')} />
              </div>

              <div className="staff-grid-two">
                <section className="staff-panel">
                  <div className="staff-panel-heading">
                    <h2>Today&apos;s Reservations</h2>
                    <button className="staff-text-button" type="button" onClick={() => go('reservations')}>
                      All reservations →
                    </button>
                  </div>
                  <BookingTable bookings={data.bookings} onSelect={selectBooking} />
                </section>

                <div className="staff-side">
                  <section className="staff-panel">
                    <h2>Quick Actions</h2>
                    <div className="staff-actions">
                      <button type="button" onClick={() => go('checkin')}>
                        <span aria-hidden="true">▣</span>
                        <div><strong>Open check-in desk</strong><small>Scan a QR or enter a reference</small></div>
                      </button>
                      <button type="button" onClick={() => go('reservations')}>
                        <span aria-hidden="true">▤</span>
                        <div><strong>Register a walk-in</strong><small>Student without a booking</small></div>
                      </button>
                      <button type="button" onClick={() => go('rooms')}>
                        <span aria-hidden="true">▥</span>
                        <div><strong>Manage rooms</strong><small>Active or under maintenance</small></div>
                      </button>
                      <button type="button" onClick={() => go('reports')}>
                        <span aria-hidden="true">✎</span>
                        <div><strong>View issue reports</strong><small>Facility problems from students</small></div>
                      </button>
                    </div>
                  </section>

                  <section className="staff-panel">
                    <h2>Room availability</h2>
                    <ul className="staff-availability">
                      {roomAvailability.length === 0 && <li className="staff-muted">No rooms found.</li>}
                      {roomAvailability.map((item) => (
                        <li key={item.type}>
                          <div className="staff-availability-row">
                            <span>{item.type} rooms</span>
                            <span className={item.open === 0 ? 'full' : ''}>
                              {item.open === 0 ? 'None open' : `${item.open} of ${item.total} open`}
                            </span>
                          </div>
                          <div className="staff-bar" aria-hidden="true">
                            <span style={{ width: `${item.total ? (item.open / item.total) * 100 : 0}%` }} />
                          </div>
                        </li>
                      ))}
                    </ul>
                  </section>
                </div>
              </div>

              <IssueWidgets token={token} refreshKey={refreshKey} onGo={go} onPickHotspot={showHotspot} />
            </>
          )}

          {/* RESERVATIONS + WALK-IN */}
          {tab === 'reservations' && (
            <>
              <ReservationsPanel token={token} />

              <section className="staff-panel staff-panel-spaced">
                <h2>Register a Walk-in</h2>
                <p className="staff-muted">
                  For a student who comes to the desk without a booking. They need a registered account.
                  A walk-in that starts now is checked in straight away.
                </p>

                <form className="staff-form-grid" onSubmit={registerWalkIn}>
                  <label>
                    Matric number
                    <input
                      className="staff-input"
                      required
                      value={walkIn.matric}
                      onChange={(e) => setWalkIn((x) => ({ ...x, matric: e.target.value }))}
                    />
                  </label>

                  <label>
                    Room
                    <select
                      className="staff-input"
                      value={walkIn.room_id || activeRooms[0]?.id || ''}
                      onChange={(e) => setWalkIn((x) => ({ ...x, room_id: e.target.value }))}
                    >
                      {activeRooms.map((r) => (
                        <option key={r.id} value={r.id}>{r.name}</option>
                      ))}
                    </select>
                  </label>

                  <label>
                    Start
                    <input
                      className="staff-input"
                      type="time"
                      value={walkIn.start}
                      onChange={(e) => setWalkIn((x) => ({ ...x, start: e.target.value }))}
                    />
                  </label>

                  <label>
                    End
                    <input
                      className="staff-input"
                      type="time"
                      value={walkIn.end}
                      onChange={(e) => setWalkIn((x) => ({ ...x, end: e.target.value }))}
                    />
                  </label>

                  <button className="staff-primary" type="submit" disabled={busy || activeRooms.length === 0}>
                    Add walk-in
                  </button>
                </form>
              </section>
            </>
          )}

          {/* QR CHECK-IN: scanning checks in / out automatically */}
          {tab === 'checkin' && (
            <ScanDesk key={selected?.id ?? 'desk'} token={token} onChanged={load} initialBooking={selected} />
          )}

          {/* ROOM MANAGEMENT */}
          {tab === 'rooms' && (
            <section className="staff-panel">
              <div className="staff-panel-heading">
                <h2>Rooms &amp; Maintenance</h2>
                <span className="staff-muted">{data.rooms.length} rooms</span>
              </div>

              <div className="staff-room-grid">
                {data.rooms.map((room) => (
                  <article className="staff-room" key={room.id}>
                    <div className="staff-panel-heading">
                      <strong>{room.name}</strong>
                      <span className={statusClass(room.status)}>{label(room.status)}</span>
                    </div>

                    <p>{room.type} · {room.floor || 'Location not set'}</p>
                    <p>Capacity: {room.capacity}</p>

                    <button className="staff-secondary" type="button" disabled={busy} onClick={() => toggleRoom(room)}>
                      {room.status === 'active' ? 'Mark Maintenance' : 'Return to Active'}
                    </button>
                  </article>
                ))}
              </div>
            </section>
          )}

          {/* WAITING LIST */}
          {tab === 'waitlist' && (
            <section className="staff-panel">
              <div className="staff-panel-heading">
                <h2>Same-Day Waiting List</h2>
                <button className="staff-primary" type="button" disabled={busy} onClick={runWaitlist}>
                  Run offer check now
                </button>
              </div>
              <p className="staff-muted">
                Offers are sent automatically when a room becomes free. The check also runs every minute on its own.
              </p>

              <div className="staff-table-scroll">
                <table className="staff-table">
                  <thead>
                    <tr>
                      <th>Position</th>
                      <th>Student</th>
                      <th>Type</th>
                      <th>Wanted time</th>
                      <th>Group</th>
                      <th>Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.waitlist.length ? (
                      data.waitlist.map((entry, i) => (
                        <tr key={entry.id}>
                          <td>#{i + 1}</td>
                          <td>{entry.name}</td>
                          <td>{entry.type}</td>
                          <td>{entry.date} · {entry.time}</td>
                          <td>{entry.party_size}</td>
                          <td><span className={statusClass(entry.status)}>{label(entry.status)}</span></td>
                        </tr>
                      ))
                    ) : (
                      <tr><td colSpan={6}>Nobody is waiting right now.</td></tr>
                    )}
                  </tbody>
                </table>
              </div>
            </section>
          )}

          {/* EXTENSIONS */}
          {tab === 'extensions' && (
            <section className="staff-panel">
              <h2>Booking Extensions</h2>
              <p className="staff-muted">
                Students ask in the last 15 minutes of a booking. Requests that clash with another booking or the waiting list
                are refused automatically; the rest wait here for you. Approving checks again that the room is still free.
              </p>

              <div className="staff-table-scroll">
                <table className="staff-table">
                  <thead>
                    <tr>
                      <th>Booking</th>
                      <th>Student</th>
                      <th>Room</th>
                      <th>Ends</th>
                      <th>Asks until</th>
                      <th>Asked at</th>
                      <th>Status</th>
                      <th>Action</th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.extensions.length ? (
                      data.extensions.map((item) => (
                        <tr key={item.id}>
                          <td>{item.reference}</td>
                          <td>{item.student}</td>
                          <td>{item.room}</td>
                          <td>{item.current_end}</td>
                          <td>
                            {item.requested_end}
                            {item.extra_hours ? <small className="staff-muted"> (+{item.extra_hours} h)</small> : null}
                          </td>
                          <td>{item.requested_at ?? '—'}</td>
                          <td>
                            <span className={statusClass(item.status)}>{label(item.status)}</span>
                            {item.too_late && <small className="staff-muted"> · too late</small>}
                          </td>
                          <td>
                            <div className="staff-button-row">
                              {['approved', 'rejected'].map((decision) => (
                                <button
                                  key={decision}
                                  className="staff-mini-button"
                                  type="button"
                                  disabled={busy || item.status !== 'pending' || (decision === 'approved' && item.too_late)}
                                  onClick={() => decideExtension(item, decision)}
                                >
                                  {decision === 'approved' ? 'Approve' : 'Reject'}
                                </button>
                              ))}
                            </div>
                          </td>
                        </tr>
                      ))
                    ) : (
                      <tr><td colSpan={8}>No extension requests yet.</td></tr>
                    )}
                  </tbody>
                </table>
              </div>
            </section>
          )}

          {/* ISSUE REPORTS */}
          {tab === 'reports' && (
            <>
            <FrequentIssues token={token} refreshKey={refreshKey} filter={reportFilter} onFilter={setReportFilter} />
            <section className="staff-panel">
              <h2>Student Facility Issue Reports</h2>

              {reportFilter && (
                <p className="ii-filter" role="status">
                  Showing {reportFilter.room_code} · {reportFilter.label} ({shownReports.length})
                  <button type="button" onClick={() => setReportFilter(null)} aria-label="Show all reports">×</button>
                </p>
              )}

              <div className="staff-table-scroll">
                <table className="staff-table">
                  <thead>
                    <tr>
                      <th>Report</th>
                      <th>Room</th>
                      <th>Student</th>
                      <th>Category</th>
                      <th>Description</th>
                      <th>AI result</th>
                      <th>Photo</th>
                      <th>Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    {shownReports.length ? (
                      shownReports.map((report) => (
                        <tr key={report.id}>
                          <td>{report.reference}</td>
                          <td>{report.room}</td>
                          <td>{report.student}</td>
                          <td>{report.category}</td>
                          <td>{report.description}</td>
                          <td>
                            {report.ai ? (
                              <>
                                <span className={statusClass(report.ai.state === 'needs_review' ? 'pending' : 'approved')}>
                                  {AI_STATE_LABELS[report.ai.state] ?? report.ai.state}
                                </span>
                                {report.ai.category && (
                                  <small>{categoryLabel(report.ai.category)} · {report.ai.severity}</small>
                                )}
                              </>
                            ) : (
                              '—'
                            )}
                          </td>
                          <td>
                            {report.image_url ? (
                              <a className="staff-photo-link" href={report.image_url} target="_blank" rel="noreferrer">
                                <svg viewBox="0 0 24 24" aria-hidden="true">
                                  <rect x="3" y="5" width="18" height="14" rx="2" />
                                  <circle cx="9" cy="10" r="1.6" />
                                  <path d="M21 16l-5-5-8 8" />
                                </svg>
                                View
                              </a>
                            ) : (
                              <span className="staff-photo-none" aria-label="No photo">—</span>
                            )}
                          </td>
                          <td>
                            <select
                              className={`staff-input staff-status-select is-${report.status}`}
                              value={report.status}
                              disabled={busy}
                              aria-label={`Status of ${report.reference}`}
                              onChange={(e) => changeReportStatus(report, e.target.value)}
                            >
                              <option value="submitted">Submitted</option>
                              <option value="in_progress">In Progress</option>
                              <option value="resolved">Resolved</option>
                            </select>
                            {isUrgent(report) && report.status !== 'resolved' && (
                              roomStatus(report.room_id) === 'active' ? (
                                <button
                                  type="button"
                                  className="rbk-trigger"
                                  disabled={busy}
                                  onClick={() => setRebookFor(report)}
                                >
                                  <span aria-hidden="true">!</span> Close room &amp; move bookings
                                </button>
                              ) : (
                                <small className="rbk-closed">Room closed</small>
                              )
                            )}
                          </td>
                        </tr>
                      ))
                    ) : (
                      <tr><td colSpan={8}>{reportFilter ? 'None of the latest 100 reports match.' : 'No issue reports yet.'}</td></tr>
                    )}
                  </tbody>
                </table>
              </div>
            </section>
            </>
          )}

          {/* REPORT ANALYZER + REVIEW QUEUE */}
          {tab === 'usage' && <UsageReports token={token} />}
          {tab === 'audit-logs' && <AuditLogs key={auditSelection} token={token} initialFilters={auditFilters} refreshKey={auditRefresh} />}

          {tab === 'analyzer' && (
            <>
              <section className="staff-panel">
                <div className="staff-panel-heading">
                  <h2>Needs staff review</h2>
                  <span className="staff-muted">{queue.pending_count} waiting</span>
                </div>
                <p className="staff-muted">
                  The AI was unavailable, gave an invalid answer, or was not confident about these reports.
                  Confirm or correct each one.
                </p>

                {queue.items.length ? (
                  queue.items.map((item) => {
                    const draft = draftFor(item);
                    return (
                      <div className="staff-detail-card" key={item.report_id}>
                        <h3>{item.reference} · {item.room_name}</h3>
                        <p>
                          <strong>Student:</strong> {item.student_name} chose “{categoryLabel(item.student_category)}”
                        </p>
                        <p className="staff-quote">{item.description}</p>                        {item.image_url && (
                          <p><a href={item.image_url} target="_blank" rel="noreferrer">View photo</a></p>
                        )}
                                                <p className="staff-review-reason">
                          <span className="staff-reason-badge">{REASON_LABELS[item.reason] ?? item.reason}</span>
                          {item.ai_suggestion && (
                            <span className="staff-muted">
                              AI suggested {categoryLabel(item.ai_suggestion.category)} / {item.ai_suggestion.severity} ({Math.round(item.ai_suggestion.confidence * 100)}% sure)
                            </span>
                          )}
                        </p>

                        <div className="staff-form-grid staff-review-form">                          <label>
                            Category
                            <select
                              className="staff-input"
                              value={draft.category}
                              onChange={(e) => editDraft(item, 'category', e.target.value)}
                            >
                              {CATEGORY_OPTIONS.map(([id, name]) => (
                                <option key={id} value={id}>{name}</option>
                              ))}
                            </select>
                          </label>

                          <label>
                            Severity
                            <select
                              className="staff-input"
                              value={draft.severity}
                              onChange={(e) => editDraft(item, 'severity', e.target.value)}
                            >
                              {SEVERITY_OPTIONS.map((s) => (
                                <option key={s} value={s}>{s[0].toUpperCase() + s.slice(1)}</option>
                              ))}
                            </select>
                          </label>

                          <label>
                            One-line summary
                            <input
                              className="staff-input"
                              maxLength={300}
                              value={draft.summary}
                              onChange={(e) => editDraft(item, 'summary', e.target.value)}
                            />
                          </label>

                          <label>
                            Note (optional)
                            <input
                              className="staff-input"
                              maxLength={500}
                              value={draft.note}
                              onChange={(e) => editDraft(item, 'note', e.target.value)}
                            />
                          </label>

                          <button className="staff-primary" type="button" disabled={busy} onClick={() => submitReview(item)}>
                            Confirm review
                          </button>
                        </div>
                      </div>
                    );
                  })
                ) : (
                  <div className="staff-empty">Nothing needs review right now.</div>
                )}
              </section>

              <ReportAnalyzer token={token} />
            </>
          )}

        </main>

        <footer className="staff-footer">
          <span>PSZ Room Booking System · Staff workspace · Live library data</span>
          <span>NOIDEA · Universiti Teknologi Malaysia</span>
        </footer>
      </div>
      <LibraryChat key={user?.id} token={token} role="staff" onOpenAuditLogs={openAuditLogs} />
      {rebookFor && (
        <RebookDialog
          token={token}
          report={rebookFor}
          onClose={() => setRebookFor(null)}
          onDone={async (message) => {
            setRebookFor(null);
            setNotice(message);
            await load();
          }}
        />
      )}
      {reportUpdate && (
        <ReportUpdateDialog
          report={reportUpdate.report}
          status={reportUpdate.status}
          busy={busy}
          onCancel={() => setReportUpdate(null)}
          onConfirm={(note) => saveReportStatus(reportUpdate.report, reportUpdate.status, note)}
        />
      )}
    </div>
  );
}