import { useEffect, useId, useRef, useState } from "react";
import { calendarEvent, downloadIcs, googleCalendarUrl } from "./calendar";
import "./AddToCalendar.css";

/**
 * "Add to calendar" button with two choices: Google Calendar or a .ics file.
 * booking: { reference, room, start, end, location? }
 * buttonClass: the page's own button style, so it fits in (e.g. "next-btn").
 * tone: "dark" on the maroon card, "light" elsewhere.
 */
export default function AddToCalendar({ booking, buttonClass = "", tone = "light" }) {
  const [open, setOpen] = useState(false);
  const wrap = useRef(null);
  const menuId = useId();

  useEffect(() => {
    if (!open) return undefined;
    const close = (e) => {
      if (e.type === "keydown" ? e.key === "Escape" : !wrap.current?.contains(e.target)) setOpen(false);
    };
    document.addEventListener("mousedown", close);
    document.addEventListener("keydown", close);
    return () => {
      document.removeEventListener("mousedown", close);
      document.removeEventListener("keydown", close);
    };
  }, [open]);

  if (!booking?.start || !booking?.end) return null;
  const event = calendarEvent(booking);

  return (
    <div className={`atc atc-${tone}`} ref={wrap}>
      <button
        type="button"
        className={buttonClass}
        aria-haspopup="menu"
        aria-expanded={open}
        aria-controls={menuId}
        onClick={() => setOpen((v) => !v)}
      >
        <span aria-hidden="true">📅</span> Add to calendar
      </button>

      {open && (
        <div className="atc-menu" id={menuId} role="menu">
          <a
            role="menuitem"
            href={googleCalendarUrl(event)}
            target="_blank"
            rel="noreferrer"
            onClick={() => setOpen(false)}
          >
            <strong>Google Calendar</strong>
            <small>Opens in a new tab</small>
          </a>
          <button
            type="button"
            role="menuitem"
            onClick={() => {
              downloadIcs(event);
              setOpen(false);
            }}
          >
            <strong>Outlook / Apple Calendar</strong>
            <small>Downloads a .ics file</small>
          </button>
        </div>
      )}
    </div>
  );
}
