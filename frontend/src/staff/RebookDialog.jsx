import { useEffect, useState } from 'react';
import { staffApi } from './staffService';
import './ReportUpdateDialog.css';
import './RebookDialog.css';

/**
 * Urgent issue: preview who is booked in the room, then close it and move them.
 * Students are moved to a similar free room at the same time, or told their booking
 * was cancelled if none is free.
 */
export default function RebookDialog({ token, report, onClose, onDone }) {
  const [plan, setPlan] = useState(null);
  const [error, setError] = useState('');
  const [note, setNote] = useState('');
  const [working, setWorking] = useState(false);

  useEffect(() => {
    let alive = true;
    staffApi
      .rebookPreview(token, report.room_id)
      .then((data) => alive && setPlan(data))
      .catch((err) => alive && setError(err.message));
    return () => {
      alive = false;
    };
  }, [token, report.room_id]);

  useEffect(() => {
    const onKey = (e) => e.key === 'Escape' && !working && onClose();
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [working, onClose]);

  async function confirm() {
    setWorking(true);
    setError('');
    try {
      const result = await staffApi.closeAndRebook(token, report.room_id, report.id, note.trim());
      onDone(result.message);
    } catch (err) {
      setError(err.message);
      setWorking(false);
    }
  }

  const s = plan?.summary;
  const total = s ? s.move + s.cancel : 0;

  return (
    <div className="rud-backdrop" onMouseDown={(e) => e.target === e.currentTarget && !working && onClose()}>
      <div className="rud rbk" role="dialog" aria-modal="true" aria-labelledby="rbk-title">
        <p className="rbk-kicker"><span aria-hidden="true">!</span> Urgent issue · {report.reference}</p>
        <h2 id="rbk-title">Close {plan?.room.name ?? report.room} and move bookings</h2>
        <p className="rud-lead">
          The room goes under maintenance. Students booked there are moved to a similar free room at the same
          time, and their QR code keeps working. If no similar room is free, the booking is cancelled. Everyone is
          notified.
        </p>

        {!plan && !error && <p className="rbk-loading">Checking bookings…</p>}

        {plan && (
          <>
            <ul className="rbk-summary">
              <li><strong>{s.move}</strong> will be moved</li>
              <li className={s.cancel ? 'is-warn' : ''}><strong>{s.cancel}</strong> will be cancelled</li>
              <li className={s.in_room ? 'is-warn' : ''}><strong>{s.in_room}</strong> in the room now</li>
            </ul>

            {total === 0 ? (
              <p className="rbk-empty">No upcoming bookings in this room. It will just be closed.</p>
            ) : (
              <div className="rbk-list-wrap">
                <table className="rbk-list">
                  <thead>
                    <tr><th scope="col">Booking</th><th scope="col">When</th><th scope="col">Moves to</th></tr>
                  </thead>
                  <tbody>
                    {plan.moves.map((m) => (
                      <tr key={m.booking_id}>
                        <td><strong>{m.reference}</strong><small>{m.student}</small></td>
                        <td>{m.when}</td>
                        <td>
                          {m.to ? (
                            <span className="rbk-to"><span aria-hidden="true">→</span> {m.to.name}</span>
                          ) : (
                            <span className="rbk-cancel">No similar room free: cancel</span>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}

            {s.in_room > 0 && (
              <p className="rbk-inroom">
                {plan.in_room.map((b) => `${b.student} (${b.reference})`).join(', ')}{' '}
                {s.in_room === 1 ? 'is' : 'are'} in the room right now. They are not moved: help them at the desk.
              </p>
            )}

            <label className="rud-label" htmlFor="rbk-note">
              Note for the students <span>(optional)</span>
            </label>
            <textarea
              id="rbk-note"
              className="staff-input"
              rows={2}
              maxLength={300}
              placeholder="e.g. An electrician is fixing the sockets today."
              value={note}
              onChange={(e) => setNote(e.target.value)}
            />
          </>
        )}

        {error && <p className="rbk-error" role="alert">{error}</p>}

        <div className="rud-actions">
          <button type="button" className="staff-secondary" onClick={onClose} disabled={working}>Cancel</button>
          <button type="button" className="staff-primary rbk-confirm" onClick={confirm} disabled={!plan || working}>
            {working ? 'Closing…' : total ? `Close room & move ${total} booking${total === 1 ? '' : 's'}` : 'Close room'}
          </button>
        </div>
      </div>
    </div>
  );
}
