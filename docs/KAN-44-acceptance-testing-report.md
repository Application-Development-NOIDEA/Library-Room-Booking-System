# KAN-44 – Student and staff acceptance testing report

**Result — Passed.** All 111 targeted automated tests passed. The tester also confirmed that the full backend regression suite and all manual scenarios passed. No unresolved major defects were reported.

| Project detail | Value |
| --- | --- |
| Project | Library Room Booking System |
| Jira issue | [KAN-44 – Complete end-to-end student and staff acceptance tests](https://syamarsya4.atlassian.net/browse/KAN-44) |
| Sprint | Sprint 6 |
| Tester | Ezralyn Dayalan |
| Report date | 31 December 2026 |
| Branch | `feature/kan-44-acceptance-testing` |

## 1. Objective and acceptance criteria

The objective was to verify that students and library staff could complete a room booking from reservation through checkout and see the outcome in usage reports. Testing also covered extension decisions, cancellations, waiting list offers and no-shows. KAN-44 requires these workflows to pass with no outstanding major defects.

## 2. Test environment

| Component | Configuration |
| --- | --- |
| Backend | Laravel with PHP 8.5.13 on Windows |
| Automated tests | Pest via Laravel Artisan, using SQLite in memory |
| Manual tests | Student and staff web portals with a separate local SQLite database |
| Manual test data | Two student accounts, one staff account and one discussion room |

The automated test configuration showed `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:` and a null database URL. The manual setup used a file-based database so the student and staff sessions could access the same test bookings across browser requests. Using one discussion room allowed a single reservation to fill the slot for waiting list testing.

## 3. Manual acceptance results

The tester confirmed that all scenarios below passed. Each row lists the action and the expected outcome used to assess it.

| ID | Action | Expected outcome | Result |
| --- | --- | --- | --- |
| TC01 | Sign in through the student and staff portals using the corresponding accounts. | Each user sees the dashboard for their role. | Pass |
| TC02 | Student A searches for a discussion room for an available slot. | The room appears as available for the selected time. | Pass |
| TC03 | Student A confirms the booking and opens its QR code. | The dashboard shows the confirmed booking and its QR code. | Pass |
| TC04 | Staff scans the QR code during the check-in window. | The booking changes to checked in and the staff dashboard records the key handover time. | Pass |
| TC05 | Student A requests an extension during the final 15 minutes with the next slot free. | Staff can see the pending request. | Pass |
| TC06 | Staff approves one extension and rejects another in a separate booking. | Approval extends the end time. Rejection preserves the original end time. | Pass |
| TC07 | Staff scans the QR code at checkout. | The booking changes to checked out and the staff dashboard records the key return time. | Pass |
| TC08 | Student A cancels a future booking with no one waiting. | The booking is cancelled and the slot becomes available again. | Pass |
| TC09 | Student A books the only discussion room. Student B joins the waiting list for the same slot. | Student B sees their position in the queue. | Pass |
| TC10 | Student A cancels the booking from TC09. Student B accepts the offer. | Student B receives one offer and acceptance creates a confirmed reservation for the room. | Pass |
| TC11 | Repeat the full-slot setup and leave Student A unchecked in through the 15-minute grace period. | The no-show processor marks Student A as a no-show and offers the released room to Student B. | Pass |
| TC12 | Staff opens the usage report for the period containing the test bookings. | Booking totals and usage figures reflect the activity for the selected period. | Pass |

## 4. Automated test results

The targeted run completed in **31.31 seconds** with **111 tests passed, 0 failed and 670 assertions**.

| Test suite | Tests passed |
| --- | ---: |
| BookingTest | 10 |
| BookingQrTest | 8 |
| StaffBookingTest | 6 |
| StaffDeskTest | 16 |
| BookingExtensionTest | 13 |
| WaitingListTest | 13 |
| WaitingListOfferTest | 8 |
| QueueFairnessTest | 32 |
| UsageReportTest | 5 |
| **Total** | **111** |

The automated checks also verified that the scheduler does not release a booking early, releases it only once at the 15-minute boundary and leaves checked-in bookings active. These checks complement the manual no-show scenario in TC11.

The tester confirmed that the **full backend regression suite passed**. Its test count, assertion count and duration were not recorded in this report. The figures above apply only to the targeted run.

### Reproducing the automated checks

From the backend directory, verify that Laravel is using the isolated testing configuration described in Section 2 before running either command. The feature tests use `RefreshDatabase`.

Targeted run

```powershell
php artisan test --filter="BookingTest|BookingQrTest|StaffDeskTest|BookingExtensionTest|WaitingListTest|WaitingListOfferTest|QueueFairnessTest|UsageReportTest"
```

The filter also matches `StaffBookingTest` because its name contains `BookingTest`.

Full regression run

```powershell
php artisan test
```

## 5. Defects and conclusion

No major defects were reported during acceptance testing. The results support closing KAN-44 for the tested student and staff workflows. Testing used local SQLite, so these results do not establish performance or concurrency behavior on the shared PostgreSQL database.
