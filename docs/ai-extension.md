# AI extension: how it works and how it is kept secure

The AI reads facility reports and suggests a **category**, a **severity** and a **short summary**.
It only ever runs on our Laravel backend. The browser never talks to the AI provider.

## The flow

```
Student browser ──(login token)──► Laravel API ──(API key, server only)──► Gemini
                                        │
                                        ├─ checks who is asking (student or staff)
                                        ├─ cleans the student's text (no tag break-outs, length limit)
                                        ├─ checks Gemini's answer is the exact JSON shape we expect
                                        └─ returns only: category, severity, confidence, short summary
```

| Feature | Endpoint | Who | Rate limit |
|---|---|---|---|
| Live category suggestion while typing | `POST /api/reports/suggest` | students | 30 / minute |
| Classify a submitted report | runs on the server after submit | automatic | - |
| Staff review of unsure results | `GET/POST /api/staff/issue-reports/review` | staff | - |
| Period summary for staff | `POST /api/staff/report-summaries` | staff | 5 / minute |

If the AI is off, fails or answers badly, the system falls back to keyword rules or to the staff
review queue. A report is never lost and the user never sees a provider error.

## Security rules

1. **The key lives only in `backend/.env`** (`GEMINI_API_KEY`). It is never in the frontend, never in
   git, never in a URL (it is sent in the `x-goog-api-key` header) and never in a log (`AiSecurity::redact`).
2. **Anything starting with `VITE_` is public.** Never put a key, token or password in a `VITE_` variable.
3. **Student text is treated as data.** `AiSecurity::clean` removes angle brackets and control characters
   and limits the length, so a student cannot close the `<report>` tag and write their own instructions.
4. **The AI's answer is checked** (`AiOutputValidator`): category and severity must be from our lists,
   the summary must be 5 to 300 characters, confidence a number from 0 to 1. Anything else goes to staff.
5. **Only the allowed fields are returned** to the browser. Provider errors are never passed on.
6. **Rate limits** protect the free quota. Roles are checked on every route (`auth:sanctum` + `role:`).

`tests/Feature/AiSecurityTest.php` checks all of the above.

## Setting up

`backend/.env` (never commit this file):

```
AI_DRIVER=gemini            # none = AI off, everything goes to staff review
AI_MIN_CONFIDENCE=0.7
GEMINI_API_KEY=your-key
GEMINI_MODEL=gemini-3.1-flash-lite
```

Then run `php artisan config:clear`. Teammates each use their own key; do not share keys in chat.

## If a key leaks

1. Create a new key in Google AI Studio and delete the old one.
2. Put the new key in `backend/.env` and run `php artisan config:clear`.
3. Remove the leaked value from wherever it was posted. Deleting a file in a new commit does **not**
   remove it from git history, so always replace the key as well.