import express from 'express';
import bcrypt from 'bcryptjs';
import crypto from 'node:crypto';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

const PORT = Number(process.env.PORT) || 3000;
const HOST = process.env.HOST || '0.0.0.0';

// Booking & auth constants
const OPEN_HOUR = 6;
const CLOSE_HOUR = 23;
const PEAK_FROM = 18;
const CANCEL_HOURS = 4;
const OFFER_AMOUNT = 100;
const OFFER_BOOKINGS = 3;
const ALLOWED_SPORTS = ['Football', 'Cricket', 'Box cricket', 'Other'];
const TZ = process.env.TZ || 'Asia/Kolkata';

const DEFAULT_ADMIN_EMAIL = (process.env.ADMIN_EMAIL || 'saibighnajitjena18@gmail.com').trim().toLowerCase();
const MAX_LOGIN_ATTEMPTS = 5;
const LOCKOUT_MS = 15 * 60 * 1000; // 15 minutes

// In-memory store matching the website_admin SQL schema (data resets on server restart)
const store = {
    nextUserId: 1,
    nextBookingId: 1,
    nextLeadId: 1,
    nextMessageId: 1,
    nextAdminId: 1,
    nextLogId: 1,
    roles: [
        { id: 1, name: 'super_admin', description: 'Full administrative control' },
        { id: 2, name: 'admin', description: 'Dashboard and booking management' },
        { id: 3, name: 'customer', description: 'Registered player account' }
    ],
    admins: [
        {
            id: 1,
            name: 'Site Administrator',
            email: DEFAULT_ADMIN_EMAIL,
            password_hash: null, // Claimed once via first-run setup or overridden by ADMIN_PASSWORD env var
            role_id: 1,
            role: 'super_admin',
            is_active: true,
            failed_attempts: 0,
            locked_until: null,
            last_login_at: null,
            created_at: null
        }
    ],
    admin_activity_logs: [],
    users: [],
    turfs: [
        {
            id: 1,
            name: 'Turf A',
            description: '5-a-side football or box cricket. Artificial grass, high nets, floodlights.',
            base_price: 700,
            peak_price: 1100
        },
        {
            id: 2,
            name: 'Turf B',
            description: '7-a-side football or net cricket. Larger pitch with a bench area.',
            base_price: 1000,
            peak_price: 1500
        }
    ],
    bookings: [],
    partner_requests: [],
    contact_messages: []
};

// In-memory session store & brute-force rate limit tracker
const SESSION_COOKIE = 'kt_sid';
const sessions = new Map();
const loginRateLimits = new Map(); // key: `${ip}|${email}` -> { count, lockedUntil }

// Date/time helpers anchored to Asia/Kolkata
function getKolkataParts(date = new Date()) {
    const dtf = new Intl.DateTimeFormat('en-CA', {
        timeZone: TZ,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hour12: false
    });
    const parts = {};
    for (const p of dtf.formatToParts(date)) {
        if (p.type !== 'literal') parts[p.type] = p.value;
    }
    return {
        year: Number(parts.year),
        month: Number(parts.month),
        day: Number(parts.day),
        hour: Number(parts.hour) % 24,
        minute: Number(parts.minute),
        second: Number(parts.second),
        dateStr: `${parts.year}-${parts.month}-${parts.day}`
    };
}

function addDaysToDateStr(dateStr, days) {
    const [y, m, d] = dateStr.split('-').map(Number);
    const dt = new Date(Date.UTC(y, m - 1, d + days));
    return dt.toISOString().slice(0, 10);
}

function kolkataHourToMs(dateStr, hour) {
    const [y, m, d] = dateStr.split('-').map(Number);
    return Date.UTC(y, m - 1, d, hour, 0, 0) - (5 * 60 + 30) * 60 * 1000;
}

function formatDayTabLabel(dateStr) {
    const [y, m, d] = dateStr.split('-').map(Number);
    const dt = new Date(Date.UTC(y, m - 1, d, 12, 0, 0));
    const wd = new Intl.DateTimeFormat('en-US', { timeZone: TZ, weekday: 'short' }).format(dt);
    const mon = new Intl.DateTimeFormat('en-US', { timeZone: TZ, month: 'short' }).format(dt);
    return `${wd} ${d} ${mon}`;
}

function formatFullDateLabel(dateStr) {
    const [y, m, d] = dateStr.split('-').map(Number);
    const dt = new Date(Date.UTC(y, m - 1, d, 12, 0, 0));
    const wd = new Intl.DateTimeFormat('en-US', { timeZone: TZ, weekday: 'long' }).format(dt);
    const mon = new Intl.DateTimeFormat('en-US', { timeZone: TZ, month: 'long' }).format(dt);
    return `${wd}, ${d} ${mon}`;
}

function formatSqlTimestamp(date = new Date()) {
    const p = getKolkataParts(date);
    const pad = (n) => String(n).padStart(2, '0');
    return `${p.dateStr} ${pad(p.hour)}:${pad(p.minute)}:${pad(p.second)}`;
}

store.admins[0].created_at = formatSqlTimestamp();

function fmtHour(h) {
    return `${(h % 12) || 12}${h >= 12 ? ' pm' : ' am'}`;
}

