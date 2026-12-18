# Changelog
All notable changes to GoLocal Wheels. Format: [Keep a Changelog](https://keepachangelog.com), versions: [SemVer](https://semver.org).

## [Unreleased]
### Changed
- Bike type buttons (Scooter, Geared, Royal Enfield, Electric, Cycle) now pick one type at a time: choosing another type turns the previous one off; tapping the chosen type again shows all types.

### Added
- **Online checks with Cashfree Secure ID** (switched off until `CASHFREE_CLIENT_ID` and `CASHFREE_CLIENT_SECRET` are in `app/.env`; see `.env.example`):
  - Booking form: optional driving licence number + date of birth. A valid licence marks the rider verified at once. A wrong licence still books (the team checks it on WhatsApp).
  - After booking: **Verify with DigiLocker** button – the rider shares the licence from the government DigiLocker app and comes back verified.
  - Riders page: **Check online** (licence + date of birth), and how each rider was verified (online, DigiLocker or by the team). Count of paid checks this month.
  - Shop page: **Bike papers** – add number plates and check owner, RC status, insurance date and blacklist (stolen / police case).
  - At most 3 paid checks per rider or plate per day. Every check is logged (`verify_log`). Aadhaar numbers are never stored.
  - Migration `006_online_checks.sql`. CI tests the checks against a pretend Cashfree (`tests/cashfree-mock.php`), never the real one.
- **Riders** page in the admin panel. Everyone who books is saved once per mobile number as *not verified*. The team calls or WhatsApps the rider (button: “Ask for licence”), types the driving licence number and presses **Verify**. Not verified riders can still book. Bookings show a “✓ Verified” or “Not verified – check licence” label, and the dashboard counts riders to verify. Database: new `riders` table and `bookings.rider_id` (migration `005_riders.sql`, which also adds riders for old bookings).
- Clean Google-style map on the website (OpenFreeMap “Liberty” style drawn with MapLibre GL, free, no API key). Libraries are served from our own server (`assets/maplibre-gl-5.24.1`, `assets/maplibre-gl-leaflet-0.1.4`). If the new map cannot load (old phone, no WebGL), the plain OpenStreetMap map is shown instead.
- Official GoLocal Wheels number **+91 99440 24999**: Call and WhatsApp buttons on the website (contact box above the footer, and in the footer), a “Call / WhatsApp” line in the partner WhatsApp message, and a help line in booking messages to shops and customers. Set in one place: `GLW_PHONE` in `src/app/lib/messages.php`.
- Faster page switching in the admin panel: a page starts loading when the pointer is on its link and is swapped in without a full reload (thin progress bar at the top). Back/forward buttons still work.
- **Delete all shops** (bottom of Shops → All, type DELETE to confirm) to start a fresh shop list. PG owners are not touched.
- A shop can be saved without a map location; the location is only required before it goes on the website.
- New **PG** section in the admin panel for PG owners (possible partners): own list with To contact / Interested / Partner / Not interested tabs, WhatsApp and Call buttons, notes and call history. Admin only – never shown on the website.
- "Coming soon" homepage with a speedometer, a riding bike and ride tips. The full site stays at `/index.html` until launch.
- No double bookings: a bike can only be booked on days it is free. The booking form checks the dates as you pick them, and the server checks again when you book.
- Bikes can be switched off (not bookable) without deleting them.
- Clearer booking steps: Waiting for shop → Accepted → Picked up → Returned, or Refused / Cancelled.
- Database table for shop owner logins (used by the shop panel in the next update).
- Admin Dashboard: after login you see bookings waiting, pickups today, this month's bookings, shops to contact and shops on the website, plus upcoming pickups and the latest shop notes. New login page with the logo.
- Faster loading: map library and font served from our own server, smaller header logo, longer browser caching. Smoother speedometer needle on the coming-soon page.
- Cleaner admin panel: even spacing, buttons that line up, one height for all buttons and fields, shops shown as cards on phones, one-line menu and filters.
- WhatsApp button now copies the message and opens the chat; you paste it, so the emojis arrive correctly (WhatsApp breaks emojis in pre-typed link text). New "📋 Copy message" button.
- Visitors no longer see the hosting "I'm not a robot" check (kept on for the admin login).
- App icon from the GoLocal Wheels logo: shows in browser tabs, on the Mac Dock and on phone home screens (favicon, Apple touch icon and web app manifest).
- Admin panel: 💬 WhatsApp and 📞 Call buttons for every shop. WhatsApp opens a ready, professional intro message from John; the panel notes who was messaged. "Message next shop" goes through the list one by one. Landline numbers show Call only.

### Removed
- The old “Add shop list” button that read a private `shops-research.json` file on the server. New shop lists are now added by the developer from an Excel file.

## [1.1.0] – 2026-11-24
### Changed
- Deploys are now pull-based: GitHub signals `deploy-hook.php` with a secret token and the server downloads and installs the exact commit itself (backup + migrations included). No FTP account or hosting password is stored on GitHub.

### Added
- README badges and a screenshot of the website.
- Project moved to GitHub with the team project standard: folder layout, docs, VS Code settings, docker-compose for local development.
- Database migrations (`database/migrations`) run automatically on deploy, with a backup before each change.
- Daily database backup script (keeps 14 days).
- CI: PHP lint, migrations, sample data and smoke test on every pull request.
- Deploy by Git: `develop` → staging, `main` → production.
- Settings read from `.env` instead of `config.php`; private code moved outside the web root.
- `setup.php` replaces `install.php` (creates the first admin only).

## [1.0.0] – 2026-11-21 (before Git)
### Added
- Live map website with filters, near me, directions, ride routes.
- Saved bookings with booking ID and status.
- Admin panel: bookings, shops, bikes, WhatsApp shortcuts.
- 30 researched shops (Pondicherry + Chennai) and call-to-approve flow.
- HTTPS with Let’s Encrypt.
