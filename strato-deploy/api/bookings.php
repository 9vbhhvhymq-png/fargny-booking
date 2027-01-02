<?php
// ============================================================
// Bookings: CRUD, calendar, public-calendar
// ============================================================

function handle_bookings(string $action, string $id, string $method) {
    switch ($action) {
        case 'calendar':
            if ($method !== 'GET') json_error('GET required', 405);
            bookings_calendar();
            break;
        case 'public-calendar':
            if ($method !== 'GET') json_error('GET required', 405);
            bookings_public_calendar();
            break;
        case '':
            if ($method === 'GET') { bookings_list(); }
            elseif ($method === 'POST') { bookings_create(); }
            else json_error('Method not allowed', 405);
            break;
        default:
            // action is a booking ID
            if ($id === 'join') {
                if ($method === 'POST')        { bookings_join($action); }
                elseif ($method === 'DELETE')  { bookings_leave($action); }
                else json_error('Method not allowed', 405);
            }
            elseif ($method === 'DELETE') { bookings_cancel($action); }
            elseif ($method === 'PUT' || $method === 'PATCH' || $method === 'POST') { bookings_update($action); }
            else json_error('Method not allowed', 405);
    }
}

// ---- Occupancy helpers -------------------------------------------------
// A stay occupies NIGHTS, not days. Departure day and arrival day are the
// same changeover day: the guest who leaves on the 13th frees that date for
// the guest arriving on the 13th. Every range below is therefore expressed
// as [start, endExclusive) where endExclusive is the departure date.

function date_plus_days(string $d, int $n): string {
    $dt = new DateTime($d);
    $dt->modify(($n >= 0 ? '+' : '-') . abs($n) . ' days');
    return $dt->format('Y-m-d');
}

// Effective night range of a stored booking. A booking without explicit
// dates occupies its whole week (7 nights), so it departs the day after
// week end.
function booking_night_range(array $b, array &$weeksByYear): ?array {
    $start = $b['check_in_date'] ?? null;
    $end   = $b['check_out_date'] ?? null;
    if (!$start || !$end) {
        $y = (int)($b['year'] ?? 0);
        if (!isset($weeksByYear[$y])) $weeksByYear[$y] = generate_weeks($y);
        foreach ($weeksByYear[$y] as $w) {
            if ($w['id'] === ($b['week_id'] ?? '')) {
                if (!$start) $start = $w['start'];
                if (!$end)   $end   = date_plus_days($w['end'], 1);
                break;
            }
        }
    }
    return ($start && $end) ? [$start, $end] : null;
}

// Google Calendar: multi-day entries name the departure date (family
// convention), single-day entries occupy that one day.
function gcal_night_range(array $ev): ?array {
    $s = $ev['start_date'] ?? '';
    if (!$s) return null;
    $e = $ev['end_date'] ?? $s;
    $endExcl = ($e > $s) ? $e : date_plus_days($s, 1);
    return [$s, $endExcl];
}

// The three shapes a stay may take, measured from the Friday the week
// starts on. Mirrors STAY_SHAPES in index.html — keep the two in step.
function stay_shapes(array $week): array {
    $shapes = ['week' => [0, 7], 'midweek' => [3, 4], 'weekend' => [0, 3]];
    $out = [];
    foreach ($shapes as $kind => [$offset, $nights]) {
        $start = date_plus_days($week['start'], $offset);
        $out[$kind] = [
            'start'  => $start,
            'end'    => date_plus_days($start, $nights),
            'nights' => $nights,
        ];
    }
    return $out;
}

