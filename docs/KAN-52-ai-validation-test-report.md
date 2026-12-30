# KAN-52 — AI output validation, staff review & fallback acceptance

Jira: https://syamarsya4.atlassian.net/browse/KAN-52

## Current implemented workflow (verified in the main branch)

1. Student submits an issue report. Backend persists the report independently of AI availability.
2. `IssueReportAnalyzer` obtains an AI result and `AiOutputValidator` checks its JSON schema, allowed issue categories, allowed severity levels, summary length, and numeric confidence in [0, 1].
3. Valid answers at or above `services.ai.min_confidence` (default 0.7) become `auto_accepted`.
4. Low-confidence, malformed, and failed-provider results become `needs_review`, with reason `low_confidence`, `invalid_output`, or `ai_error`.
5. Only authenticated staff can view `GET /api/staff/issue-reports/review` and post a decision to `POST /api/staff/issue-reports/{report}/review`.
6. Staff submissions validate category, severity and summary, record `reviewed_by`/`reviewed_at`, and reject duplicate decisions with HTTP 409.
7. Period summaries use a rule-based fallback when AI is unavailable. The student category suggestion also supports a rule-based fallback.

## New Sprint 5 test suite

`backend/tests/Feature/Sprint5AiReviewAcceptanceTest.php`

| Test | Expected behavior |
| --- | --- |
| High-confidence valid output (0.98) | Auto accepted, not in staff queue |
| Low confidence (0.20) | Waiting for review, AI suggestion shown to staff |
| Staff correction | Persists revised category/severity and reviewer identity |
| Repeat review | HTTP 409; earlier decision remains |
| Invalid category, high apparent confidence | Rejected to staff review; no blind trust |
| AI provider throws exception | Issue report retained, `ai_error`, review queue available |

Existing complementary suites: `AiOutputValidatorTest.php`, `IssueReportAnalyzerTest.php`, `StaffIssueReviewTest.php`, `AiSecurityTest.php`, `ReportSummaryTest.php`, `CategorySuggestionTest.php`.

## Commands to run locally

From `backend/`:

```powershell
php artisan test tests/Feature/Sprint5AiReviewAcceptanceTest.php
php artisan test tests/Feature/AiOutputValidatorTest.php tests/Feature/IssueReportAnalyzerTest.php tests/Feature/StaffIssueReviewTest.php tests/Feature/ReportSummaryTest.php
```

Uses your project-configured test database (`phpunit.xml`: SQLite in memory). Keep the live AI provider/API keys out of test output. No real Gemini calls are made by the new deterministic acceptance suite.

## Manual staff review demonstration

1. Use a **controlled test issue** with a low-confidence AI response or a simulated provider failure. Do not edit live student records merely for a demonstration.
2. Open staff dashboard's issue review panel; verify that the report is marked as requiring review.
3. Review the original student description and any AI suggestion. Enter the corrected category, severity and summary.
4. Save the decision. Confirm the item disappears from the pending queue and the reviewer/time are recorded.
5. Demonstrate fallback with a controlled failure: the issue remains stored and staff can still handle it.
6. Screenshot the queue **before**, review form, queue **after**, and a Laravel terminal showing test results.

## Test and review record

| Evidence | Status |
| --- | --- |
| Existing AI handling and staff review code inspected | Verified in code |
| KAN-52 additional acceptance suite committed | Added; not executed |
| All automated tests passed | Awaiting local execution |
| Human staff reviewed actual example | Awaiting demonstration |
| Final acceptance in Jira | Pending |

Do not mark KAN-52 Done until the tests and staff review scenario are demonstrated.
