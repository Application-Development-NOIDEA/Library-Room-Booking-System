/* "Add to calendar" helpers: Google Calendar link + .ics file (Outlook, Apple Calendar, phones). */

const LIBRARY = "Perpustakaan Sultanah Zanariah (PSZ), Universiti Teknologi Malaysia, Johor Bahru";
const CHECK_IN_MINUTES = 15; // counter check-in opens 15 min before and closes 15 min after the start
const SITE = typeof window !== "undefined" ? window.location.origin : "";

const timeMy = (date) =>
  date.toLocaleTimeString("en-MY", { hour: "numeric", minute: "2-digit", timeZone: "Asia/Kuala_Lumpur" });

// 2027-01-01T08:00:00+08:00 -> 20270101T000000Z
const utcStamp = (date) => date.toISOString().replace(/[-:]/g, "").replace(/\.\d{3}/, "");

/**
 * Turn any booking shape into one calendar event.
 * { reference, room, start, end, location? } - start/end are ISO strings or Dates.
 */
export function calendarEvent({ reference, room, start, end, location }) {
  const startDate = new Date(start);
  const endDate = new Date(end);
  const opens = new Date(startDate.getTime() - CHECK_IN_MINUTES * 60000);
  const closes = new Date(startDate.getTime() + CHECK_IN_MINUTES * 60000);

  return {
    reference,
    title: `PSZ room booking: ${room}`,
    start: startDate,
    end: endDate,
    location: location ? `${room}, ${location}, ${LIBRARY}` : `${room}, ${LIBRARY}`,
    details: [
      `Booking ${reference}.`,
      `Check in at the library counter between ${timeMy(opens)} and ${timeMy(closes)} and show your QR code, or the room is released.`,
      SITE ? `Manage your booking: ${SITE}` : "",
    ].filter(Boolean).join("\n"),
  };
}

export function googleCalendarUrl(event) {
  const params = new URLSearchParams({
    action: "TEMPLATE",
    text: event.title,
    dates: `${utcStamp(event.start)}/${utcStamp(event.end)}`,
    details: event.details,
    location: event.location,
    ctz: "Asia/Kuala_Lumpur",
  });
  return `https://calendar.google.com/calendar/render?${params}`;
}

// Escape text for .ics (RFC 5545): backslash, semicolon, comma, new line
const icsText = (value) =>
  String(value).replace(/\\/g, "\\\\").replace(/;/g, "\\;").replace(/,/g, "\\,").replace(/\r?\n/g, "\\n");

// Lines longer than 75 characters must be folded
const fold = (line) => line.match(/.{1,73}/g).join("\r\n ");

export function icsContent(event) {
  const lines = [
    "BEGIN:VCALENDAR",
    "VERSION:2.0",
    "PRODID:-//NOIDEA//PSZ Room Booking//EN",
    "CALSCALE:GREGORIAN",
    "METHOD:PUBLISH",
    "BEGIN:VEVENT",
    `UID:${event.reference}@psz-room-booking`,
    `DTSTAMP:${utcStamp(new Date())}`,
    `DTSTART:${utcStamp(event.start)}`,
    `DTEND:${utcStamp(event.end)}`,
    `SUMMARY:${icsText(event.title)}`,
    `LOCATION:${icsText(event.location)}`,
    `DESCRIPTION:${icsText(event.details)}`,
    "BEGIN:VALARM",
    "ACTION:DISPLAY",
    `DESCRIPTION:${icsText(event.title)}`,
    `TRIGGER:-PT${CHECK_IN_MINUTES * 2}M`,
    "END:VALARM",
    "END:VEVENT",
    "END:VCALENDAR",
  ];
  return lines.map(fold).join("\r\n") + "\r\n";
}

export function downloadIcs(event) {
  const blob = new Blob([icsContent(event)], { type: "text/calendar;charset=utf-8" });
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = `PSZ-${event.reference}.ics`;
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}
