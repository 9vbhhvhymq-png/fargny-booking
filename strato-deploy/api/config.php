<?php
// ============================================================
// Fargny Booking System — Configuration & Helpers
// ============================================================

// Hide PHP warnings/notices from response so they never corrupt JSON output.
@ini_set('display_errors', '0');
@ini_set('display_startup_errors', '0');
error_reporting(0);

// Buffer all output: anything echoed accidentally before json_response()
// is captured and discarded so the response stays valid JSON.
if (!ob_get_level()) ob_start();

// Convert uncaught exceptions and fatal errors into JSON error responses.
set_exception_handler(function ($e) {
    if (function_exists('ob_get_length') && ob_get_length()) { @ob_clean(); }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(500);
    }
    echo json_encode(['success' => false, 'error' => 'Server error: ' . $e->getMessage()]);
    exit;
});
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR])) {
        if (function_exists('ob_get_length') && ob_get_length()) { @ob_clean(); }
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(500);
        }
        echo json_encode(['success' => false, 'error' => 'Fatal: ' . $err['message']]);
    }
});

// The house is in France and every rule in this app is written in local
// terms — a window that closes at 23:59, a day that counts as "today".
// Pin the zone so a server move cannot shift a deadline by an hour.
date_default_timezone_set('Europe/Paris');

// Load .env from parent directory (not web-accessible)
function load_env() {
    $envFile = __DIR__ . '/../.env';
    if (!file_exists($envFile)) {
        $envFile = __DIR__ . '/.env';
    }
    if (!file_exists($envFile)) return;
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        $pos = strpos($line, '=');
        if ($pos === false) continue;
        $key = trim(substr($line, 0, $pos));
        $val = trim(substr($line, $pos + 1));
        // Remove surrounding quotes
        if ((strlen($val) > 1) && ($val[0] === '"' || $val[0] === "'") && $val[strlen($val)-1] === $val[0]) {
            $val = substr($val, 1, -1);
        }
        $_ENV[$key] = $val;
        putenv("$key=$val");
    }
}
load_env();

function env($key, $default = null) {
    return $_ENV[$key] ?? getenv($key) ?: $default;
}

// ---- Database connection (singleton) ----
function get_db(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $host = env('DB_HOST', 'localhost');
    $port = env('DB_PORT', '3306');
    $name = env('DB_NAME', 'fargny');
    $user = env('DB_USER', 'root');
    $pass = env('DB_PASS', '');

    $dsn = "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4";
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    return $pdo;
}

// ---- CORS ----
function cors_headers() {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '*';
    header("Access-Control-Allow-Origin: $origin");
    header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type, Authorization");
    header("Access-Control-Allow-Credentials: true");
    header("Content-Type: application/json; charset=utf-8");

    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

// ---- JSON helpers ----
function json_response($data, int $code = 200) {
    // Discard any stray output (PHP warnings, BOMs, accidental whitespace)
    // captured by the output buffer started in config.php so the body is
    // pure JSON.
    if (function_exists('ob_get_length') && ob_get_length()) { @ob_clean(); }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($code);
    } else {
        http_response_code($code);
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function json_success($data = null, int $code = 200) {
    json_response(['success' => true, 'data' => $data], $code);
}

function json_error(string $message, int $code = 400) {
    json_response(['success' => false, 'error' => $message], $code);
}

// Parsed once per request: php://input is not reliably re-readable on every
// PHP/SAPI combination, and the gate check now reads the body before the
// handler does. One body per request, so caching it is always correct.
function get_json_body(): array {
    static $cached = null;
    if ($cached !== null) return $cached;
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    $cached = is_array($data) ? $data : [];
    return $cached;
}

// ---- Auth helpers ----
function get_bearer_token(): ?string {
    // Try every location Apache/PHP might stash the Authorization header.
    // Strato strips HTTP_AUTHORIZATION on some request types; fall back to
    // REDIRECT_HTTP_AUTHORIZATION (set by mod_rewrite) and getallheaders().
    $candidates = [
        $_SERVER['HTTP_AUTHORIZATION']          ?? '',
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '',
        $_SERVER['Authorization']               ?? '',
    ];
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'Authorization') === 0) {
                $candidates[] = $value;
            }
        }
    }
    foreach ($candidates as $header) {
        if ($header && preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
            return $m[1];
        }
    }
    return null;
}

