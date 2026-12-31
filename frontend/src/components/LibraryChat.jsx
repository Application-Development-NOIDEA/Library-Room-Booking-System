import { useEffect, useRef, useState } from 'react';
import { USE_MOCK_AUTH } from '../auth/authService';
import './LibraryChat.css';

const API_URL = (import.meta.env.VITE_API_URL || 'http://127.0.0.1:8000/api').replace(/\/$/, '');

const prompts = {
  staff: [
    'What is the latest audit log?',
    'Show all audit logs',
    'Summarize today’s activities',
    'How many failed logins today?',
    'Which rooms are available now?',
    'How many pending extensions?',
    'How many unresolved issue reports?',
  ],
  student: [
    'Where is Discussion Room 1?',
    'Which rooms are available now?',
    'What is my next booking?',
    'How do I check in?',
    'How do I book a room?',
    'How do I extend my booking?',
  ],
};

function ChatMark({ className = '' }) {
  return (
    <svg className={className} viewBox="0 0 40 40" fill="none" aria-hidden="true">
      <path d="M7.5 8.5h25a3.5 3.5 0 0 1 3.5 3.5v15a3.5 3.5 0 0 1-3.5 3.5H19L9.5 36v-5.5h-2A3.5 3.5 0 0 1 4 27V12a3.5 3.5 0 0 1 3.5-3.5Z" stroke="currentColor" strokeWidth="1.8" strokeLinejoin="round"/>
      <path d="M20 15.4c-2.2-1.5-5.1-2-8.5-1.7v10.4c3.4-.3 6.3.2 8.5 1.7 2.2-1.5 5.1-2 8.5-1.7V13.7c-3.4-.3-6.3.2-8.5 1.7Zm0 0v10.4" stroke="currentColor" strokeWidth="1.65" strokeLinejoin="round" strokeLinecap="round"/>
      <path d="M31.5 2v5M29 4.5h5" stroke="#e9cb8a" strokeWidth="1.8" strokeLinecap="round"/>
    </svg>
  );
}

function CloseIcon() {
  return <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" stroke="currentColor" strokeWidth="2" strokeLinecap="round"/></svg>;
}

function SendIcon() {
  return <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m4 4 16 8-16 8 4-8-4-8Zm4 8h12" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round"/></svg>;
}

function welcome(role) {
  return {
    id: 0,
    kind: 'assistant',
    text: role === 'staff'
      ? 'Hello! I can look up audit logs, summarize recorded activity, and check room availability or pending staff tasks. What would you like to know?'
      : 'Hello! Looking for a study space? Ask me about room locations, availability, your bookings or using the library.',
  };
}