function slotPrice(turf, h) {
    return h >= PEAK_FROM ? Number(turf.peak_price) : Number(turf.base_price);
}

function canCancel(dateStr, hour) {
    return kolkataHourToMs(dateStr, hour) - Date.now() >= CANCEL_HOURS * 3600 * 1000;
}

function isValidEmail(email) {
    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
}

function isValidPhone(phone) {
    return /^[0-9]{10}$/.test(phone);
}

function safeEqual(a, b) {
    const bufA = Buffer.from(String(a ?? ''));
    const bufB = Buffer.from(String(b ?? ''));
    if (bufA.length !== bufB.length) return false;
    return crypto.timingSafeEqual(bufA, bufB);
}

function parseCookies(cookieHeader) {
    const out = {};
    if (!cookieHeader) return out;
    for (const part of cookieHeader.split(';')) {
        const idx = part.indexOf('=');
        if (idx === -1) continue;
        const key = part.slice(0, idx).trim();
        const val = part.slice(idx + 1).trim();
        try {
            out[key] = decodeURIComponent(val);
        } catch {
            out[key] = val;
        }
    }
    return out;
}

function isHttpsRequest(req) {
    const proto = String(req.headers['x-forwarded-proto'] || '').split(',')[0].trim();
    return req.secure || proto === 'https';
}

function setSessionCookie(req, res, sid) {
    const isHttps = isHttpsRequest(req);
    const attrs = [
        `${SESSION_COOKIE}=${encodeURIComponent(sid)}`,
        'Path=/',
        'HttpOnly',
        isHttps ? 'SameSite=None' : 'SameSite=Lax'
    ];
    if (isHttps) {
        attrs.push('Secure');
        attrs.push('Partitioned');
    }
    res.setHeader('Set-Cookie', attrs.join('; '));
}

function clearSessionCookie(req, res) {
    const isHttps = isHttpsRequest(req);
    const attrs = [
        `${SESSION_COOKIE}=`,
        'Path=/',
        'HttpOnly',
        'Max-Age=0',
        isHttps ? 'SameSite=None' : 'SameSite=Lax'
    ];
    if (isHttps) {
        attrs.push('Secure');
        attrs.push('Partitioned');
    }
    res.setHeader('Set-Cookie', attrs.join('; '));
}

function getClientIp(req) {
    const fwd = String(req.headers['x-forwarded-for'] || '').split(',')[0].trim();
    return fwd || req.ip || req.socket?.remoteAddress || 'unknown';
}

function logAdminActivity(req, { adminId = null, emailAttempted = '', action, details = '', status = 'success' }) {
    store.admin_activity_logs.unshift({
        id: store.nextLogId++,
        admin_id: adminId,
        email_attempted: String(emailAttempted || '').slice(0, 100),
        action: String(action || '').slice(0, 60),
        details: String(details || '').slice(0, 255),
        ip_address: getClientIp(req),
        user_agent: String(req.headers['user-agent'] || '').slice(0, 200),
        status: status === 'failure' ? 'failure' : 'success',
        created_at: formatSqlTimestamp()
    });
    if (store.admin_activity_logs.length > 200) {
        store.admin_activity_logs.length = 200;
    }
}

function hasEnvAdminPassword() {
    return typeof process.env.ADMIN_PASSWORD === 'string' && process.env.ADMIN_PASSWORD.length > 0;
}

function isAdminAccountConfigured() {
    if (hasEnvAdminPassword()) return true;
    const primary = store.admins.find((a) => a.email === DEFAULT_ADMIN_EMAIL);
    return Boolean(primary && primary.password_hash);
}

const app = express();
app.set('trust proxy', 1);
app.disable('x-powered-by');
app.use(express.urlencoded({ extended: false }));
app.use(express.json());

// Basic security headers (no X-Frame-Options so AI Studio preview iframe works)
app.use((_req, res, next) => {
    res.setHeader('X-Content-Type-Options', 'nosniff');
    res.setHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    next();
});

// Session middleware
app.use((req, res, next) => {
    const cookies = parseCookies(req.headers.cookie);
    let sid = cookies[SESSION_COOKIE];
    let session = sid ? sessions.get(sid) : undefined;
    if (!session) {
        sid = crypto.randomBytes(24).toString('hex');
        session = {
            uid: null,
            admin_id: null,
            admin_email: '',
            admin_name: '',
            fname: '',
            role: 'customer',
            csrf: crypto.randomBytes(16).toString('hex')
        };
        sessions.set(sid, session);
        setSessionCookie(req, res, sid);
    }
    req.sessionId = sid;
    req.session = session;
    next();
});

function isAdmin(req) {
    return req.session?.role === 'admin' || req.session?.role === 'super_admin';
}

function verifyOrigin(req, res) {
    const origin = req.headers.origin;
    if (!origin) return true; // Same-origin non-fetch or CLI check
    try {
        const originHost = new URL(origin).host.toLowerCase();
        const forwardedHost = String(req.headers['x-forwarded-host'] || '').split(',')[0].trim().toLowerCase();
        const reqHost = String(req.headers.host || '').trim().toLowerCase();
        if (originHost === forwardedHost || originHost === reqHost) {
            return true;
        }
    } catch {
        // Invalid Origin header
    }
    res.status(403).json({ ok: false, error: 'Cross-origin request blocked.' });
    return false;
}

