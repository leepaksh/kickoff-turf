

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