export default function LibraryChat({ token, role, onOpenAuditLogs }) {
  const staff = role === 'staff';
  const [open, setOpen] = useState(false);
  const [messages, setMessages] = useState(() => [welcome(role)]);
  const [draft, setDraft] = useState('');
  const [pending, setPending] = useState(false);
  const nextId = useRef(1);
  const input = useRef(null);
  const launcher = useRef(null);
  const bottom = useRef(null);
  const activeRequest = useRef(null);

  useEffect(() => {
    if (open) input.current?.focus();
  }, [open]);

  useEffect(() => {
    if (open && (messages.length > 1 || pending)) bottom.current?.scrollIntoView({ block: 'nearest' });
  }, [messages, pending, open]);

  useEffect(() => () => activeRequest.current?.abort(), []);

  function close() {
    setOpen(false);
    launcher.current?.focus();
  }

  function reset() {
    activeRequest.current?.abort();
    activeRequest.current = null;
    setMessages([welcome(role)]);
    setDraft('');
    setPending(false);
    input.current?.focus();
  }

  function add(kind, text, source = null, action = null) {
    const id = nextId.current++;
    setMessages(previous => [...previous, { id, kind, text, source, action }]);
  }

  function openAuditLogs(action) {
    if (!staff || action?.type !== 'open_audit_logs') return;
    const filters = {};
    for (const key of ['from', 'to', 'action', 'search']) {
      if (typeof action.filters?.[key] === 'string') filters[key] = action.filters[key];
    }
    close();
    if (onOpenAuditLogs) {
      onOpenAuditLogs(filters);
    } else {
      // The intermediate staff sign-in screen links to the authenticated staff portal.
      const params = new URLSearchParams({ tab: 'audit-logs', ...filters });
      window.location.assign(`/staff.html?${params}`);
    }
  }

  async function send(question) {
    const text = question.trim();
    if (!text || activeRequest.current) return;
    setDraft('');
    add('user', text);

    if (USE_MOCK_AUTH || !token) {
      add('assistant', 'Live chat needs a real signed-in account and the Laravel backend. Demo mode does not access room or audit data.');
      return;
    }

    const request = new AbortController();
    activeRequest.current = request;
    setPending(true);

    try {
      const response = await fetch(`${API_URL}${staff ? '/staff/chat' : '/chat'}`, {
        method: 'POST',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          Authorization: `Bearer ${token}`,
        },
        body: JSON.stringify({ message: text }),
        signal: request.signal,
        cache: 'no-store',
      });
      const data = await response.json().catch(() => ({}));
      if (request.signal.aborted) return;
      if (response.ok && typeof data.reply === 'string') {
        add('assistant', data.reply, data.source, staff ? data.action : null);
      } else if (response.status === 401) {
        add('assistant', 'Your session has expired. Please sign in again.');
      } else if (response.status === 403) {
        add('assistant', staff ? 'Your account does not have staff access.' : 'Audit logs are available only to library staff. You can ask me about rooms and your own bookings.');
      } else if (response.status === 429) {
        add('assistant', 'Too many questions in a short time. Please wait a minute and try again.');
      } else if (response.status === 422) {
        add('assistant', 'Please enter a question between 1 and 500 characters.');
      } else {
        add('assistant', 'I could not retrieve that information right now. Please try again later.');
      }
    } catch {
      if (!request.signal.aborted) add('assistant', 'I could not connect to the booking system. Check that the Laravel backend is running and try again.');
    } finally {
      if (activeRequest.current === request) {
        activeRequest.current = null;
        setPending(false);
      }
    }
  }

  return (
    <div className="psz-chat" onKeyDown={event => {
      if (event.key === 'Escape' && open) close();
    }}>
      {open && (
        <section className="psz-chat-window" id="psz-chat-window" role="dialog" aria-modal="false" aria-labelledby="psz-chat-title">
          <header className="psz-chat-header">
            <div className="psz-chat-avatar"><ChatMark /></div>
            <div className="psz-chat-heading">
              <h2 id="psz-chat-title">PSZ Assistant</h2>
              <span><i />{staff ? 'Staff workspace' : 'Student workspace'}</span>
            </div>
            <button type="button" className="psz-chat-reset" onClick={reset} aria-label="Clear conversation" title="Clear conversation">
              <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M20 11a8 8 0 1 1-2.4-5.7L20 8M20 3v5h-5" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round"/></svg>
            </button>
            <button type="button" className="psz-chat-close" onClick={close} aria-label="Close assistant"><CloseIcon /></button>
          </header>
          <div className="psz-chat-body" role="log" aria-live="polite" aria-relevant="additions text" aria-label="Conversation">
            <div className="psz-chat-date">Today</div>
            {messages.map(message => (
              <div key={message.id} className={`psz-chat-row ${message.kind}`}>
                {message.kind === 'assistant' && <span className="psz-chat-mini"><ChatMark /></span>}
                <div className="psz-chat-content">
                  <div className="psz-chat-bubble">
                    {message.text}
                    {staff && message.action?.type === 'open_audit_logs' && (
                      <button type="button" className="psz-chat-action" onClick={() => openAuditLogs(message.action)}>
                        {message.action.label || 'Open Audit Logs'} <span aria-hidden="true">→</span>
                      </button>
                    )}
                  </div>
                  {message.source && <span className="psz-chat-source">{message.source}</span>}
                </div>
              </div>
            ))}
            {messages.length === 1 && (
              <div className="psz-chat-suggestions">
                <div>Suggested questions</div>
                {prompts[role].map(prompt => (
                  <button type="button" key={prompt} disabled={pending} onClick={() => send(prompt)}>{prompt}<span aria-hidden="true">›</span></button>
                ))}
              </div>
            )}
            {pending && <div className="psz-chat-row assistant"><span className="psz-chat-mini"><ChatMark /></span><div className="psz-chat-bubble psz-chat-typing" role="status">Checking…</div></div>}
            <div ref={bottom} />
          </div>
          <form className="psz-chat-form" onSubmit={event => { event.preventDefault(); send(draft); }}>
            <div className="psz-chat-composer">
              <input ref={input} value={draft} maxLength={500} onChange={event => setDraft(event.target.value)} placeholder="Ask a question…" aria-label="Your question" autoComplete="off" />
              <button type="submit" className="psz-chat-send" aria-label="Send question" disabled={pending || !draft.trim()}><SendIcon /></button>
            </div>
            <p>Read-only assistant · Answers from the booking system</p>
          </form>
        </section>
      )}
      <button ref={launcher} type="button" className="psz-chat-launcher" onClick={() => open ? close() : setOpen(true)} aria-label={open ? 'Close PSZ Assistant' : 'Open PSZ Assistant'} aria-expanded={open} aria-controls={open ? 'psz-chat-window' : undefined} title="PSZ Assistant">
        {open ? <CloseIcon /> : <ChatMark />}
      </button>
    </div>
  );
}