function checkCsrf(req, res) {
    if (!verifyOrigin(req, res)) return false;
    const token = req.body?.csrf ?? req.headers['x-csrf-token'] ?? '';
    if (!token || !safeEqual(req.session.csrf, token)) {
        res.status(403).json({ ok: false, error: 'Invalid request. Reload the page and try again.' });
        return false;
    }
    return true;
}

function needLogin(req, res) {
    if (!req.session?.uid && !req.session?.admin_id) {
        res.status(401).json({ ok: false, error: 'Please log in first.', redirect: 'login.html' });
        return false;
    }
    return true;
}

function needAdmin(req, res) {
    if (!req.session?.uid && !req.session?.admin_id) {
        res.status(401).json({ ok: false, error: 'Admin login required.', redirect: 'admin-login.html' });
        return false;
    }
    if (!isAdmin(req)) {
        logAdminActivity(req, {
            adminId: req.session.admin_id || null,
            emailAttempted: req.session.admin_email || req.session.fname || '',
            action: 'unauthorized_admin_access',
            details: `Blocked access to ${String(req.query.action || req.body?.action || '')}`,
            status: 'failure'
        });
        res.status(403).json({ ok: false, error: 'Authorized administrator access required.', redirect: 'admin-login.html' });
        return false;
    }
    return true;
}

function regenerateSession(req, res, nextData) {
    sessions.delete(req.sessionId);
    const newSid = crypto.randomBytes(24).toString('hex');
    const newSession = {
        uid: null,
        admin_id: null,
        admin_email: '',
        admin_name: '',
        fname: '',
        role: 'customer',
        csrf: crypto.randomBytes(16).toString('hex'),
        ...nextData
    };
    sessions.set(newSid, newSession);
    setSessionCookie(req, res, newSid);
    return newSession;
}

function getRateLimitState(key) {
    const entry = loginRateLimits.get(key);
    if (!entry) return { blocked: false, count: 0, remainingMs: 0 };
    if (entry.lockedUntil && entry.lockedUntil > Date.now()) {
        return { blocked: true, count: entry.count, remainingMs: entry.lockedUntil - Date.now() };
    }
    if (entry.lockedUntil && entry.lockedUntil <= Date.now()) {
        loginRateLimits.delete(key);
        return { blocked: false, count: 0, remainingMs: 0 };
    }
    return { blocked: false, count: entry.count, remainingMs: 0 };
}

function recordFailedLogin(key) {
    const entry = loginRateLimits.get(key) || { count: 0, lockedUntil: null };
    entry.count += 1;
    if (entry.count >= MAX_LOGIN_ATTEMPTS) {
        entry.lockedUntil = Date.now() + LOCKOUT_MS;
    }
    loginRateLimits.set(key, entry);
    return entry;
}

