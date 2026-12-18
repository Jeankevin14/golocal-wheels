# Database

MariaDB 10.4 (same version locally, in CI and on the hosting).

## Tables
| Table | What it holds | Key fields |
|---|---|---|
| `shops` | Rental shops | city, name, area, lat, lng, phone, whatsapp, open_time, close_time, status (`pending`/`approved`/`hidden`), verified_at, is_sample, notes |
| `bikes` | Bikes of a shop | shop_id, type, model, price_day, price_hour, deposit, qty (how many identical bikes), active (1 = can be booked) |
| `bookings` | Booking requests | code, shop_id, bike_id, customer_name, customer_phone, rider_id, pickup_date, days, total, status (`new` waiting for shop → `confirmed` accepted → `picked_up` → `completed` returned; or `refused` / `cancelled`) |
| `shop_users` | Shop owner logins | shop_id, username, pass_hash, role (`owner`), must_change_pw, last_login |
| `shop_comments` | Call notes per shop | shop_id, note, approved, created_at |
| `pgs` | PG owners we contact as partners (admin only, never on the website) | city, name, area, phone, whatsapp, owner_name, status, notes |
| `pg_comments` | Call notes per PG | pg_id, note, created_at |
| `riders` | People who book, one per mobile number. Not verified riders can still book; the team checks the driving licence and marks them verified | phone (10 digits), name, status (`unverified`/`verified`), licence_no, dob, verify_method (`manual`/`licence`/`digilocker`), dl_name, dl_expiry, dg_ref, verified_at, verified_by |
| `bike_papers` | Number plates of a shop's bikes and the online RC check result | bike_id, reg_no, result (`not_checked`/`ok`/`problem`/`not_found`), owner, model, rc_status, insurance_upto, blacklist, checked_at |
| `verify_log` | Every paid online check (licence, DigiLocker, RC) – used for daily limits and the monthly count | kind, ref (Cashfree verification_id), target_id, result, created_at |
| `admins` | Admin logins | username, pass_hash |

**No double booking:** bookings that are waiting, accepted or picked up hold a bike. On every day of a new booking, those must stay below the bike's `qty` (see `src/app/lib/booking.php`).
| `schema_migrations` | Which migration files have run | version, applied_at |

## Rules
1. **Every schema change is a new numbered file** in `database/migrations/` (e.g. `003_add_owner_login.sql`), reviewed in a pull request. Never edit a file that has already run.
2. Migrations run automatically on deploy (`migrate.php`), after a backup. Locally: `php scripts/migrate.php`.
3. **Separate database per environment:** local (docker), staging (`…_staging`), production (`…_golocal`). Testing never uses production.
4. **Seeds** (`database/seeds/`) are sample data for local and staging only; `scripts/seed.php` refuses to run when `APP_ENV=production`.
5. Connection settings only through `.env` / environment variables.
6. Production database is not reachable from the internet (DirectAdmin: “localhost” only).

## Two database users (production and staging)
| User | Rights | Used by |
|---|---|---|
| `…_app` | SELECT, INSERT, UPDATE, DELETE | the website (`DB_USER`) |
| `…_golocal` (existing) | all on this database | migrations and backups (`DB_MIGRATE_USER`) |

DirectAdmin → Databases → *your database* → **Manage users** → *Create user* → untick everything except SELECT, INSERT, UPDATE, DELETE.

## Backups
- **Daily:** DirectAdmin → Cron Jobs → every day 02:30:
  `php /home/golocalwheels/domains/golocalwheels.com/app/scripts/backup.php`
  Keeps 14 days in `app/backups/` (outside the website).
- **Before every migration:** `migrate.php` takes a backup automatically.
- **Off-server copy:** once a week, download the newest file from File Manager → `app/backups/` (or use DirectAdmin’s own account backup).
- **Monthly restore test:** create an empty test database, import the newest backup (DirectAdmin → phpMyAdmin → Import, or `zcat file.sql.gz | mysql test_db`), check that `shops` and `bookings` have rows. Note the date in the checklist below.

| Restore tested on | By | Result |
|---|---|---|
| | | |
