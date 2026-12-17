# KAN-36 — Booking status & QR instruction usability review

**Owner:** Syazwina Marsya  
**Sprint:** KAN Sprint 4  
**Jira:** https://syamarsya4.atlassian.net/browse/KAN-36  
**Status:** Ready for manual review; DO NOT mark review complete until tests are run.

## Acceptance criteria

- [ ] Booking pages explain that **staff scan the QR at the counter**.
- [ ] Check-in opens 15 minutes before booking start; show the QR by 15 minutes after start.
- [ ] After that deadline, the QR expires; a reservation can be marked no-show and the room released.
- [ ] Students can cancel a confirmed booking **before** its start, not after.
- [ ] Booking statuses are understandable and visually distinguishable without relying on colour alone.
- [ ] A checked-in student can still access their QR to check out, even if the reserved slot has just ended.
- [ ] Instructions remain readable on narrow mobile screens and all actions work with keyboard navigation.
- [ ] Usability review completed with actual results recorded below.

## Usability tasks for testers

Record the date, tester role (student/staff), task completion, time, confusion, and any issue.

| Test | Task | Expected behavior | Outcome | Notes / screenshot |
| --- | --- | --- | --- | --- |
| U1 | Student books a room and reads the confirmation | Clear next step to My Bookings + QR; check-in guide visible | Not run | |
| U2 | Student opens My Bookings and explains the check-in window | Recognizes staff scan, 15-min early opening and 15-min grace | Not run | |
| U3 | Student opens QR dialog and identifies what to do with QR | QR shown, privacy note and status information easy to see | Not run | |
| U4 | Student compares Confirmed, Checked in, Checked out, Cancelled, No show | Explains status and correct next action | Not run | |
| U5 | Student attempts to cancel before/after start (test booking) | Clear cancellation rule and feedback; no unintended changes | Not run | |
| U6 | Student views booking pages on mobile width ~375px | Guidance cards fit without horizontal scrolling | Not run | |
| U7 | Tester navigates by keyboard and checks readable text | Logical focus order, labels and status feedback | Not run | |
| U8 | Staff confirms counter/QR instructions match actual process | No mismatched instructions or misleading QR behavior | Not run | |

## Real review record — fill after testing

- **Review date:** [date]
- **Reviewers/testers and roles:** [actual names/roles or anonymized identifiers]
- **Environment:** [device, browser, local/staging URL]
- **Tasks completed successfully:** [number]/8
- **Most confusing wording or navigation:** [actual findings]
- **Highest-priority UX defect and action:** [actual findings and follow-up]
- **Retest results:** [actual results]
- **Evidence:** [links to screenshots and browser/terminal build output]

## Implementation notes

- React: `BookingCheckInGuide.jsx` / `.css`, `MyBookings.jsx` / `.css`, `BookingConfirmation.jsx`, `BookRoom.jsx`, `BookingQr.jsx` / `.css`, and `NextBookingCard.jsx`.
- The frontend continues to read booking status from Laravel, backed by Supabase PostgreSQL.
- No database migrations or real booking data changes are required for this UI task.
- During a real-QR demo, remember scanning in the production staff scan flow may check students in/out. Use a controlled test booking and a staff reviewer.