// Unified API handler
async function handleApi(req, res) {
    const action = String(req.query.action ?? req.body?.action ?? '');

    try {
        switch (action) {
            case 'me': {
                const uid = req.session.uid;
                const adminActive = isAdmin(req);
                let offer = false;
                if (uid) {
                    const user = store.users.find((u) => u.id === uid);
                    offer = Boolean(user && user.bookings_made < OFFER_BOOKINGS);
                }
                return res.json({
                    ok: true,
                    logged_in: Boolean(uid || req.session.admin_id),
                    uid: uid || null,
                    fname: req.session.fname || req.session.admin_name || '',
                    is_admin: adminActive,
                    admin_email: adminActive ? req.session.admin_email : '',
                    role: adminActive ? req.session.role : (uid ? req.session.role : 'guest'),
                    csrf: req.session.csrf,
                    offer_eligible: offer,
                    offer_amount: OFFER_AMOUNT,
                    offer_bookings: OFFER_BOOKINGS,
                    cancel_hours: CANCEL_HOURS
                });
            }

            case 'admin_status': {
                const adminActive = isAdmin(req);
                return res.json({
                    ok: true,
                    configured: isAdminAccountConfigured(),
                    env_managed: hasEnvAdminPassword(),
                    admin_email: DEFAULT_ADMIN_EMAIL,
                    logged_in_admin: adminActive,
                    csrf: req.session.csrf,
                    admin: adminActive
                        ? {
                              name: req.session.admin_name || req.session.fname,
                              email: req.session.admin_email,
                              role: req.session.role
                          }
                        : null
                });
            }

            case 'admin_setup': {
                if (req.method !== 'POST') {
                    return res.status(405).json({ ok: false, error: 'Method not allowed' });
                }
                if (!checkCsrf(req, res)) return;

                if (isAdminAccountConfigured()) {
                    return res.status(403).json({
                        ok: false,
                        error: 'Admin password is already configured. Please use the login form.'
                    });
                }

                const name = String(req.body.name || 'Site Administrator').trim();
                const email = String(req.body.email || '').trim().toLowerCase();
                const password = String(req.body.password || '');
                const cpassword = String(req.body.cpassword || '');

                if (email !== DEFAULT_ADMIN_EMAIL) {
                    return res.status(400).json({
                        ok: false,
                        error: `Setup must use the designated admin email (${DEFAULT_ADMIN_EMAIL}).`
                    });
                }
                if (password.length < 8) {
                    return res.status(400).json({
                        ok: false,
                        error: 'Password must be at least 8 characters long.'
                    });
                }
                if (password !== cpassword) {
                    return res.status(400).json({ ok: false, error: 'Passwords do not match.' });
                }

                const primary = store.admins.find((a) => a.email === DEFAULT_ADMIN_EMAIL);
                if (!primary || primary.password_hash) {
                    return res.status(403).json({ ok: false, error: 'Admin account is already initialized.' });
                }

                primary.name = name || 'Site Administrator';
                primary.password_hash = await bcrypt.hash(password, 10);
                primary.last_login_at = formatSqlTimestamp();

                logAdminActivity(req, {
                    adminId: primary.id,
                    emailAttempted: primary.email,
                    action: 'admin_setup_completed',
                    details: 'Initial admin password set and hashed.',
                    status: 'success'
                });

                regenerateSession(req, res, {
                    admin_id: primary.id,
                    admin_email: primary.email,
                    admin_name: primary.name,
                    fname: primary.name,
                    role: primary.role
                });

                return res.json({
                    ok: true,
                    message: 'Admin account initialized.',
                    redirect: 'admin.html'
                });
            }

            case 'admin_login': {
                if (req.method !== 'POST') {
                    return res.status(405).json({ ok: false, error: 'Method not allowed' });
                }
                if (!checkCsrf(req, res)) return;

                const email = String(req.body.email || '').trim().toLowerCase();
                const password = String(req.body.password || '');

                if (!email || !isValidEmail(email) || !password) {
                    return res.status(400).json({ ok: false, error: 'Please enter a valid admin email and password.' });
                }

                const rateKey = `${getClientIp(req)}|${email}`;
                const rl = getRateLimitState(rateKey);
                if (rl.blocked) {
                    const mins = Math.ceil(rl.remainingMs / 60000);
                    logAdminActivity(req, {
                        emailAttempted: email,
                        action: 'admin_login_blocked',
                        details: `Rate limit active (${mins} min remaining)`,
                        status: 'failure'
                    });
                    return res.status(429).json({
                        ok: false,
                        error: `Too many failed login attempts. Try again in ${mins} minute(s).`
                    });
                }

                // 1) Check primary admin account (env ADMIN_PASSWORD always overrides claimed hash)
                let authenticated = null;
                if (email === DEFAULT_ADMIN_EMAIL && hasEnvAdminPassword()) {
                    if (safeEqual(password, process.env.ADMIN_PASSWORD)) {
                        const primary = store.admins.find((a) => a.email === DEFAULT_ADMIN_EMAIL);
                        authenticated = {
                            type: 'admin',
                            id: primary ? primary.id : 1,
                            email: DEFAULT_ADMIN_EMAIL,
                            name: primary ? primary.name : 'Site Administrator',
                            role: primary ? primary.role : 'super_admin'
                        };
                        if (primary) {
                            primary.failed_attempts = 0;
                            primary.locked_until = null;
                            primary.last_login_at = formatSqlTimestamp();
                        }
                    }
                } else {
                    const adminRecord = store.admins.find(
                        (a) => a.email === email && a.is_active && a.password_hash
                    );
                    if (adminRecord && (await bcrypt.compare(password, adminRecord.password_hash))) {
                        adminRecord.failed_attempts = 0;
                        adminRecord.locked_until = null;
                        adminRecord.last_login_at = formatSqlTimestamp();
                        authenticated = {
                            type: 'admin',
                            id: adminRecord.id,
                            email: adminRecord.email,
                            name: adminRecord.name,
                            role: adminRecord.role
                        };
                    } else {
                        // Also allow registered users explicitly promoted to role='admin'
                        const promotedUser = store.users.find(
                            (u) => u.email.toLowerCase() === email && u.role === 'admin'
                        );
                        if (promotedUser && (await bcrypt.compare(password, promotedUser.password))) {
                            authenticated = {
                                type: 'user',
                                id: promotedUser.id,
                                email: promotedUser.email,
                                name: `${promotedUser.fname} ${promotedUser.lname}`.trim(),
                                role: 'admin'
                            };
                        }
                    }
                }

                if (!authenticated) {
                    const state = recordFailedLogin(rateKey);
                    const adminRecord = store.admins.find((a) => a.email === email);
                    if (adminRecord) {
                        adminRecord.failed_attempts += 1;
                        if (adminRecord.failed_attempts >= MAX_LOGIN_ATTEMPTS) {
                            adminRecord.locked_until = formatSqlTimestamp(new Date(Date.now() + LOCKOUT_MS));
                        }
                    }
                    logAdminActivity(req, {
                        adminId: adminRecord ? adminRecord.id : null,
                        emailAttempted: email,
                        action: 'admin_login_failed',
                        details: `Attempt ${state.count}/${MAX_LOGIN_ATTEMPTS}`,
                        status: 'failure'
                    });
                    return res.status(401).json({
                        ok: false,
                        error: 'Invalid admin email or password.'
                    });
                }

                loginRateLimits.delete(rateKey);
                logAdminActivity(req, {
                    adminId: authenticated.type === 'admin' ? authenticated.id : null,
                    emailAttempted: authenticated.email,
                    action: 'admin_login_success',
                    details: `Signed in as ${authenticated.role}`,
                    status: 'success'
                });

                regenerateSession(req, res, {
                    uid: authenticated.type === 'user' ? authenticated.id : null,
                    admin_id: authenticated.type === 'admin' ? authenticated.id : null,
                    admin_email: authenticated.email,
                    admin_name: authenticated.name,
                    fname: authenticated.name,
                    role: authenticated.role
                });

                return res.json({
                    ok: true,
                    redirect: 'admin.html'
                });
            }

            case 'admin_logout': {
                if (req.method !== 'POST') {
                    return res.status(405).json({ ok: false, error: 'Method not allowed' });
                }
                if (!checkCsrf(req, res)) return;
                if (isAdmin(req)) {
                    logAdminActivity(req, {
                        adminId: req.session.admin_id || null,
                        emailAttempted: req.session.admin_email || '',
                        action: 'admin_logout',
                        details: 'Administrator signed out',
                        status: 'success'
                    });
                }
                sessions.delete(req.sessionId);
                clearSessionCookie(req, res);
                return res.json({ ok: true, redirect: 'admin-login.html' });
            }

            case 'turfs': {
                return res.json({ ok: true, turfs: store.turfs });
            }

            case 'slots': {
                const tidParam = Number(req.query.turf || store.turfs[0].id);
                const turf = store.turfs.find((t) => t.id === tidParam) || store.turfs[0];
                const tid = turf.id;

                const today = getKolkataParts().dateStr;
                const maxDate = addDaysToDateStr(today, 6);
                let date = String(req.query.date || today);
                if (!/^\d{4}-\d{2}-\d{2}$/.test(date) || date < today || date > maxDate) {
                    date = today;
                }

                const me = req.session.uid;
                const taken = new Map();
                for (const b of store.bookings) {
                    if (b.turf_id === tid && b.play_date === date) {
                        const user = store.users.find((u) => u.id === b.user_id);
                        taken.set(b.start_hour, {
                            start_hour: b.start_hour,
                            user_id: b.user_id,
                            fname: user ? user.fname : ''
                        });
                    }
                }

                const days = [];
                for (let i = 0; i < 7; i++) {
                    const d = addDaysToDateStr(today, i);
                    days.push({ date: d, label: formatDayTabLabel(d) });
                }

                const now = Date.now();
                const slots = [];
                for (let h = OPEN_HOUR; h < CLOSE_HOUR; h++) {
                    const past = kolkataHourToMs(date, h + 1) <= now;
                    const entry = taken.get(h);
                    const mine = Boolean(entry && ((me && entry.user_id === me) || isAdmin(req)));
                    slots.push({
                        hour: h,
                        label: `${fmtHour(h)} - ${fmtHour(h + 1)}`,
                        short_label: fmtHour(h),
                        peak: h >= PEAK_FROM,
                        price: slotPrice(turf, h),
                        status: entry ? 'taken' : past ? 'past' : 'free',
                        booked_by: mine ? entry.fname : ''
                    });
                }

                return res.json({
                    ok: true,
                    turfs: store.turfs,
                    turf,
                    date,
                    date_label: formatFullDateLabel(date),
                    days,
                    slots
                });
            }

            case 'book': {
                if (req.method !== 'POST') {
                    return res.status(405).json({ ok: false, error: 'Method not allowed' });
                }
                if (!needLogin(req, res)) return;
                if (!checkCsrf(req, res)) return;

                if (!req.session.uid) {
                    return res.status(400).json({ ok: false, error: 'Please use a player account to book slots.' });
                }

                const tid = Number(req.body.turf_id || 0);
                const date = String(req.body.date || '');
                const hour = Number(req.body.hour ?? -1);
                const dur = Number(req.body.duration || 1);
                const sport = String(req.body.sport || '');
                const today = getKolkataParts().dateStr;
                const maxDate = addDaysToDateStr(today, 6);

                const turf = store.turfs.find((t) => t.id === tid);
                if (
                    !turf ||
                    !/^\d{4}-\d{2}-\d{2}$/.test(date) ||
                    date < today ||
                    date > maxDate ||
                    !ALLOWED_SPORTS.includes(sport) ||
                    ![1, 2].includes(dur) ||
                    !Number.isInteger(hour) ||
                    hour < OPEN_HOUR ||
                    hour + dur > CLOSE_HOUR ||
                    kolkataHourToMs(date, hour + 1) <= Date.now()
                ) {
                    return res.status(400).json({ ok: false, error: 'That booking is not valid.' });
                }

                for (let i = 0; i < dur; i++) {
                    const conflict = store.bookings.some(
                        (b) => b.turf_id === tid && b.play_date === date && b.start_hour === hour + i
                    );
                    if (conflict) {
                        return res.status(409).json({
                            ok: false,
                            error: 'Sorry, one of those hours was just booked. Please pick another.'
                        });
                    }
                }

                const me = req.session.uid;
                const user = store.users.find((u) => u.id === me);
                const offer = Boolean(user && user.bookings_made < OFFER_BOOKINGS);
                const disc = offer ? OFFER_AMOUNT : 0;
                const createdAt = formatSqlTimestamp();

                for (let i = 0; i < dur; i++) {
                    store.bookings.push({
                        id: store.nextBookingId++,
                        user_id: me,
                        turf_id: tid,
                        play_date: date,
                        start_hour: hour + i,
                        sport,
                        amount: slotPrice(turf, hour + i),
                        discount: i === 0 ? disc : 0,
                        created_at: createdAt
                    });
                }
                if (user) user.bookings_made += 1;

                return res.json({
                    ok: true,
                    message: `${turf.name} booked for ${sport} on ${date} at ${fmtHour(hour)}. Pay at the counter. See My Bookings for the amount.`
                });
            }

            case 'login': {
                if (req.method !== 'POST') {
                    return res.status(405).json({ ok: false, error: 'Method not allowed' });
                }
                if (!checkCsrf(req, res)) return;

                const email = String(req.body.email || '').trim().toLowerCase();
                const password = String(req.body.password || '');
                const user = store.users.find((u) => u.email.toLowerCase() === email);

                if (user && (await bcrypt.compare(password, user.password))) {
                    regenerateSession(req, res, {
                        uid: user.id,
                        admin_id: null,
                        admin_email: user.role === 'admin' ? user.email : '',
                        admin_name: user.role === 'admin' ? `${user.fname} ${user.lname}`.trim() : '',
                        fname: user.fname,
                        role: user.role
                    });
                    return res.json({ ok: true, redirect: 'book.html' });
                }
                return res.status(401).json({ ok: false, error: 'Login Failed: Incorrect Email or Password' });
            }

            case 'signup': {
                if (req.method !== 'POST') {
                    return res.status(405).json({ ok: false, error: 'Method not allowed' });
                }
                if (!checkCsrf(req, res)) return;

                const fname = String(req.body.fname || '').trim();
                const lname = String(req.body.lname || '').trim();
                const phone = String(req.body.phone || '').trim();
                const email = String(req.body.email || '').trim().toLowerCase();
                const pwd = String(req.body.password || '');
                const cpwd = String(req.body.cpassword || '');

                if (!fname || !lname || !isValidEmail(email)) {
                    return res.status(400).json({ ok: false, error: 'Please fill in all fields with a valid email.' });
                }
                if (!isValidPhone(phone)) {
                    return res.status(400).json({ ok: false, error: 'Enter a 10-digit phone number.' });
                }
                if (pwd.length < 6) {
                    return res.status(400).json({ ok: false, error: 'Password must be at least 6 characters.' });
                }
                if (pwd !== cpwd) {
                    return res.status(400).json({ ok: false, error: 'Password mismatch.' });
                }

                const duplicate = store.users.some(
                    (u) => u.email.toLowerCase() === email || u.phone === phone
                );
                if (duplicate) {
                    return res.status(409).json({ ok: false, error: 'This email or phone number already has an account.' });
                }

                const passwordHash = await bcrypt.hash(pwd, 10);
                store.users.push({
                    id: store.nextUserId++,
                    fname,
                    lname,
                    phone,
                    email,
                    password: passwordHash,
                    role: 'customer',
                    bookings_made: 0,
                    created_at: formatSqlTimestamp()
                });
                return res.json({ ok: true, message: 'Account created. Please log in.', redirect: 'login.html' });
            }

            case 'logout': {
                sessions.delete(req.sessionId);
                clearSessionCookie(req, res);
                return res.json({ ok: true, redirect: 'login.html' });
            }

            case 'my_bookings': {
                if (!needLogin(req, res)) return;
                const rows = store.bookings
                    .filter((b) => b.user_id === req.session.uid)
                    .sort((a, b) => {
                        if (a.play_date !== b.play_date) return a.play_date < b.play_date ? 1 : -1;
                        return b.start_hour - a.start_hour;
                    })
                    .map((b) => {
                        const turf = store.turfs.find((t) => t.id === b.turf_id);
                        return {
                            ...b,
                            turf_name: turf ? turf.name : `Turf ${b.turf_id}`,
                            time_label: fmtHour(b.start_hour),
                            to_pay: Math.max(0, b.amount - b.discount),
                            can_cancel: canCancel(b.play_date, b.start_hour)
                        };
                    });
                return res.json({ ok: true, bookings: rows });
            }

            case 'cancel': {
                if (req.method !== 'POST') {
                    return res.status(405).json({ ok: false, error: 'Method not allowed' });
                }
                if (!needLogin(req, res)) return;
                if (!checkCsrf(req, res)) return;

                const id = Number(req.body.id || 0);
                const idx = store.bookings.findIndex((b) => b.id === id);
                if (idx !== -1) {
                    const b = store.bookings[idx];
                    if ((b.user_id === req.session.uid || isAdmin(req)) && (isAdmin(req) || canCancel(b.play_date, b.start_hour))) {
                        store.bookings.splice(idx, 1);
                        if (isAdmin(req)) {
                            logAdminActivity(req, {
                                adminId: req.session.admin_id || null,
                                emailAttempted: req.session.admin_email || '',
                                action: 'booking_cancelled',
                                details: `Cancelled booking #${id} (${b.play_date} ${fmtHour(b.start_hour)})`,
                                status: 'success'
                            });
                        }
                        return res.json({ ok: true, message: 'Booking cancelled.' });
                    }
                }
                return res.status(400).json({
                    ok: false,
                    error: `Free cancellation closes ${CANCEL_HOURS} hours before the slot. Please call us.`
                });
            }

            case 'contact': {
                if (req.method !== 'POST') {
                    return res.status(405).json({ ok: false, error: 'Method not allowed' });
                }
                if (!checkCsrf(req, res)) return;

                const name = String(req.body.name || '').trim();
                const email = String(req.body.email || '').trim();
                const phone = String(req.body.phone || '').trim();
                const subject = String(req.body.subject || '').trim();
                const message = String(req.body.message || '').trim();

                if (!name || !isValidEmail(email) || !subject || !message) {
                    return res.status(400).json({
                        ok: false,
                        error: 'Please fill in your name, a valid email, subject, and message.'
                    });
                }
                if (phone !== '' && !isValidPhone(phone)) {
                    return res.status(400).json({
                        ok: false,
                        error: 'Phone number must be 10 digits (or leave it blank).'
                    });
                }

                store.contact_messages.push({
                    id: store.nextMessageId++,
                    name,
                    email,
                    phone,
                    subject,
                    message,
                    created_at: formatSqlTimestamp()
                });
                return res.json({ ok: true, message: 'Message sent! Our turf desk will get back to you shortly.' });
            }

            case 'partner': {
                if (req.method !== 'POST') {
                    return res.status(405).json({ ok: false, error: 'Method not allowed' });
                }
                if (!checkCsrf(req, res)) return;

                const name = String(req.body.name || '').trim();
                const turf_name = String(req.body.turf_name || '').trim();
                const city = String(req.body.city || '').trim();
                const phone = String(req.body.phone || '').trim();

                if (!name || !turf_name || !city || !isValidPhone(phone)) {
                    return res.status(400).json({
                        ok: false,
                        error: 'Fill in every field and enter a 10-digit phone number.'
                    });
                }

                store.partner_requests.push({
                    id: store.nextLeadId++,
                    name,
                    turf_name,
                    city,
                    phone,
                    created_at: formatSqlTimestamp()
                });
                return res.json({ ok: true, message: 'Request received. We will get in touch.' });
            }

            case 'admin': {
                if (!needAdmin(req, res)) return;
                const today = getKolkataParts().dateStr;
                const upcoming = store.bookings
                    .filter((b) => b.play_date >= today)
                    .sort((a, b) => {
                        if (a.play_date !== b.play_date) return a.play_date < b.play_date ? -1 : 1;
                        return a.start_hour - b.start_hour;
                    })
                    .map((b) => {
                        const turf = store.turfs.find((t) => t.id === b.turf_id);
                        const user = store.users.find((u) => u.id === b.user_id);
                        return {
                            ...b,
                            turf: turf ? turf.name : `Turf ${b.turf_id}`,
                            fname: user ? user.fname : '',
                            lname: user ? user.lname : '',
                            phone: user ? user.phone : '',
                            time_label: fmtHour(b.start_hour),
                            to_pay: Math.max(0, b.amount - b.discount)
                        };
                    });

                const inc = upcoming.reduce((sum, b) => sum + b.to_pay, 0);
                const leads = [...store.partner_requests].sort((a, b) => b.id - a.id);
                const messages = [...store.contact_messages].sort((a, b) => b.id - a.id);
                const users = store.users.map((u) => ({
                    id: u.id,
                    fname: u.fname,
                    lname: u.lname,
                    email: u.email,
                    phone: u.phone,
                    role: u.role,
                    bookings_made: u.bookings_made,
                    created_at: u.created_at
                }));

                return res.json({
                    ok: true,
                    admin_profile: {
                        name: req.session.admin_name || req.session.fname,
                        email: req.session.admin_email,
                        role: req.session.role
                    },
                    stat: {
                        hrs: upcoming.length,
                        inc,
                        users: users.length,
                        leads: leads.length,
                        messages: messages.length
                    },
                    turfs: store.turfs,
                    users,
                    bookings: upcoming,
                    leads,
                    messages,
                    activity_logs: store.admin_activity_logs.slice(0, 50)
                });
            }

            case 'admin_update_turf': {
                if (req.method !== 'POST') {
                    return res.status(405).json({ ok: false, error: 'Method not allowed' });
                }
                if (!needAdmin(req, res)) return;
                if (!checkCsrf(req, res)) return;

                const id = Number(req.body.id || 0);
                const name = String(req.body.name || '').trim();
                const description = String(req.body.description || '').trim();
                const basePrice = Number(req.body.base_price);
                const peakPrice = Number(req.body.peak_price);

                const turf = store.turfs.find((t) => t.id === id);
                if (!turf || !name || !description || !Number.isFinite(basePrice) || !Number.isFinite(peakPrice) || basePrice <= 0 || peakPrice <= 0) {
                    return res.status(400).json({ ok: false, error: 'Please provide valid turf details and positive prices.' });
                }

                turf.name = name.slice(0, 50);
                turf.description = description.slice(0, 255);
                turf.base_price = Math.round(basePrice);
                turf.peak_price = Math.round(peakPrice);

                logAdminActivity(req, {
                    adminId: req.session.admin_id || null,
                    emailAttempted: req.session.admin_email || '',
                    action: 'turf_updated',
                    details: `Updated ${turf.name} (${turf.base_price}/${turf.peak_price})`,
                    status: 'success'
                });
                return res.json({ ok: true, message: `${turf.name} updated successfully.`, turf });
            }

            case 'admin_update_role': {
                if (req.method !== 'POST') {
                    return res.status(405).json({ ok: false, error: 'Method not allowed' });
                }
                if (!needAdmin(req, res)) return;
                if (!checkCsrf(req, res)) return;

                const userId = Number(req.body.user_id || 0);
                const newRole = String(req.body.role || '');
                if (!['customer', 'admin'].includes(newRole)) {
                    return res.status(400).json({ ok: false, error: 'Invalid role specified.' });
                }
                const user = store.users.find((u) => u.id === userId);
                if (!user) {
                    return res.status(404).json({ ok: false, error: 'User not found.' });
                }
                user.role = newRole;
                logAdminActivity(req, {
                    adminId: req.session.admin_id || null,
                    emailAttempted: req.session.admin_email || '',
                    action: 'user_role_updated',
                    details: `Set ${user.email} role to ${newRole}`,
                    status: 'success'
                });
                return res.json({ ok: true, message: `Updated ${user.email} to ${newRole}.` });
            }

            case 'admin_delete_lead': {
                if (req.method !== 'POST') {
                    return res.status(405).json({ ok: false, error: 'Method not allowed' });
                }
                if (!needAdmin(req, res)) return;
                if (!checkCsrf(req, res)) return;

                const id = Number(req.body.id || 0);
                const idx = store.partner_requests.findIndex((l) => l.id === id);
                if (idx === -1) return res.status(404).json({ ok: false, error: 'Request not found.' });
                const [removed] = store.partner_requests.splice(idx, 1);
                logAdminActivity(req, {
                    adminId: req.session.admin_id || null,
                    emailAttempted: req.session.admin_email || '',
                    action: 'lead_deleted',
                    details: `Removed partner request from ${removed.name}`,
                    status: 'success'
                });
                return res.json({ ok: true, message: 'Partner request removed.' });
            }

            case 'admin_delete_message': {
                if (req.method !== 'POST') {
                    return res.status(405).json({ ok: false, error: 'Method not allowed' });
                }
                if (!needAdmin(req, res)) return;
                if (!checkCsrf(req, res)) return;

                const id = Number(req.body.id || 0);
                const idx = store.contact_messages.findIndex((m) => m.id === id);
                if (idx === -1) return res.status(404).json({ ok: false, error: 'Message not found.' });
                const [removed] = store.contact_messages.splice(idx, 1);
                logAdminActivity(req, {
                    adminId: req.session.admin_id || null,
                    emailAttempted: req.session.admin_email || '',
                    action: 'message_deleted',
                    details: `Removed contact message from ${removed.name}`,
                    status: 'success'
                });
                return res.json({ ok: true, message: 'Contact message removed.' });
            }

            default:
                return res.status(400).json({ ok: false, error: 'Unknown action' });
        }
    } catch (err) {
        console.error('[Kickoff Turf API Error]', err);
        return res.status(500).json({ ok: false, error: 'Internal server error' });
    }
}

