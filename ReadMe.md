# Kickoff Turf (Sports Turf Booking Website)

## How to run
1. Copy the `turf-booking` folder into your XAMPP `htdocs` directory (`C:\xampp\htdocs\turf-booking`).
2. Open XAMPP Control Panel and start **Apache** and **MySQL**.
3. Open `http://localhost/phpmyadmin`, click **Import**, and choose `turf-booking.sql` (it creates the `turf-booking` database and tables).
4. If your MySQL `root` user has a password, update `$password` in `connection.php`.
5. Open in your browser: `http://localhost/turf-booking`
6. Sign up, then make yourself the admin in phpMyAdmin:
   ```sql
   UPDATE users SET role='admin' WHERE email='your@email.com';
   ```
   Log out and log in again to see the **ADMIN** link.

Requires PHP 8.2 or newer (`mysqli_execute_query`).

## Folder & Page Structure
- **HTML Pages (100% HTML + CSS + JS):**
  - `index.html` — Home page (hero banner, sports options with images, turfs preview, how-it-works summary, offers & amenities)
  - `turfs.html` — Dedicated Turfs & Sports Arenas page (Turf A, Turf B specs, pricing, supported sports)
  - `book.html` — Live 7-day slot booking calendar with visual sport picker
  - `how-it-works.html` — Step-by-step booking guide, off-peak vs peak pricing table, welcome offer & cancellation rules
  - `faq.html` — Live-searchable Frequently Asked Questions
  - `policies.html` — Cancellation & refund policy, terms of use, footwear & safety rules, weather policy, privacy
  - `contact.html` — Venue info & Contact Us form
  - `partner.html` — List Your Turf partner request form
  - `my-bookings.html` — Customer booking history and self-cancellation
  - `admin.html` — Owner dashboard (upcoming bookings, expected income, partner requests, contact messages)
  - `login.html`, `signup.html` — Authentication pages
- **Minimal PHP Backend (Data & Auth only):**
  - `connection.php` — Database connection & shared helpers
  - `api.php` — JSON API for sessions, slots, bookings, cancellations, contact, partner requests, and admin data
- **Assets & Database:**
  - `css/style.css`, `js/script.js` — Responsive styling and frontend application logic
  - `images/` — Sports option images (`sport-football.jpg`, `sport-cricket.jpg`, `sport-box-cricket.jpg`, `sport-other.jpg`)
  - `turf-booking.sql` — Database schema and seed data