// What a clan or priority stay may be in this week. Both take the three
// shapes; a priority stay may ALSO take the days a special event leaves over
// in a week it partly occupies, whatever their length — otherwise nobody
// could reserve them. Each run of leftover nights is taken whole. Mirrors
// eventGapKinds() in index.html.
function allowed_shapes(string $phase, array $week): array {
    $shapes = stay_shapes($week);
    if ($phase !== 'priority') return $shapes;

    $weekEnd = date_plus_days($week['end'], 1);
    $stmt = get_db()->prepare("
        SELECT start_date, end_date FROM fargny_board_events
        WHERE start_date < ? AND end_date >= ? ORDER BY start_date
    ");
    $stmt->execute([$weekEnd, $week['start']]);
    $events = $stmt->fetchAll();
    if (!$events) return $shapes;

    $gaps = [];
    $from = $week['start'];
    foreach ($events as $ev) {
        if ($ev['start_date'] > $from) $gaps[] = [$from, $ev['start_date']];
        $from = max($from, date_plus_days($ev['end_date'], 1));
    }
    if ($from < $weekEnd) $gaps[] = [$from, $weekEnd];

    foreach ($gaps as $i => [$start, $end]) {
        $shapes['remaining days' . ($i ? ' ' . ($i + 1) : '')] = [
            'start'  => $start,
            'end'    => $end,
            'nights' => (int)round((strtotime($end) - strtotime($start)) / 86400),
        ];
    }
    return $shapes;
}

// Which week a date belongs to. A late-December date can fall in a week
// that belongs to the following year's grid, so both are checked.
function week_id_for_date(string $date): ?array {
    $y = (int)substr($date, 0, 4);
    foreach ([$y, $y - 1, $y + 1] as $cand) {
        foreach (generate_weeks($cand) as $w) {
            if ($date >= $w['start'] && $date <= $w['end']) {
                return ['week_id' => $w['id'], 'year' => $cand];
            }
        }
    }
    return null;
}

// Half-open interval overlap: touching at the changeover date is allowed.
function ranges_overlap(string $aStart, string $aEndExcl, string $bStart, string $bEndExcl): bool {
    return $aStart < $bEndExcl && $bStart < $aEndExcl;
}

// The clan round and the priority round are both blind: while one is open,
// two stays OF THAT KIND, in that year, may claim the same nights without
// either member being told. Refusing the second one would announce that the
// week had gone and turn the round into first come, first served. The clash
// is settled after publication. Nothing else may ever double-book.
function blind_overlap_allowed(string $phase, int $year, array $other): bool {
    if ($phase !== 'clan' && $phase !== 'priority') return false;
    return ($other['phase'] ?? '') === $phase
        && (int)($other['year'] ?? 0) === $year
        && booking_is_blind($phase, $year);
}

// The day a clash has to be settled by.
//
// Clan: the end of the clan conflict period. Priority: the end of January,
// except that a stay early in the year cannot wait that long — it is due
// fourteen days before the first arrival, but never sooner than a week
// after publication, so everybody gets some time.
function clash_deadline(string $phase, int $year, string $firstArrival): string {
    if ($phase === 'clan') return cycle_date('clan_conflict_end', $year);
    $soonest = date_plus_days(cycle_date('priority_publish', $year), 6);
    return min(cycle_date('priority_conflict_end', $year),
               max($soonest, date_plus_days($firstArrival, -14)));
}

// What outside the bookings table already holds these nights: the old
// Google Calendar, or a special event. Returns the refusal, or null.
// $except is a range the caller already occupies; entries overlapping it are
// ignored, because a stay often has its own copy in the old calendar.
function external_collision(string $start, string $end, ?array $except = null): ?string {
    $hits = function (string $s, string $e) use ($start, $end, $except): bool {
        if (!ranges_overlap($s, $e, $start, $end)) return false;
        return !($except && ranges_overlap($s, $e, $except[0], $except[1]));
    };

    // Stays still living in the old Google Calendar.
    require_once __DIR__ . '/google-calendar.php';
    $gcalEvents = @gcal_get_events();
    if (is_array($gcalEvents)) {
        foreach ($gcalEvents as $ev) {
            $r = gcal_night_range($ev);
            if ($r && $hits($r[0], $r[1])) return 'These dates are already booked via the existing calendar';
        }
    }

    // Special events reserve their dates; members join the event instead.
    // An event occupies its days, so it "departs" the day after end_date.
    foreach (get_db()->query("SELECT start_date, end_date FROM fargny_board_events")->fetchAll() as $ev) {
        if ($hits($ev['start_date'], date_plus_days($ev['end_date'], 1))) {
            return 'These dates are reserved for a special event — join the event instead';
        }
    }
    return null;
}

// Clan or priority stays that claim the same nights as another of their own
// kind: booking id => the stays it collides with, with enough about the OTHER
// stay to say whose it is, which nights are contested and by when. The banner used to say only "another branch",
// leaving the owner to find them by eye in the calendar — which is how a
// clash went three weeks past its deadline before anyone noticed.
//
// Several years at once, because the member's own list is NOT year-scoped:
// a clash on a stay in any year has to be named while the list shows
// another. A map built for one year leaves every other year's stay looking
// clash-free, so the banner that offers the move never appears.
//
// A round is included only once it is public — naming a clash while it is
// still blind would give the round away.
function clash_details(array $years): array {
    $years = array_values(array_unique(array_map('intval', $years)));
    $today = date('Y-m-d');
    if (!$years) return [];

    $db  = get_db();
    $in  = implode(',', array_fill(0, count($years), '?'));
    $stmt = $db->prepare("
        SELECT b.id, b.week_id, b.year, b.phase, b.check_in_date, b.check_out_date,
               b.user_id, b.branch_id, u.display_name, br.name AS branch_name
        FROM fargny_bookings b
        JOIN fargny_users u ON u.id = b.user_id
        JOIN fargny_branches br ON br.id = b.branch_id
        WHERE b.year IN ($in) AND b.phase IN ('clan','priority')
          AND b.cancellation_status NOT IN ('approved')
    ");
    $stmt->execute($years);
    $rows = $stmt->fetchAll();

    $weeksByYear = [];
    $info = [];
    $blind = [];
    foreach ($rows as $r) {
        $round = $r['phase'] . $r['year'];
        $blind[$round] = $blind[$round] ?? booking_is_blind($r['phase'], (int)$r['year'], $today);
        if ($blind[$round]) continue;
        $n = booking_night_range($r, $weeksByYear);
        if ($n) $info[(int)$r['id']] = ['row' => $r, 'range' => $n];
    }

    $map = [];
    foreach ($info as $idA => $a) {
        foreach ($info as $idB => $b) {
            if ($idA === $idB) continue;
            if ((int)$a['row']['year'] !== (int)$b['row']['year']) continue;
            if ($a['row']['phase'] !== $b['row']['phase']) continue;
            if (!ranges_overlap($a['range'][0], $a['range'][1], $b['range'][0], $b['range'][1])) continue;
            // The contested nights: where the two half-open ranges meet.
            // `to` is the departure day, so the last contested night is the
            // day before it — the same convention as everywhere else.
            $from = max($a['range'][0], $b['range'][0]);
            $to   = min($a['range'][1], $b['range'][1]);
            $firstArrival = min($a['range'][0], $b['range'][0]);
            $deadline = clash_deadline($a['row']['phase'], (int)$a['row']['year'], $firstArrival);
            $map[$idA][] = [
                'id'          => $idB,
                'phase'       => $b['row']['phase'],
                'user_id'     => (int)$b['row']['user_id'],
                'deadline'    => $deadline,
                // Too close to publication to give anybody a period to
                // settle it in: the board decides straight away.
                'urgent'      => $a['row']['phase'] === 'priority' && $firstArrival <= $deadline,
                'user_name'   => $b['row']['display_name'] ?? '',
                'branch_id'   => (int)$b['row']['branch_id'],
                'branch_name' => $b['row']['branch_name'] ?? '',
                'year'        => (int)$b['row']['year'],
                'week_id'     => $b['row']['week_id'],
                'from'        => $from,
                'to'          => $to,
                'last_night'  => date_plus_days($to, -1),
            ];
        }
    }
    return $map;
}

function format_booking(array $b): array {
    return [
        'id'                  => (int)$b['id'],
        'week_id'             => $b['week_id'],
        'year'                => (int)$b['year'],
        // "26-31" — shown after the member's name, as on the old calendar.
        'booking_number'      => format_booking_number($b['year'] ?? null, $b['booking_seq'] ?? null),
        'user_id'             => (int)$b['user_id'],
        'user_name'           => $b['display_name'] ?? '',
        'user_email'          => $b['email'] ?? '',
        'branch_id'           => (int)$b['branch_id'],
        'branch_name'         => $b['branch_name'] ?? '',
        'phase'               => $b['phase'],
        'check_in_date'       => $b['check_in_date'],
        'check_out_date'      => $b['check_out_date'],
        'open_to_share'       => (bool)$b['open_to_share'],
        'remarks'             => $b['remarks'] ?? '',
        'linked_user_ids'     => json_decode($b['linked_user_ids'] ?? '[]', true) ?: [],
        'admin_booked'        => (bool)$b['admin_booked'],
        'cancellation_status' => $b['cancellation_status'],
        'booked_at'           => $b['booked_at'],
        'payment_status'      => $b['payment_status'] ?? 'not_paid',
        'include_cleaning'    => (isset($b['cleaning_fee']) && $b['cleaning_fee'] !== null) ? ((float)$b['cleaning_fee'] > 0) : true,
    ];
}

function bookings_list() {
    $user = require_auth();
    ensure_booking_numbers();
    $year = (int)($_GET['year'] ?? date('Y'));
    $db = get_db();

    $stmt = $db->prepare("
        SELECT b.*, u.display_name, u.email, br.name AS branch_name,
               COALESCE(p.status, 'not_paid') AS payment_status,
               p.cleaning_fee AS cleaning_fee
        FROM fargny_bookings b
        JOIN fargny_users u ON u.id = b.user_id
        JOIN fargny_branches br ON br.id = b.branch_id
        LEFT JOIN fargny_payments p ON p.booking_id = b.id
        WHERE b.year = ? AND b.cancellation_status != 'approved'
        ORDER BY b.booked_at DESC
    ");
    $stmt->execute([$year]);
    $all = $stmt->fetchAll();

    // What other members may see depends on where the cycle is.
    //
    // While the clan window is open a clan stay is not merely anonymous,
    // it is ABSENT: the week must not even read as taken. Showing it as
    // blocked would tell everyone which weeks had gone and turn a blind
    // round into first-come-first-served with the names hidden. The same
    // applies to priority stays during their blind period.
    //
    // Your own booking and an admin's view are never filtered.
    $today = date('Y-m-d');
    $frozen = cycle_is_frozen($year, $today);

    // ALL bookings for the current user, across every year, for the My
    // Bookings sidebar. Fetched before the clashes because the years it
    // covers are part of what the clash map has to be built for.
    $stmtMy = $db->prepare("
        SELECT b.*, u.display_name, u.email, br.name AS branch_name,
               COALESCE(p.status, 'not_paid') AS payment_status,
               p.cleaning_fee AS cleaning_fee
        FROM fargny_bookings b
        JOIN fargny_users u ON u.id = b.user_id
        JOIN fargny_branches br ON br.id = b.branch_id
        LEFT JOIN fargny_payments p ON p.booking_id = b.id
        WHERE b.user_id = ? AND b.cancellation_status != 'approved'
        ORDER BY b.booked_at DESC
    ");
    $stmtMy->execute([$user['id']]);
    $myAll = $stmtMy->fetchAll();

    // Clashes are part of publication. Saying two people picked the same
    // week while the round is still blind would give it away, so a
    // round is only included once it is out in the open — clash_details()
    // decides that per year and per kind.
    //
    // Built for the year on screen AND every year the member's own list
    // reaches into, so a clash is never silently dropped for being filed
    // under a year the page is not showing.
    $clashYears = [$year];
    foreach ($myAll as $b) $clashYears[] = (int)$b['year'];
    $clashes = clash_details($clashYears);

    // Just the ids, for code that only asks whether a stay is in a clash.
    $clashIds = function (array $with): array {
        $ids = [];
        foreach ($with as $c) $ids[] = (int)$c['id'];
        return $ids;
    };

    $isMine = function (array $b) use ($user): bool {
        return (int)$b['user_id'] === (int)$user['id'];
    };
    $canSeeAll = !empty($user['is_admin']);

    $visible = [];
    foreach ($all as $b) {
        $blind = booking_is_blind((string)$b['phase'], $year, $today);
        if ($blind && !$canSeeAll && !$isMine($b)) continue;   // absent, not anonymous
        $with = $clashes[(int)$b['id']] ?? [];
        $fmt = format_booking($b);
        $fmt['clashes_with'] = $clashIds($with);
        // Who it clashes with and which nights. Only ever present once the
        // round is public, so this reveals nothing the calendar does not.
        $fmt['clash_with']   = $with;
        $fmt['is_blind']     = $blind;     // true only for your own, or to an admin
        $fmt['frozen']       = $frozen;
        $visible[] = $fmt;
    }

    // The member's own list is not anonymised, and it carries both the
    // clash flag and who the clash is with: this is where they are told to
    // go and change their dates, so it has to name the other branch.
    $withClash = function (array $b) use ($clashes, $clashIds): array {
        $with = $clashes[(int)$b['id']] ?? [];
        $fmt = format_booking($b);
        $fmt['clashes_with'] = $clashIds($with);
        $fmt['clash_with']   = $with;
        return $fmt;
    };

    json_success([
        'bookings'     => $visible,
        'cycle_phase'  => cycle_phase($year, $today),
        'cycle_frozen' => $frozen,
        'priority_paused_until' => $user['is_admin'] ? null
                                 : priority_paused_until((int)$user['id'], $year, $today),
        'my_bookings'  => array_map($withClash, $myAll),
        'weeks'       => generate_weeks($year),
    ]);
}

// While the priority clashes are being settled, no NEW priority bookings:
// otherwise somebody else could take the week one of the two was about to
// move to. Returns the day they open again, or null when this member may
// book. Whoever already placed this year's priority booking is never held
// back: moving it goes through bookings_update(), and a booking that was
// given up (see record_priority_release) may be placed again.
function priority_paused_until(int $userId, int $year, ?string $today = null): ?string {
    if (cycle_phase($year, $today) !== 'priority_conflict') return null;
    foreach (priority_releases_for($userId) as $rel) {
        if ((int)$rel['year'] === $year) return null;
    }
    return date_plus_days(cycle_dates($year)['priority_conflict_end'], 1);
}

// $forUser and $admin are set when an admin books in a member's name (see
// admin_book): the stay, its entitlement and its confirmation are the
// member's, and only the timing rules are waived, as for the admin's own.
function bookings_create(?array $forUser = null, ?array $admin = null) {
    $user = $forUser ?: require_shareholder('Family members cannot create bookings');
    $body = get_json_body();
    $db = get_db();

    $weekId       = $body['week_id'] ?? '';
    $year         = (int)($body['year'] ?? date('Y'));
    $phase        = $body['phase'] ?? '';
    $openToShare  = (bool)($body['open_to_share'] ?? false);
    $remarks      = trim($body['remarks'] ?? '');
    $linkedIds    = $body['linked_user_ids'] ?? [];
    $checkIn      = $body['check_in_date'] ?? null;
    $checkOut     = $body['check_out_date'] ?? null;

    if (!$weekId || !$phase) {
        json_error('week_id and phase required');
    }
    if (!in_array($phase, ['clan', 'priority', 'regular'])) {
        json_error('Invalid phase');
    }

    // Get phase config
    $stmt = $db->prepare("SELECT * FROM fargny_phase_config WHERE year = ? LIMIT 1");
    $stmt->execute([$year]);
    $cfg = $stmt->fetch();

    $today = date('Y-m-d');
    // Admins may ignore *timing* rules (phase windows, the 3-month horizon).
    // They may never ignore a collision: the house cannot hold two stays on
    // the same night, whoever is booking.
    $isAdmin = $admin ? true : (bool)$user['is_admin'];
    $name    = $user['display_name'];

    // ---- Phase validation (admin can bypass timing) ----
    // The cycle, not the old phase_config columns, is the source of truth:
    // one place decides what is open, and the emails quote the same dates.
    $cyclePhase = cycle_phase($year, $today);
    if (!$isAdmin) {
        if ($phase === 'clan' && $cyclePhase !== 'clan_window') {
            $c = cycle_dates($year);
            json_error('Clan bookings are only open from ' . $c['clan_open']
                     . ' to ' . $c['clan_close'] . '.');
        }
        // Priority opens on its date. New ones pause while the clashes are
        // settled; after that it can be placed any time in the year, and
        // shows at once. Before that date it does not exist yet.
        if ($phase === 'priority'
            && in_array($cyclePhase, ['before_clan', 'clan_window', 'clan_conflict'], true)) {
            $c = cycle_dates($year);
            json_error('Priority bookings open on ' . $c['priority_open'] . '.');
        }
        if ($phase === 'priority') {
            $until = priority_paused_until((int)$user['id'], $year, $today);
            if ($until) {
                json_error('New priority bookings open again on ' . $until . '. Until then, members '
                         . 'whose priority bookings overlap can settle that first.');
            }
        }
        // Regular is open all year; the rolling horizon below is its only
        // restriction.
    }

    // ---- Booking rules ----
    $branchId = (int)$user['branch_id'];

    // The house cannot be booked for nights that have already gone. This
    // applies to everyone, admins included: recording a stay after the fact
    // is an edit, not a booking.
    {
        $weeksForYear = generate_weeks($year);
        $wk = null;
        foreach ($weeksForYear as $w) { if ($w['id'] === $weekId) { $wk = $w; break; } }
        $arrivalDate = $checkIn ?: ($wk['start'] ?? null);
        if ($arrivalDate && $arrivalDate < $today) {
            json_error('That stay is in the past — bookings can only start from today');
        }
    }

    // Clan: max 1 per branch per year
    if ($phase === 'clan') {
        $stmt = $db->prepare("SELECT id FROM fargny_bookings WHERE year = ? AND branch_id = ? AND phase = 'clan' AND cancellation_status NOT IN ('approved') LIMIT 1");
        $stmt->execute([$year, $branchId]);
        if ($stmt->fetch()) json_error($admin ? "The branch of $name already has a clan booking this year" : 'Your branch already has a clan booking this year');
    }

    // Priority: max 1 per user per year.
    //
    // A clan booking spends the priority booking of whoever's name it is
    // in, so the two are one entitlement between them. Blocked in both
    // directions: taking the clan booking uses the priority, and having
    // used the priority means somebody else in the clan has to make the
    // clan booking. Without the second half a member could take their
    // priority in July and the clan week in November and end up with two.
    if ($phase === 'priority') {
        $stmt = $db->prepare("SELECT id FROM fargny_bookings WHERE year = ? AND user_id = ? AND phase = 'priority' AND cancellation_status NOT IN ('approved') LIMIT 1");
        $stmt->execute([$year, $user['id']]);
        if ($stmt->fetch()) json_error($admin ? "$name already has a priority booking this year" : 'You already have a priority booking this year');

        $stmt = $db->prepare("SELECT id FROM fargny_bookings WHERE year = ? AND user_id = ? AND phase = 'clan' AND cancellation_status NOT IN ('approved') LIMIT 1");
        $stmt->execute([$year, $user['id']]);
        if ($stmt->fetch()) {
            json_error($admin ? "The clan booking is in the name of $name, which uses their priority booking for this year"
                              : 'The clan booking is in your name, which uses your priority booking for this year');
        }
    }
    if ($phase === 'clan') {
        $stmt = $db->prepare("SELECT id FROM fargny_bookings WHERE year = ? AND user_id = ? AND phase = 'priority' AND cancellation_status NOT IN ('approved') LIMIT 1");
        $stmt->execute([$year, $user['id']]);
        if ($stmt->fetch()) {
            if ($admin) json_error("$name has already used their priority booking this year, and the clan booking would use it too");
            json_error('You have already used your priority booking this year, and the clan booking would use it too. Another shareholder of your clan can make it instead.');
        }
    }

    // ---- Which nights are being reserved -------------------------------
    // Clan and priority take one of the three shapes; regular is free-form,
    // bounded only by the booking horizon and by not colliding with anything.
    $weeks = generate_weeks($year);
    $week = null;
    foreach ($weeks as $w) { if ($w['id'] === $weekId) { $week = $w; break; } }

    if ($phase === 'clan' || $phase === 'priority') {
        if (!$week) json_error('Unknown week');
        // A booking sent without dates means the whole week, which is one of
        // the three shapes anyway.
        if (!$checkIn || !$checkOut) {
            $checkIn  = $week['start'];
            $checkOut = date_plus_days($week['end'], 1);
        }
        $shapes = allowed_shapes($phase, $week);
        $match = null;
        foreach ($shapes as $kind => $r) {
            if ($r['start'] === $checkIn && $r['end'] === $checkOut) { $match = $kind; break; }
        }
        if (!$match) {
            $options = [];
            foreach ($shapes as $kind => $r) $options[] = "$kind {$r['start']} to {$r['end']}";
            json_error('A clan or priority stay must be a week, a midweek or a weekend. Available for this week: '
                       . implode('; ', $options));
        }
    } else {
        // ---- Regular ---------------------------------------------------
        // Any arrival and any departure. The three shapes do not apply, and
        // there is no maximum length: the horizon is the only ceiling.
        if ($checkIn && $checkOut) {
            if ($checkOut <= $checkIn) json_error('Departure must be after arrival');
        } elseif ($week) {
            // No dates given: take the whole week, as before.
            $checkIn  = $week['start'];
            $checkOut = date_plus_days($week['end'], 1);
        } else {
            json_error('Arrival and departure dates are required');
        }

        // Bookings open a fixed number of months before ARRIVAL.
        $horizon = new DateTime();
        $horizon->modify('+' . REGULAR_MONTHS_AHEAD . ' months');
        if (!$isAdmin && new DateTime($checkIn) > $horizon) {
            json_error('These dates are not yet open for regular booking — bookings open '
                       . REGULAR_MONTHS_AHEAD . ' months ahead');
        }

        // Dates given up with a priority booking do not come back to the
        // same member as an ordinary one: the priority may be used again
        // elsewhere, but not to take these nights twice over.
        if (!$isAdmin) {
            foreach (priority_releases_for((int)$user['id']) as $rel) {
                if (ranges_overlap($rel['check_in_date'], $rel['check_out_date'], $checkIn, $checkOut)) {
                    json_error('You gave these nights up when you released your priority booking, '
                             . 'so they cannot be taken again as a regular booking. Your priority '
                             . 'booking is still free to use on other dates.');
                }
            }
        }

        // A free-form stay need not start in the week the client submitted,
        // so file it under the week its arrival actually falls in. The year
        // follows, because it is half of the booking number.
        $wk = week_id_for_date($checkIn);
        if ($wk) {
            $weekId = $wk['week_id'];
            $year   = (int)$wk['year'];
        }
    }

    $rangeStart = $checkIn;
    $rangeEnd   = $checkOut;

    // ---- Collisions ----------------------------------------------------
    // The same for every phase, and never bypassed — not even by an admin.
    // The house cannot hold two stays on the same night.

    // Other Fargny bookings. Rows stored without explicit dates occupy their
    // whole week, so effective dates are resolved in PHP: a NULL-date
    // fallback inside the SQL would match every booking.
    $stmt = $db->prepare("
        SELECT week_id, year, phase, check_in_date, check_out_date
        FROM fargny_bookings
        WHERE cancellation_status NOT IN ('approved')
    ");
    $stmt->execute();
    $weeksByYear = [];
    foreach ($stmt->fetchAll() as $ex) {
        $r = booking_night_range($ex, $weeksByYear);
        if (!$r) continue;
        if (!ranges_overlap($r[0], $r[1], $rangeStart, $rangeEnd)) continue;
        if (blind_overlap_allowed($phase, $year, $ex)) continue;
        json_error('These dates overlap with an existing booking');
    }

    $taken = external_collision($rangeStart, $rangeEnd);
    if ($taken) json_error($taken);

    // Deliberately no "one booking per user per week" rule: with free-form
    // regular dates, two separate stays in the same week are legitimate.
    // Overlaps — including an accidental double submit — are already caught
    // by the collision check above.

    // ---- Insert booking ----
    $stmt = $db->prepare("
        INSERT INTO fargny_bookings
            (week_id, year, user_id, branch_id, phase, check_in_date, check_out_date, open_to_share, remarks, linked_user_ids, admin_booked, admin_user_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $weekId, $year, $user['id'], $branchId, $phase,
        $checkIn, $checkOut,
        $openToShare ? 1 : 0,
        $remarks,
        json_encode($linkedIds),
        $admin ? 1 : 0,
        $admin ? (int)$admin['id'] : null,
    ]);
    $bookingId = (int)$db->lastInsertId();

    // The family's booking number, claimed straight away so it can go out
    // with the confirmation.
    $seq = assign_booking_number($bookingId, $year);

    // Create default payment record
    $db->prepare("INSERT INTO fargny_payments (booking_id) VALUES (?)")->execute([$bookingId]);

    // Send confirmation email
    try {
        require_once __DIR__ . '/email.php';
        $weeks = generate_weeks($year);
        $week = null;
        foreach ($weeks as $w) { if ($w['id'] === $weekId) { $week = $w; break; } }
        send_booking_confirmation($user, [
            'id' => $bookingId, 'week_id' => $weekId, 'phase' => $phase,
            'booking_number' => format_booking_number($year, $seq),
            'check_in_date' => $checkIn ?: ($week['start'] ?? ''), 'check_out_date' => $checkOut ?: ($week['end'] ?? ''),
            'admin_booked' => (bool)$admin,
        ]);
    } catch (Exception $e) {
        // Don't fail the booking if email fails
    }

    // Return the new booking
    $stmt = $db->prepare("
        SELECT b.*, u.display_name, u.email, br.name AS branch_name, 'not_paid' AS payment_status
        FROM fargny_bookings b
        JOIN fargny_users u ON u.id = b.user_id
        JOIN fargny_branches br ON br.id = b.branch_id
        WHERE b.id = ?
    ");
    $stmt->execute([$bookingId]);
    json_success(format_booking($stmt->fetch()), 201);
}

function bookings_cancel(string $idStr) {
    $user = require_shareholder('Family members cannot cancel bookings');
    $id = (int)$idStr;
    $db = get_db();

    $stmt = $db->prepare("SELECT * FROM fargny_bookings WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $booking = $stmt->fetch();
    if (!$booking) json_error('Booking not found', 404);

    // Only the booking owner or admin can request cancellation
    if ((int)$booking['user_id'] !== (int)$user['id'] && !$user['is_admin']) {
        json_error('Not authorized', 403);
    }

    // Set to pending cancellation
    $db->prepare("UPDATE fargny_bookings SET cancellation_status = 'pending' WHERE id = ?")->execute([$id]);

    // Notify admin
    try {
        require_once __DIR__ . '/email.php';
        send_cancellation_request($user, $booking);
    } catch (Exception $e) {}

    json_success(['cancellation_status' => 'pending']);
}

// Update an existing booking's editable fields (open_to_share, remarks).
// Only the owner or an admin may edit. Dates/week/phase are intentionally
// NOT editable here — those go through cancel + re-book.
function bookings_update(string $idStr) {
    $user = require_shareholder('Family members cannot change bookings');
    ensure_booking_numbers();
    $id = (int)$idStr;
    $body = get_json_body();
    $db = get_db();

    $stmt = $db->prepare("SELECT * FROM fargny_bookings WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $booking = $stmt->fetch();
    if (!$booking) json_error('Booking not found', 404);

    if ((int)$booking['user_id'] !== (int)$user['id'] && !$user['is_admin']) {
        json_error('Not authorized', 403);
    }

    $fields = [];
    $params = [];
    // What an admin changed, so the member can be told exactly what moved.
    $changes = [];
    // Set when an edit moves the stay into a different year.
    $movedToYear = null;
    $noteYes = function($v){ return $v ? 'yes' : 'no'; };
    if (array_key_exists('open_to_share', $body)) {
        $new = $body['open_to_share'] ? 1 : 0;
        if ((int)$booking['open_to_share'] !== $new) {
            $changes[] = ['label' => 'Open to share', 'from' => $noteYes($booking['open_to_share']), 'to' => $noteYes($new)];
        }
        $fields[] = 'open_to_share = ?';
        $params[] = $new;
    }
    if (array_key_exists('remarks', $body)) {
        $new = trim((string)$body['remarks']);
        if ((string)($booking['remarks'] ?? '') !== $new) {
            $changes[] = ['label' => 'Remark', 'from' => (string)($booking['remarks'] ?? '') ?: '—', 'to' => $new ?: '—'];
        }
        $fields[] = 'remarks = ?';
        $params[] = $new;
    }
    if (array_key_exists('linked_user_ids', $body)) {
        $fields[] = 'linked_user_ids = ?';
        $params[] = json_encode($body['linked_user_ids'] ?: []);
    }

    // Dates can be moved by an admin or by the member who made the booking
    // — the latter is how a clan clash gets resolved after the reveal. The
    // week it is filed under follows the new arrival date so it appears in
    // the right row, and the new nights must not collide with anything.
    if (array_key_exists('check_in_date', $body) || array_key_exists('check_out_date', $body)) {
        $newIn  = $body['check_in_date']  ?? $booking['check_in_date'];
        $newOut = $body['check_out_date'] ?? $booking['check_out_date'];
        if (!$newIn || !$newOut) json_error('Both arrival and departure dates are required');
        if ($newOut <= $newIn) json_error('Departure must be after arrival');
        if (!$user['is_admin'] && $newIn < date('Y-m-d')) {
            json_error('That stay is in the past — bookings can only start from today');
        }

        $ph     = $booking['phase'] ?? 'regular';
        $byr    = (int)$booking['year'];
        $inClash = false;
        if ($ph === 'clan' || $ph === 'priority') {
            $inClash = !empty(clash_details([$byr])[(int)$booking['id']]);
        }

        // During a conflict period the calendar is frozen. Only a booking
        // that actually overlaps another may move, so nobody reshuffles
        // quietly while the clashes are being settled.
        if (!$user['is_admin'] && cycle_is_frozen($byr)) {
            if (!$inClash) {
                json_error('Only bookings that overlap another can be changed at the moment. '
                         . 'The calendar is settled once the conflicts are resolved.');
            }
        }

        // A clan or priority stay normally moves only WITHIN the week it
        // was booked in, and never grows past seven nights. Shortening is
        // always allowed. A booking in conflict is the exception: it may
        // go to any free dates, because the whole point is to get out of
        // somebody else's way.
        if (!$user['is_admin'] && ($ph === 'clan' || $ph === 'priority') && !$inClash) {
            $homeWeek = null;
            foreach (generate_weeks($byr) as $w) {
                if ($w['id'] === $booking['week_id']) { $homeWeek = $w; break; }
            }
            if ($homeWeek) {
                $weekFirst = $homeWeek['start'];
                $weekLast  = date_plus_days($homeWeek['end'], 1);   // departure day
                if ($newIn < $weekFirst || $newOut > $weekLast) {
                    json_error('A clan or priority stay can only be moved within the week it was '
                             . 'booked in (' . $weekFirst . ' to ' . $weekLast . ').');
                }
            }
            $nights = (int)((strtotime($newOut) - strtotime($newIn)) / 86400);
            if ($nights > 7) json_error('A stay can never be longer than seven nights');
        }

        // Clan and priority stay one of the three shapes when they move.
        // An admin is the escape hatch and is not held to it.
        if (!$user['is_admin'] && ($ph === 'clan' || $ph === 'priority')) {
            $wkNew = week_id_for_date($newIn);
            $weekRow = null;
            if ($wkNew) {
                foreach (generate_weeks($wkNew['year']) as $w) {
                    if ($w['id'] === $wkNew['week_id']) { $weekRow = $w; break; }
                }
            }
            $ok = false;
            if ($weekRow) {
                foreach (allowed_shapes($ph, $weekRow) as $r) {
                    if ($r['start'] === $newIn && $r['end'] === $newOut) { $ok = true; break; }
                }
            }
            if (!$ok) json_error('A clan or priority stay must be a week, a midweek or a weekend');
        }

        $stmt = $db->prepare("
            SELECT id, week_id, year, phase, check_in_date, check_out_date
            FROM fargny_bookings
            WHERE id <> ? AND cancellation_status NOT IN ('approved')
        ");
        $stmt->execute([$id]);
        $weeksByYear = [];
        $newWeek = week_id_for_date($newIn);
        $newYear = $newWeek ? (int)$newWeek['year'] : $byr;
        foreach ($stmt->fetchAll() as $ex) {
            $r = booking_night_range($ex, $weeksByYear);
            if (!$r || !ranges_overlap($r[0], $r[1], $newIn, $newOut)) continue;
            if (blind_overlap_allowed($ph, $newYear, $ex)) continue;
            json_error('These dates overlap with an existing booking');
        }

        // A stay leaving a clash may go to any week, so it can now land on
        // an event or an old-calendar entry. Admins keep their free hand.
        if (!$user['is_admin']) {
            $taken = external_collision($newIn, $newOut, booking_night_range($booking, $weeksByYear));
            if ($taken) json_error($taken);
        }

        if ((string)$booking['check_in_date'] !== (string)$newIn) {
            $changes[] = ['label' => 'Arrival', 'from' => (string)$booking['check_in_date'] ?: '—', 'to' => (string)$newIn];
        }
        if ((string)$booking['check_out_date'] !== (string)$newOut) {
            $changes[] = ['label' => 'Departure', 'from' => (string)$booking['check_out_date'] ?: '—', 'to' => (string)$newOut];
        }
        $fields[] = 'check_in_date = ?';  $params[] = $newIn;
        $fields[] = 'check_out_date = ?'; $params[] = $newOut;

        $wk = week_id_for_date($newIn);
        if ($wk) {
            $fields[] = 'week_id = ?'; $params[] = $wk['week_id'];
            $fields[] = 'year = ?';    $params[] = $wk['year'];
            $movedToYear = (int)$wk['year'];
        }
    }

    // Admins can also clear a pending cancellation or cancel outright.
    if ($user['is_admin'] && array_key_exists('cancellation_status', $body)) {
        $cs = $body['cancellation_status'];
        if (!in_array($cs, ['none', 'pending', 'approved', 'rejected'], true)) {
            json_error('Invalid cancellation status');
        }
        $fields[] = 'cancellation_status = ?'; $params[] = $cs;
    }

    if (!$fields) json_error('Nothing to update');

    $params[] = $id;
    $db->prepare("UPDATE fargny_bookings SET " . implode(', ', $fields) . " WHERE id = ?")
       ->execute($params);

    // The booking number carries the year, so a stay moved across new year
    // cannot keep it: 26-31 is not a 2027 booking, and that year may already
    // have a 31. Release the old number before claiming one in the new year,
    // or the unique key rejects the move. The member is told in the same
    // email as the date change.
    if ($movedToYear !== null && $movedToYear !== (int)$booking['year']) {
        $oldNumber = format_booking_number($booking['year'], $booking['booking_seq'] ?? null);
        $db->prepare("UPDATE fargny_bookings SET booking_seq = NULL WHERE id = ?")->execute([$id]);
        $newNumber = format_booking_number($movedToYear, assign_booking_number($id, $movedToYear));
        if ($oldNumber !== $newNumber) {
            $changes[] = ['label' => 'Booking number', 'from' => $oldNumber ?: '—', 'to' => $newNumber ?: '—'];
        }
    }

    // Tell the member what an admin changed, and why. Never mail someone
    // about their own edit, and never for a no-op.
    if ($user['is_admin'] && $changes && (int)$booking['user_id'] !== (int)$user['id']) {
        try {
            $ownerStmt = $db->prepare("SELECT display_name, email FROM fargny_users WHERE id = ? LIMIT 1");
            $ownerStmt->execute([(int)$booking['user_id']]);
            $owner = $ownerStmt->fetch();
            if ($owner) {
                require_once __DIR__ . '/email.php';
                send_booking_changed($owner, $changes, (string)($body['admin_note'] ?? ''));
            }
        } catch (Exception $e) {}
    }

    $stmt = $db->prepare("
        SELECT b.*, u.display_name, u.email, br.name AS branch_name,
               COALESCE(p.status, 'not_paid') AS payment_status,
               p.cleaning_fee AS cleaning_fee
        FROM fargny_bookings b
        JOIN fargny_users u ON u.id = b.user_id
        JOIN fargny_branches br ON br.id = b.branch_id
        LEFT JOIN fargny_payments p ON p.booking_id = b.id
        WHERE b.id = ?
    ");
    $stmt->execute([$id]);
    json_success(format_booking($stmt->fetch()));
}

// Join a booking the owner marked "open to share". Open to every role —
// this is how family members take part without creating bookings.
function bookings_join(string $idStr) {
    $user = require_auth();
    $id = (int)$idStr;
    $db = get_db();

    $stmt = $db->prepare("SELECT * FROM fargny_bookings WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $booking = $stmt->fetch();
    if (!$booking) json_error('Booking not found', 404);
    if (!$booking['open_to_share']) json_error('This booking is not open to share', 403);
    if ((int)$booking['user_id'] === (int)$user['id']) json_error('This is your own booking');

    $linked = json_decode($booking['linked_user_ids'] ?? '[]', true) ?: [];
    $linked = array_values(array_unique(array_map('intval', $linked)));
    if (in_array((int)$user['id'], $linked, true)) json_error('You already joined this booking');

    $linked[] = (int)$user['id'];
    $db->prepare("UPDATE fargny_bookings SET linked_user_ids = ? WHERE id = ?")
       ->execute([json_encode($linked), $id]);

    json_success(['linked_user_ids' => $linked], 201);
}

function bookings_leave(string $idStr) {
    $user = require_auth();
    $id = (int)$idStr;
    $db = get_db();

    $stmt = $db->prepare("SELECT * FROM fargny_bookings WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $booking = $stmt->fetch();
    if (!$booking) json_error('Booking not found', 404);

    $linked = json_decode($booking['linked_user_ids'] ?? '[]', true) ?: [];
    $linked = array_values(array_filter(array_map('intval', $linked),
        fn($uid) => $uid !== (int)$user['id']));

    $db->prepare("UPDATE fargny_bookings SET linked_user_ids = ? WHERE id = ?")
       ->execute([json_encode($linked), $id]);

    json_success(['linked_user_ids' => $linked]);
}

function bookings_calendar() {
    $user = require_auth();
    ensure_booking_numbers();
    $year = (int)($_GET['year'] ?? date('Y'));
    $db = get_db();

    $today = date('Y-m-d');

    $stmt = $db->prepare("
        SELECT b.*, u.display_name, u.email, br.name AS branch_name,
               COALESCE(p.status, 'not_paid') AS payment_status,
               p.cleaning_fee AS cleaning_fee
        FROM fargny_bookings b
        JOIN fargny_users u ON u.id = b.user_id
        JOIN fargny_branches br ON br.id = b.branch_id
        LEFT JOIN fargny_payments p ON p.booking_id = b.id
        WHERE b.year = ? AND b.cancellation_status != 'approved'
    ");
    $stmt->execute([$year]);
    $all = $stmt->fetchAll();

    $visible = [];
    foreach ($all as $b) {
        // Always show user's own bookings in full
        if ((int)$b['user_id'] === (int)$user['id']) {
            $visible[] = format_booking($b);
            continue;
        }
        // Admin sees everything unredacted
        if ($user['is_admin']) {
            $visible[] = format_booking($b);
            continue;
        }
        // Regular phase always visible
        // A blind stay is left out of the calendar entirely for everyone
        // but its owner and an admin. Showing it as an anonymous block
        // would still tell the family which weeks had gone, which is the
        // one thing a blind round must not do. Same rule as the booking
        // tab, so the two always agree.
        if (booking_is_blind((string)$b['phase'], $year, $today)
            && empty($user['is_admin'])
            && (int)$b['user_id'] !== (int)$user['id']) {
            continue;
        }
        $visible[] = format_booking($b);
    }

    json_success([
        'bookings'      => $visible,
        'weeks'         => generate_weeks($year),
        'cycle_phase'   => cycle_phase($year, $today),
        'cycle_frozen'  => cycle_is_frozen($year, $today),
        'clan_blind'    => booking_is_blind('clan', $year, $today),
        'priority_blind'=> booking_is_blind('priority', $year, $today),
    ]);
}

function bookings_public_calendar() {
    // No auth required
    ensure_booking_numbers();
    $year = (int)($_GET['year'] ?? date('Y'));
    $db = get_db();

    $today = date('Y-m-d');

    $stmt = $db->prepare("
        SELECT b.*, u.display_name, u.email, br.name AS branch_name
        FROM fargny_bookings b
        JOIN fargny_users u ON u.id = b.user_id
        JOIN fargny_branches br ON br.id = b.branch_id
        WHERE b.year = ? AND b.cancellation_status NOT IN ('approved')
    ");
    $stmt->execute([$year]);
    $all = $stmt->fetchAll();

    // This endpoint is deliberately public, so it carries only what a
    // calendar needs: who has the house and when. Never contact details,
    // private remarks, linked members or anything from a profile.
    $public = function (array $b): array {
        $fmt = format_booking(array_merge($b, ['payment_status' => 'not_paid']));
        unset($fmt['user_email'], $fmt['remarks'], $fmt['linked_user_ids'],
              $fmt['payment_status'], $fmt['include_cleaning']);
        return $fmt;
    };

    // Nobody is signed in here, so there is no owner exception: a blind
    // stay is simply absent from the public calendar until it is published.
    $visible = [];
    foreach ($all as $b) {
        if (booking_is_blind((string)$b['phase'], $year, $today)) continue;
        $visible[] = $public($b);
    }

    // Also include board events
    $events = $db->query("
        SELECT be.*, COUNT(bs.id) AS signup_count
        FROM fargny_board_events be
        LEFT JOIN fargny_board_signups bs ON bs.event_id = be.id
        GROUP BY be.id
        ORDER BY be.start_date
    ")->fetchAll();

    json_success([
        'bookings'     => $visible,
        'board_events' => array_map(function($e) {
            return [
                'id'           => (int)$e['id'],
                'name'         => $e['name'],
                'start_date'   => $e['start_date'],
                'end_date'     => $e['end_date'],
                'description'  => $e['description'],
                'signup_count' => (int)$e['signup_count'],
            ];
        }, $events),
        'weeks' => generate_weeks($year),
    ]);
}
