import { useEffect, useRef, useState } from 'react';
import './ReportUpdateDialog.css';

const MAX = 300;

const COPY = {
  in_progress: {
    title: 'Mark as In Progress',
    lead: 'The student will be told that staff are working on their report.',
    placeholder: 'e.g. A technician will check it on Friday.',
    button: 'Mark In Progress & notify',
  },
  resolved: {
    title: 'Mark as Resolved',
    lead: 'The student will be told that the problem has been fixed.',
    placeholder: 'e.g. The Wi-Fi router was replaced.',
    button: 'Mark Resolved & notify',
  },
};

/** Asks staff for an optional note before a report update is sent to the student. */
export default function ReportUpdateDialog({ report, status, busy, onCancel, onConfirm }) {
  const [note, setNote] = useState('');
  const box = useRef(null);
  const copy = COPY[status];

  useEffect(() => {
    box.current?.focus();
    const onKey = (e) => e.key === 'Escape' && !busy && onCancel();
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [busy, onCancel]);

  function submit(e) {
    e.preventDefault();
    onConfirm(note.trim());
  }

  return (
    <div className="rud-backdrop" onMouseDown={(e) => e.target === e.currentTarget && !busy && onCancel()}>
      <form className="rud" role="dialog" aria-modal="true" aria-labelledby="rud-title" onSubmit={submit}>
        <h2 id="rud-title">{copy.title}</h2>
        <p className="rud-lead">{copy.lead}</p>

        <dl className="rud-report">
          <div><dt>Report</dt><dd>{report.reference}</dd></div>
          <div><dt>Room</dt><dd>{report.room}</dd></div>
          <div><dt>Student</dt><dd>{report.student}</dd></div>
          <div><dt>Problem</dt><dd>{report.category}</dd></div>
        </dl>

        <label className="rud-label" htmlFor="rud-note">
          Note for the student <span>(optional)</span>
        </label>
        <textarea
          id="rud-note"
          ref={box}
          className="staff-input"
          rows={3}
          maxLength={MAX}
          placeholder={copy.placeholder}
          value={note}
          onChange={(e) => setNote(e.target.value)}
        />
        <p className="rud-count">{note.length}/{MAX}</p>

        <div className="rud-actions">
          <button type="button" className="staff-secondary" onClick={onCancel} disabled={busy}>Cancel</button>
          <button type="submit" className="staff-primary" disabled={busy}>
            {busy ? 'Saving…' : copy.button}
          </button>
        </div>
      </form>
    </div>
  );
}
