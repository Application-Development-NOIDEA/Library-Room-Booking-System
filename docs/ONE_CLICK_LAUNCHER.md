# One-click launcher (Windows)

Double-click `START.bat` in the repository root to start the Room Booking System locally.

## Requirements (first run)
- Node.js and npm available on PATH.
- PHP **8.3 or newer** and Composer available on PATH.
- The project's database service, if your local Laravel configuration needs one.
- Clone the repository on your PC first; this launcher runs local development servers, not a public deployment.

## What the launcher does
1. Checks for `frontend/package.json`, `backend/artisan`, Node.js, npm, PHP, and Composer.
2. Installs React dependencies using `npm ci` if `frontend/node_modules` is missing.
3. Installs Laravel dependencies using `composer install` if `backend/vendor` is missing.
4. Creates `backend/.env` from `.env.example` (only if absent) and generates an application key.
5. Starts the Laravel API at **http://127.0.0.1:8000** and React/Vite at **http://127.0.0.1:5173** in separate terminal windows.
6. Opens the student page. The staff page is at **http://127.0.0.1:5173/staff.html**.

## Important initial setup
- Edit `backend/.env` to match the database the team is using. This script does **not** create tables, run migrations, start MySQL, or seed data automatically.
- If you use SQLite, ensure the configured database file exists and apply the project's migrations as appropriate.
- If you use MySQL, start your database service and configure the host, database, user and password.
- The frontend's existing `frontend/.env` controls its API URL and Supabase settings. Check that it targets the Laravel API at port 8000 when applicable.
- Run `npm ci` or `composer install` again manually if dependencies change after the initial installation.
- Existing servers using ports 8000 or 5173 must be stopped before launching.
- The browser may open before the servers finish booting. Refresh once they are ready.

## Stop
Close both **Room Booking - Laravel API** and **Room Booking - React Frontend** terminal windows or press Ctrl+C in each.

## Troubleshooting
If a command is not recognized, install the required program, reopen the terminal, and try again. If the backend reports a database error, check the database and `backend/.env`. If a port is already in use, stop the existing process first.

**Security:** Never commit local `.env` credentials to GitHub; ensure actual secrets are ignored and rotate any previously exposed credentials.
