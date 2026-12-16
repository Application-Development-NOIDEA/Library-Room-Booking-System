import "./BookingCheckInGuide.css";

/** Shared, student-facing instructions that mirror the Laravel QR and cancellation rules. */
export default function BookingCheckInGuide({ compact = false }) {
  return (
    <section className={`check-in-guide${compact ? " check-in-guide--compact" : ""}`} aria-labelledby="check-in-guide-title">
      <div className="check-in-guide__heading">
        <span aria-hidden="true" className="check-in-guide__icon">▣</span>
        <div>
          <h2 id="check-in-guide-title">How library check-in works</h2>
          <p>Keep your booking QR ready for staff at the counter.</p>
        </div>
      </div>
      <ol className="check-in-guide__steps">
        <li>
          <strong>1. Open your booking QR</strong>
          <span>Go to My Bookings and select <b>View QR</b>. Keep the code private.</span>
        </li>
        <li>
          <strong>2. Check in at the counter</strong>
          <span>Ask library staff to scan it. Check-in opens <b>15 minutes before</b> the start time.</span>
        </li>
        <li>
          <strong>3. Check out with staff</strong>
          <span>Show the QR again when leaving and return the room key if one was issued.</span>
        </li>
      </ol>
      <p className="check-in-guide__warning">
        <strong>Don't miss the check-in window.</strong> You must check in within 15 minutes after your
        booking starts. After that, the QR expires and the room may be released as a no-show.
        If you cannot attend, cancel in My Bookings <strong>before</strong> the booking starts;
        online cancellation is unavailable once it has started.
      </p>
    </section>
  );
}