// Mount API on /api and keep /api.php as compatibility alias
app.all('/api', handleApi);
app.all('/api.php', handleApi);

// Serve only public static assets (never expose server.js, package.json, /xampp/, .env, etc.)
app.use('/css', express.static(path.join(__dirname, 'css')));
app.use('/js', express.static(path.join(__dirname, 'js')));
app.use('/images', express.static(path.join(__dirname, 'images')));

const PUBLIC_PAGES = new Set([
    'index.html',
    'turfs.html',
    'book.html',
    'how-it-works.html',
    'faq.html',
    'policies.html',
    'contact.html',
    'partner.html',
    'my-bookings.html',
    'admin-login.html',
    'login.html',
    'signup.html'
]);

app.get('/', (_req, res) => {
    res.sendFile(path.join(__dirname, 'index.html'));
});

// Protect /admin.html route on the server before sending the dashboard HTML
app.get('/admin.html', (req, res) => {
    if (!isAdmin(req)) {
        return res.redirect(302, '/admin-login.html');
    }
    return res.sendFile(path.join(__dirname, 'admin.html'));
});

app.get('/:page', (req, res, next) => {
    if (PUBLIC_PAGES.has(req.params.page)) {
        return res.sendFile(path.join(__dirname, req.params.page));
    }
    next();
});

app.use((_req, res) => {
    res.status(404).sendFile(path.join(__dirname, 'index.html'));
});

app.listen(PORT, HOST, () => {
    console.log(`Kickoff Turf server running on http://${HOST}:${PORT}`);
});