function get_auth_user(): ?array {
    $token = get_bearer_token();
    if (!$token) return null;

    $db = get_db();
    $stmt = $db->prepare("
        SELECT u.*
        FROM fargny_sessions s
        JOIN fargny_users u ON u.id = s.user_id
        WHERE s.token = ? AND s.expires_at > NOW()
        LIMIT 1
    ");
    $stmt->execute([$token]);
    $user = $stmt->fetch();
    return $user ?: null;
}

function require_auth(): array {
    $user = get_auth_user();
    if (!$user) {
        json_error('Authentication required', 401);
    }
    return $user;
}

function require_admin(): array {
    $user = require_auth();
    if (!$user['is_admin']) {
        json_error('Admin access required', 403);
    }
    return $user;
}

// How many months ahead regular bookings open. Mirrors
// REGULAR_MONTHS_AHEAD in index.html — keep the two in step.
if (!defined('REGULAR_MONTHS_AHEAD')) define('REGULAR_MONTHS_AHEAD', 3);

// Weeks run Friday to Friday: arrive Friday, depart the next Friday.
// 5 = Friday in PHP's 'w' (0 = Sunday).
if (!defined('WEEK_START_DOW')) define('WEEK_START_DOW', 5);

// Weeks used to start on Saturday. Bookings stored with a week id but no
// explicit dates would silently shift when the grid moved, so their real
// dates are pinned once, using the old definition, before the shift.
// Naturally idempotent: after the backfill no NULL-date rows remain.
function backfill_week_dates() {
    $db = get_db();
    $stmt = $db->query("
        SELECT id, week_id, year FROM fargny_bookings
        WHERE check_in_date IS NULL OR check_out_date IS NULL
    ");
    $rows = $stmt->fetchAll();
    if (!$rows) return;

    $legacyByYear = [];
    $upd = $db->prepare("UPDATE fargny_bookings SET check_in_date = ?, check_out_date = ? WHERE id = ?");
    foreach ($rows as $r) {
        $y = (int)$r['year'];
        if (!isset($legacyByYear[$y])) $legacyByYear[$y] = generate_weeks_saturday($y);
        foreach ($legacyByYear[$y] as $w) {
            if ($w['id'] === $r['week_id']) {
                // Whole week = 7 nights, departing the day after week end.
                $dep = new DateTime($w['end']);
                $dep->modify('+1 day');
                $upd->execute([$w['start'], $dep->format('Y-m-d'), $r['id']]);
                break;
            }
        }
    }
}

function generate_weeks_saturday(int $year): array {
    return build_weeks($year, 6);
}

// ---- Week generation (mirrors frontend logic) ----
function generate_weeks(int $year): array {
    return build_weeks($year, WEEK_START_DOW);
}

function build_weeks(int $year, int $startDow): array {
    $weeks = [];
    $d = new DateTime("$year-01-01");
    while ((int)$d->format('w') !== $startDow) {
        $d->modify('+1 day');
    }
    $weekNum = 1;
    while ((int)$d->format('Y') <= $year) {
        $start = clone $d;
        $end = clone $d;
        $end->modify('+6 days');
        if ((int)$start->format('Y') !== $year) break;
        $weeks[] = [
            'id' => $year . '-W' . str_pad($weekNum, 2, '0', STR_PAD_LEFT),
            'weekNum' => $weekNum,
            'start' => $start->format('Y-m-d'),
            'end' => $end->format('Y-m-d'),
            'month' => (int)$start->format('n') - 1,
        ];
        $d->modify('+7 days');
        $weekNum++;
    }
    return $weeks;
}

// ---- Roles -------------------------------------------------------------
// 'admin' | 'shareholder' | 'family_member'. Applied automatically so a
// deploy works without anyone running database/add-family-member-role.sql.
function ensure_role_columns() {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = get_db();
    try {
        $has = $db->query("SHOW COLUMNS FROM fargny_users LIKE 'role'")->fetch();
        if (!$has) {
            $db->exec("ALTER TABLE fargny_users
                       ADD COLUMN role ENUM('admin','shareholder','family_member')
                       NOT NULL DEFAULT 'shareholder' AFTER is_admin");
            $db->exec("UPDATE fargny_users SET role = 'admin' WHERE is_admin = 1");
        }
        $hasSh = $db->query("SHOW COLUMNS FROM fargny_users LIKE 'connected_shareholder_id'")->fetch();
        if (!$hasSh) {
            $db->exec("ALTER TABLE fargny_users
                       ADD COLUMN connected_shareholder_id INT UNSIGNED DEFAULT NULL AFTER role");
        }
    } catch (Exception $e) { /* tolerate: callers fall back to is_admin */ }
}

// ---- Profiles ----------------------------------------------------------
// Optional per-member profile fields plus their visibility flags. Applied
// automatically so a deploy works without anyone running
// database/007_profiles.sql. Every column is nullable or defaulted, so a
// member who never fills anything in behaves exactly as before.
function ensure_profile_columns() {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = get_db();
    $columns = [
        'photo_path'            => "VARCHAR(255) DEFAULT NULL",
        'bio'                   => "VARCHAR(200) DEFAULT NULL",
        'phone_e164'            => "VARCHAR(20) DEFAULT NULL",
        'pref_stay'             => "ENUM('week','midweek','weekend','none') NOT NULL DEFAULT 'none'",
        'pref_season'           => "VARCHAR(40) DEFAULT NULL",
        'home_town'             => "VARCHAR(80) DEFAULT NULL",
        'languages'             => "VARCHAR(40) DEFAULT NULL",
        'household_size'        => "TINYINT UNSIGNED DEFAULT NULL",
        // Who they usually come with: member ids, not a headcount.
        'travels_with'          => "JSON DEFAULT NULL",
        'skills'                => "JSON DEFAULT NULL",
        'open_to_share_default' => "TINYINT(1) NOT NULL DEFAULT 0",
        'vis_photo_bio'         => "TINYINT(1) NOT NULL DEFAULT 1",
        'vis_phone'             => "TINYINT(1) NOT NULL DEFAULT 1",
        'vis_town'              => "TINYINT(1) NOT NULL DEFAULT 1",
        'vis_stays'             => "TINYINT(1) NOT NULL DEFAULT 0",
        // When this member finished (or skipped) the walkthrough. NULL means
        // they have not seen it yet, so everyone gets it once.
        'onboarded_at'          => "DATETIME DEFAULT NULL",
        // Opts out of the recurring "these weeks just opened" mail. Never
        // silences anything about the member's own booking.
        'notify_opt_out'        => "TINYINT(1) NOT NULL DEFAULT 0",
    ];
    foreach ($columns as $name => $ddl) {
        try {
            $has = $db->query("SHOW COLUMNS FROM fargny_users LIKE '$name'")->fetch();
            if (!$has) {
                $db->exec("ALTER TABLE fargny_users ADD COLUMN `$name` $ddl");
            }
        } catch (Exception $e) { /* tolerate: readers fall back to defaults */ }
    }
}

// ---- Booking numbers ---------------------------------------------------
// Every booking carries the number the family already used on the old
// calendar: the two-digit year, then its position in that year's bookings,
// written after the member's name — "Jaap de Vries (26-31)".
//
// The number is stored, not derived, so it never moves. Deriving it from
// row order would renumber every later booking the moment an earlier one
// is cancelled, and by then the number is out in someone's inbox.
function ensure_booking_number_column() {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = get_db();
    try {
        $has = $db->query("SHOW COLUMNS FROM fargny_bookings LIKE 'booking_seq'")->fetch();
        if (!$has) {
            $db->exec("ALTER TABLE fargny_bookings ADD COLUMN `booking_seq` SMALLINT UNSIGNED DEFAULT NULL");
        }
    } catch (Exception $e) { return; }
    // One number per position per year, so a race cannot hand out a duplicate.
    try {
        $idx = $db->query("SHOW INDEX FROM fargny_bookings WHERE Key_name = 'uq_booking_seq'")->fetch();
        if (!$idx) {
            $db->exec("ALTER TABLE fargny_bookings ADD UNIQUE KEY `uq_booking_seq` (`year`, `booking_seq`)");
        }
    } catch (Exception $e) { /* an existing clash would block it; numbering still works */ }
}

// Column plus the one-off numbering of anything older. Read paths call
// this; assign_booking_number() deliberately does NOT, because it clears a
// row's number before claiming a new one and a backfill running in between
// would number that row first and burn a number.
function ensure_booking_numbers() {
    static $done = false;
    if ($done) return;
    $done = true;
    ensure_booking_number_column();
    backfill_booking_numbers();
}

// Bookings made before numbering existed are numbered in the order they
// were made, which is what the old list did. Runs until nothing is left
// unnumbered, then costs one empty lookup.
function backfill_booking_numbers() {
    $db = get_db();
    try {
        $rows = $db->query("
            SELECT id, year FROM fargny_bookings
            WHERE booking_seq IS NULL
            ORDER BY year, booked_at, id
        ")->fetchAll();
    } catch (Exception $e) { return; }
    if (!$rows) return;

    $next = [];
    foreach ($rows as $r) {
        $year = (int)$r['year'];
        if (!isset($next[$year])) {
            $stmt = $db->prepare("SELECT COALESCE(MAX(booking_seq), 0) AS m FROM fargny_bookings WHERE year = ?");
            $stmt->execute([$year]);
            $row = $stmt->fetch();
            $next[$year] = (int)($row['m'] ?? 0) + 1;
        }
        try {
            $db->prepare("UPDATE fargny_bookings SET booking_seq = ? WHERE id = ? AND booking_seq IS NULL")
               ->execute([$next[$year], (int)$r['id']]);
            $next[$year]++;
        } catch (Exception $e) { $next[$year]++; }
    }
}

// Claim the next number for a year. Retries on the unique key: two members
// booking in the same instant both compute the same next value, and one of
// them loses the insert rather than sharing a number.
function assign_booking_number(int $bookingId, int $year): ?int {
    ensure_booking_number_column();   // column only — never the backfill
    $db = get_db();
    for ($try = 0; $try < 5; $try++) {
        try {
            $stmt = $db->prepare("SELECT COALESCE(MAX(booking_seq), 0) + 1 AS n FROM fargny_bookings WHERE year = ?");
            $stmt->execute([$year]);
            $row = $stmt->fetch();
            $n = (int)($row['n'] ?? 1);
            $db->prepare("UPDATE fargny_bookings SET booking_seq = ? WHERE id = ?")->execute([$n, $bookingId]);
            return $n;
        } catch (Exception $e) { usleep(20000); }
    }
    return null;
}

// "26-31". Null while a booking has no number, so callers can tell the
// difference between "not numbered" and "number zero".
function format_booking_number($year, $seq): ?string {
    if ($seq === null || $seq === '' || !$year) return null;
    return sprintf('%02d-%d', ((int)$year) % 100, (int)$seq);
}

// ---- The annual booking cycle ------------------------------------------
// Every date below belongs to the season being booked. For booking year Y
// the clan window runs in November of Y-1; publication lands on 1 January
// of Y. The month/day of each boundary is configurable and recurs yearly,
// so a year row can be regenerated rather than typed in by hand.
//
// All times are Europe/Paris (pinned at the top of this file).
function cycle_boundaries(): array {
    return [
        // key                default    what it means
        'clan_open'        => '11-15',   // clan window opens (year Y-1)
        'clan_close'       => '11-29',   // clan window shuts, 23:59
        'clan_publish'     => '11-30',   // clan bookings become visible
        'clan_conflict_end'=> '12-09',   // clan conflicts resolved by 23:59
        'priority_open'    => '12-10',   // priority opens, blind
        'priority_publish' => '01-01',   // everything becomes visible (year Y)
        'priority_conflict_end' => '01-31',
        'committee_open'   => '02-01',
        'kickoff'          => '10-20',   // the announcement email (year Y-1)
    ];
}

// Which calendar year a boundary falls in, relative to the booking year.
// Everything from the kickoff to the priority opening happens the autumn
// before; publication onwards happens in the booking year itself.
function cycle_boundary_year(string $key, int $bookingYear): int {
    $previousAutumn = ['kickoff', 'clan_open', 'clan_close', 'clan_publish',
                       'clan_conflict_end', 'priority_open'];
    return in_array($key, $previousAutumn, true) ? $bookingYear - 1 : $bookingYear;
}

// Resolved YYYY-MM-DD for one boundary of one booking year. An admin can
// override any month/day through settings (cycle_<key> = 'MM-DD') without
// touching code; an override that is not MM-DD is ignored rather than
// allowed to produce a nonsense date.
function cycle_date(string $key, int $bookingYear): ?string {
    $defaults = cycle_boundaries();
    if (!isset($defaults[$key])) return null;
    $md = setting_get('cycle_' . $key, $defaults[$key]);
    if (!preg_match('/^\d{2}-\d{2}$/', $md)) $md = $defaults[$key];
    return cycle_boundary_year($key, $bookingYear) . '-' . $md;
}

// Which season the house is booking right now. A cycle for year Y opens
// with the kickoff on 20 October of Y-1, so from that day the year ahead is
// the one everybody is working on — and the one the app should open on.
// Read from the same configurable boundary as everything else, so moving
// the kickoff in settings moves this with it.
function cycle_current_season(?string $today = null): int {
    $t = $today ?: date('Y-m-d');
    $y = (int)substr($t, 0, 4);
    return $t >= cycle_date('kickoff', $y + 1) ? $y + 1 : $y;
}

// Every boundary for a booking year, resolved.
function cycle_dates(int $bookingYear): array {
    $out = [];
    foreach (array_keys(cycle_boundaries()) as $k) $out[$k] = cycle_date($k, $bookingYear);
    return $out;
}

// The columns phase_config gained when the cycle grew a conflict period
// and a committee phase. Added at runtime like every other migration here.
function ensure_phase_config_columns() {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = get_db();
    $columns = [
        'clan_publish'          => "DATE DEFAULT NULL",
        'clan_conflict_end'     => "DATE DEFAULT NULL",
        'priority_conflict_end' => "DATE DEFAULT NULL",
        'committee_start'       => "DATE DEFAULT NULL",
    ];
    foreach ($columns as $name => $ddl) {
        try {
            $has = $db->query("SHOW COLUMNS FROM fargny_phase_config LIKE '$name'")->fetch();
            if (!$has) $db->exec("ALTER TABLE fargny_phase_config ADD COLUMN `$name` $ddl");
        } catch (Exception $e) { /* readers fall back to cycle_date() */ }
    }
}

// ---- Where in the cycle we are ----------------------------------------
// One function the whole app asks, rather than each place re-deriving the
// rules from a pile of date comparisons.
//
//   before_clan     nothing open yet for this season
//   clan_window     15-29 Nov. Clan bookings accepted and BLIND: a clan
//                   stay is visible to the person who made it and to
//                   admins, and to nobody else. Not even as "taken" --
//                   showing the week as blocked would give the round away
//                   and defeat the point of bidding unseen.
//   clan_conflict   30 Nov - 9 Dec. Clan bookings published, overlaps
//                   flagged. Frozen: only a booking in conflict may change.
//   priority_blind  10 Dec - 31 Dec. Clan calendar final. Priority
//                   bookings accepted and blind.
//   priority_conflict  January. Everything published, overlaps flagged,
//                   frozen the same way.
//   open            the rest of the year. Priority still placeable, and
//                   visible at once.
function cycle_phase(int $bookingYear, ?string $today = null): string {
    $t  = $today ?: date('Y-m-d');
    $c  = cycle_dates($bookingYear);
    if ($t <  $c['clan_open'])             return 'before_clan';
    if ($t <= $c['clan_close'])            return 'clan_window';
    if ($t <= $c['clan_conflict_end'])     return 'clan_conflict';
    if ($t <  $c['priority_publish'])      return 'priority_blind';
    if ($t <= $c['priority_conflict_end']) return 'priority_conflict';
    return 'open';
}

// Is a stay of this phase hidden from everyone but its owner and admins?
// Clan stays are blind only while the clan window is open; once published
// they stay visible for good. Priority stays are blind until publication.
function booking_is_blind(string $bookingPhase, int $bookingYear, ?string $today = null): bool {
    $p = cycle_phase($bookingYear, $today);
    if ($bookingPhase === 'clan')     return $p === 'clan_window';
    if ($bookingPhase === 'priority') return in_array($p, ['priority_blind'], true);
    return false;
}

// During a conflict period the calendar is frozen: only a booking that
// actually overlaps another may be edited, so nobody quietly reshuffles
// while the clashes are being settled.
function cycle_is_frozen(int $bookingYear, ?string $today = null): bool {
    return in_array(cycle_phase($bookingYear, $today),
                    ['clan_conflict', 'priority_conflict'], true);
}

// ---- Settings (generic key/value) --------------------------------------
// Lives here rather than in gate.php because everything uses it now: the
// registration gate, the notification markers, the dry-run switch. A file
// that only requires config.php must still be able to read a setting.
function ensure_settings_table() {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        get_db()->exec("
            CREATE TABLE IF NOT EXISTS `fargny_settings` (
              `name`       VARCHAR(64) NOT NULL,
              `value`      TEXT,
              `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (Exception $e) { /* readers fall back to their default */ }
}

function setting_get(string $name, string $default = ''): string {
    ensure_settings_table();
    try {
        $stmt = get_db()->prepare("SELECT value FROM fargny_settings WHERE name = ? LIMIT 1");
        $stmt->execute([$name]);
        $row = $stmt->fetch();
    } catch (Exception $e) { return $default; }
    if (!$row || $row['value'] === null || $row['value'] === '') return $default;
    return (string)$row['value'];
}

function setting_set(string $name, string $value) {
    ensure_settings_table();
    try {
        get_db()->prepare("
            INSERT INTO fargny_settings (name, value, updated_at) VALUES (?, ?, NOW())
            ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = NOW()
        ")->execute([$name, $value]);
    } catch (Exception $e) {}
}

// ---- Released priority bookings ----------------------------------------
// A priority booking may be given up and used again on other dates, but
// the dates it held do not simply come back to that member as an ordinary
// booking: otherwise priority becomes a way to hold a prime week outside
// the 3-month window, drop it, take the same week as a regular booking and
// still have the priority left over. So every release is remembered.
function ensure_priority_release_table() {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        get_db()->exec("
            CREATE TABLE IF NOT EXISTS `fargny_priority_releases` (
              `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
              `user_id`        INT UNSIGNED NOT NULL,
              `year`           SMALLINT UNSIGNED NOT NULL,
              `check_in_date`  DATE NOT NULL,
              `check_out_date` DATE NOT NULL,
              `released_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_user_year` (`user_id`, `year`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (Exception $e) { /* the rule simply does not bite until it exists */ }
}

// Record the nights a member gave up when their priority booking went away.
// Called wherever a priority booking is actually removed — an approved
// cancellation or an admin deletion. Moving a booking is not a release:
// the member still holds their one priority stay.
function record_priority_release(array $booking) {
    if (($booking['phase'] ?? '') !== 'priority') return;
    ensure_priority_release_table();
    $in  = $booking['check_in_date']  ?? null;
    $out = $booking['check_out_date'] ?? null;
    if (!$in || !$out) return;
    try {
        get_db()->prepare("
            INSERT INTO fargny_priority_releases (user_id, year, check_in_date, check_out_date)
            VALUES (?, ?, ?, ?)
        ")->execute([(int)$booking['user_id'], (int)$booking['year'], $in, $out]);
    } catch (Exception $e) {}
}

// The night ranges this member has released. Used to keep them off those
// dates as a regular booking.
function priority_releases_for(int $userId): array {
    ensure_priority_release_table();
    try {
        $stmt = get_db()->prepare("
            SELECT year, check_in_date, check_out_date
            FROM fargny_priority_releases WHERE user_id = ?
        ");
        $stmt->execute([$userId]);
        return $stmt->fetchAll() ?: [];
    } catch (Exception $e) { return []; }
}

// The skill slugs a profile may claim. Anything else is rejected.
function profile_skill_slugs(): array {
    return ['garden', 'maintenance', 'cooking', 'pruning', 'cleaning'];
}

function profile_stay_prefs(): array {
    return ['week', 'midweek', 'weekend', 'none'];
}

function user_role(array $user): string {
    if (!empty($user['is_admin'])) return 'admin';
    $r = $user['role'] ?? 'shareholder';
    return in_array($r, ['admin', 'shareholder', 'family_member'], true) ? $r : 'shareholder';
}

function is_family_member(array $user): bool {
    return user_role($user) === 'family_member';
}

// ---- People who are not family at all ----------------------------------
// Somebody who is neither a shareholder nor a relative, but who is meant
// to see the calendar: a caretaker, a neighbour, a friend of the house.
// They get the family_member role, because that is what already enforces
// view-only everywhere, and this branch is what says they are not kin.
//
// Every user row needs a branch (NOT NULL, foreign key), and the nine
// family branches are the nine siblings — none of them fits. So there is
// one more, outside the family numbering so the family can still add a
// tenth branch of their own without colliding with it.
const GUEST_BRANCH_ID = 99;

function ensure_guest_branch(): int {
    static $done = false;
    if (!$done) {
        try {
            get_db()->prepare("
                INSERT INTO fargny_branches (id, name, color) VALUES (?, 'Gast', '#8B7D6B')
                ON DUPLICATE KEY UPDATE name = VALUES(name)
            ")->execute([GUEST_BRANCH_ID]);
            $done = true;
        } catch (Exception $e) { /* caller still gets the id; the FK will complain */ }
    }
    return GUEST_BRANCH_ID;
}

// Not a relative — view-only, and outside the family's own correspondence.
function is_guest_viewer(array $user): bool {
    return (int)($user['branch_id'] ?? 0) === GUEST_BRANCH_ID;
}

// Family members may look, sign up for events and join shared bookings,
// but they cannot create or change bookings, events or payments.
function require_shareholder(string $message = 'Family members cannot create bookings'): array {
    $user = require_auth();
    if (is_family_member($user)) json_error($message, 403);
    return $user;
}

// ---- Seed admin on first run ----
function seed_admin_if_needed() {
    $db = get_db();
    ensure_role_columns();

    // 1. Ensure 'Moritz Fromageot' exists in fargny_shareholders (branch 9 = Bertrand).
    //    Rename the legacy 'Moritz (1992)' entry if present; insert otherwise.
    $shStmt = $db->prepare("SELECT id, user_id FROM fargny_shareholders WHERE full_name = 'Moritz Fromageot' LIMIT 1");
    $shStmt->execute();
    $shRow = $shStmt->fetch();

    if (!$shRow) {
        $oldStmt = $db->prepare("SELECT id FROM fargny_shareholders WHERE full_name = 'Moritz (1992)' LIMIT 1");
        $oldStmt->execute();
        $oldRow = $oldStmt->fetch();
        if ($oldRow) {
            $db->prepare("UPDATE fargny_shareholders SET full_name = 'Moritz Fromageot', branch_id = 9 WHERE id = ?")
               ->execute([$oldRow['id']]);
            $shId = (int)$oldRow['id'];
        } else {
            $db->prepare("INSERT INTO fargny_shareholders (full_name, branch_id) VALUES ('Moritz Fromageot', 9)")
               ->execute();
            $shId = (int)$db->lastInsertId();
        }
        $shUserId = null;
    } else {
        $shId     = (int)$shRow['id'];
        $shUserId = $shRow['user_id'] ? (int)$shRow['user_id'] : null;
        $db->prepare("UPDATE fargny_shareholders SET branch_id = 9 WHERE id = ? AND branch_id != 9")
           ->execute([$shId]);
    }

    // 2. Ensure admin user exists as moritz@fromageot.eu (also handles old admin@fargny.org seed).
    $stmt = $db->prepare("SELECT id, email FROM fargny_users WHERE email IN ('moritz@fromageot.eu','admin@fargny.org') LIMIT 1");
    $stmt->execute();
    $existing = $stmt->fetch();

    if (!$existing) {
        $hash = password_hash('admin', PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO fargny_users (display_name, email, password_hash, branch_id, is_admin) VALUES (?, ?, ?, ?, ?)")
           ->execute(['Moritz Fromageot', 'moritz@fromageot.eu', $hash, 9, 1]);
        $userId = (int)$db->lastInsertId();
    } else {
        $userId = (int)$existing['id'];
        // Migrate old admin@fargny.org identity and always ensure is_admin=1
        $db->prepare("
            UPDATE fargny_users
            SET display_name = 'Moritz Fromageot',
                email        = 'moritz@fromageot.eu',
                branch_id    = 9,
                is_admin     = 1
            WHERE id = ?
              AND (email = 'admin@fargny.org' OR is_admin != 1 OR branch_id != 9)
        ")->execute([$userId]);
    }

    // 3. Link the shareholder row to the admin user if not already done.
    if ($shUserId !== $userId) {
        $db->prepare("UPDATE fargny_shareholders SET user_id = ? WHERE id = ?")
           ->execute([$userId, $shId]);
    }
}

// Try to seed admin (silently ignore if tables don't exist yet)
try { seed_admin_if_needed(); } catch (Exception $e) {}

// backfill_week_dates() is deliberately NOT called here any more.
//
// It was a one-off migration that never stopped: it ran on EVERY request
// and rewrote any booking with empty dates using the OLD Saturday week
// grid, so clan, priority and admin-made bookings were being stored a day
// off. Every booking now stores explicit dates at creation, so there is
// nothing left for it to fix and every run was a chance to corrupt more.
// The function is kept below so an admin can run it deliberately against
// a known set of rows, and admin/empty-dates lists what it would touch.
