<?php
/**
 * Run inside WordPress: wp eval-file tests/public-calendar-admin.php
 * Shown on public calendar admin view vs /wp-json/brb/v1/availability.
 * Fake data only; no real guest records, no hold 22, no outbound mail.
 */
if (!defined('ABSPATH')) {
    fwrite(STDERR, "Load this with wp eval-file\n");
    exit(1);
}

$GLOBALS['brb_fail'] = 0;
$GLOBALS['brb_ok'] = 0;
if (!function_exists('brb_t')) {
    function brb_t($cond, $msg) {
        if ($cond) {
            $GLOBALS['brb_ok']++;
            echo "ok  $msg\n";
        } else {
            $GLOBALS['brb_fail']++;
            echo "FAIL $msg\n";
        }
    }
}

function brb_pubcal_insert_booking($day, $name, $email, $status, $source = 'online') {
    global $wpdb;
    $ok = $wpdb->insert(brb_table(), [
        'token' => wp_generate_password(32, false),
        'mode' => 'day',
        'start_dt' => $day . ' 10:00:00',
        'end_dt' => $day . ' 23:30:00',
        'guests' => 8,
        'name' => $name,
        'email' => $email,
        'phone' => '555-0199',
        'notes' => '',
        'subtotal' => 1200,
        'cleaning' => 0,
        'tax' => 0,
        'total' => 1200,
        'amount_due' => 1200,
        'deposit_due' => 600,
        'amount_paid' => in_array($status, ['deposit_paid', 'paid', 'confirmed'], true) ? 600 : 0,
        'status' => $status,
        'source' => $source,
        'price_set' => 1,
        'created' => current_time('mysql', true),
    ]);
    return $ok ? (int) $wpdb->insert_id : 0;
}

function brb_pubcal_insert_hold($day, $name, $type, $notes = '', $migrated_to = 0) {
    global $wpdb;
    $row = [
        'name' => $name,
        'hold_type' => $type,
        'start_dt' => $day . ' 00:00:00',
        'end_dt' => $day . ' 23:59:00',
        'notes' => $notes,
        'created' => current_time('mysql', true),
    ];
    $ok = $wpdb->insert(brb_hold_table(), $row);
    $id = $ok ? (int) $wpdb->insert_id : 0;
    if ($id && $migrated_to) {
        $wpdb->update(brb_hold_table(), ['migrated_to' => (int) $migrated_to], ['id' => $id]);
    }
    return $id;
}

function brb_pubcal_render($args = []) {
    $_GET = array_merge(['page' => 'brb', 'entries' => 'public'], $args);
    $_REQUEST = $_GET;
    ob_start();
    brb_admin_list();
    $html = ob_get_clean();
    $_GET = [];
    $_REQUEST = [];
    $_POST = [];
    return $html;
}

function brb_pubcal_availability($month) {
    $req = new WP_REST_Request('GET', '/brb/v1/availability');
    $req->set_param('month', $month);
    $res = brb_rest_availability($req);
    return $res->get_data();
}

function brb_pubcal_fingerprint() {
    global $wpdb;
    $bookings = $wpdb->get_results('SELECT id, status, start_dt, end_dt, total, amount_paid, name, email FROM ' . brb_table() . ' ORDER BY id ASC', ARRAY_A);
    $holds = $wpdb->get_results('SELECT id, name, hold_type, start_dt, end_dt, notes, migrated_to FROM ' . brb_hold_table() . ' ORDER BY id ASC', ARRAY_A);
    return [
        'bookings' => count((array) $bookings),
        'holds' => count((array) $holds),
        'booking_sig' => wp_json_encode($bookings),
        'hold_sig' => wp_json_encode($holds),
        'blackouts' => (string) brb_opt('blackouts'),
    ];
}


function brb_pubcal_set_mode($mode) {
    $o = brb_opt();
    $o['pricing_mode'] = $mode;
    update_option('brb_settings', $o);
}

function brb_pubcal_avail_canon($data) {
    if (!is_array($data)) {
        return '';
    }
    unset($data['cutoff']);
    return wp_json_encode($data);
}

/**
 * Frozen copy of brb_rest_availability from main 0c947ea1c7f6c65c0411fc090525f7abbca421b7
 * (#105). Used only to prove the helper-backed API stays byte-identical.
 */
function brb_pubcal_availability_0c947ea($req) {
    global $wpdb;
    $m = (is_string($req['month'] ?? null) && preg_match('/^\d{4}-\d{2}$/', $req['month'])) ? $req['month'] : wp_date('Y-m', null, brb_tz());
    $tz = brb_tz();
    $first = new DateTimeImmutable($m . '-01 00:00:00', $tz);
    $next = $first->modify('+1 month');
    list($block, $args) = brb_blocking_sql();
    $sql = 'SELECT start_dt,end_dt FROM ' . brb_table() . " WHERE start_dt < %s AND end_dt > %s AND $block";
    $params = array_merge([$next->format('Y-m-d H:i:s'), $first->format('Y-m-d H:i:s')], $args);
    $rows = $wpdb->get_results($wpdb->prepare($sql, $params));
    $walk_mode = brb_walkthrough_mode();
    $tentative_rows = [];
    if ($walk_mode) {
        $range = [$next->format('Y-m-d H:i:s'), $first->format('Y-m-d H:i:s')];
        $tentative_rows = (array) $wpdb->get_results($wpdb->prepare('SELECT start_dt,end_dt FROM ' . brb_table() . " WHERE start_dt < %s AND end_dt > %s AND status IN ('review','pending')", $range[0], $range[1]));
        $firm = "'" . implode("','", array_diff(brb_blocking_statuses(), ['review', 'pending'])) . "'";
        $rows = $wpdb->get_results($wpdb->prepare('SELECT start_dt,end_dt FROM ' . brb_table() . " WHERE start_dt < %s AND end_dt > %s AND status IN ($firm)", $range[0], $range[1]));
    }
    $hold_rows = $wpdb->get_results($wpdb->prepare(
        'SELECT start_dt, end_dt, hold_type FROM ' . brb_hold_table() . ' WHERE start_dt < %s AND end_dt > %s' . brb_hold_live_sql(),
        $next->format('Y-m-d H:i:s'),
        $first->format('Y-m-d H:i:s')
    ));
    $o = brb_opt();
    $bo = brb_blackouts();
    $today = brb_now()->setTime(0, 0);
    $days = [];
    for ($d = $first; $d < $next; $d = $d->modify('+1 day')) {
        $k = $d->format('Y-m-d');
        $busy = [];
        $open = $d->setTime((int) $o['open_hour'], 0);
        $close = $d->setTime((int) $o['close_hour'], 0);
        $full = false;
        $blocked_hold = false;
        $booked_span = false;
        $mark = function ($r) use ($d, $tz, $open, $close, &$busy, &$full, &$booked_span, &$blocked_hold) {
            $s = new DateTimeImmutable($r->start_dt, $tz);
            $e = new DateTimeImmutable($r->end_dt, $tz);
            $dayEnd = $d->modify('+1 day');
            if (!($s < $dayEnd && $e > $d)) return;
            if (($r->hold_type ?? '') === 'blocked') {
                $blocked_hold = true;
                return;
            }
            $booked_span = true;
            if ($s <= $open && $e >= $close) $full = true;
            $busy[] = [
                max(0, (int) floor(($s->getTimestamp() - $d->getTimestamp()) / 3600)),
                min(24, (int) ceil(($e->getTimestamp() - $d->getTimestamp()) / 3600)),
            ];
        };
        foreach ($rows as $r) $mark($r);
        foreach ((array) $hold_rows as $r) $mark($r);
        $tentative = false;
        foreach ($tentative_rows as $r) {
            $ts = new DateTimeImmutable($r->start_dt, $tz);
            $te = new DateTimeImmutable($r->end_dt, $tz);
            if ($ts < $d->modify('+1 day') && $te > $d) $tentative = true;
        }
        $slot = brb_slot_info($d);
        if ($d < $today) $st = 'past';
        elseif (in_array($k, $bo, true) || $blocked_hold) $st = 'blocked';
        elseif ($full || $booked_span) $st = 'booked';
        elseif ($tentative) $st = 'tentative';
        elseif (!$slot['any']) $st = 'soon';
        else $st = 'free';
        $full_price = brb_rate_for_date($k, 'full');
        $days[$k] = [
            'status' => $st,
            'busy' => $busy,
            'day_ok' => (bool) $slot['day_ok'],
            'first_hour' => $slot['first_hour'],
        ];
        if (!$walk_mode) {
            $days[$k]['price'] = $full_price === null ? '' : brb_whole_money($full_price);
        }
    }
    $response = new WP_REST_Response([
        'month' => $m,
        'cutoff' => brb_notice_cutoff()->format('c'),
        'notice_hours' => brb_notice_hours(),
        'open' => (int) $o['open_hour'],
        'close' => (int) $o['close_hour'],
        'min_hours' => (int) $o['min_hours'],
        'mode' => $o['mode'],
        'timezone' => 'America/Chicago',
        'pricing' => $walk_mode ? 'walkthrough' : 'calendar',
        'days' => $days,
    ]);
    $response->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    return $response;
}

global $wpdb;
$snapshot = get_option('brb_settings');
$created_booking_ids = [];
$created_hold_ids = [];
$admin = get_user_by('login', 'admin');
if (!$admin) {
    $admin_id = wp_insert_user([
        'user_login' => 'admin',
        'user_pass' => wp_generate_password(24, true, true),
        'user_email' => 'admin@example.com',
        'role' => 'administrator',
    ]);
    $admin = is_wp_error($admin_id) ? null : get_user_by('id', $admin_id);
}
if ($admin) {
    wp_set_current_user($admin->ID);
}

try {
    brb_t((bool) $admin && current_user_can('manage_options'), 'an administrator is available for the public calendar view');
    brb_t(defined('BRB_VER') && BRB_VER !== '', 'BRB_VER is defined');
    if (get_option('brb_version') !== '2.5.109') {
        brb_maybe_upgrade();
    }
    brb_t(get_option('brb_version') === BRB_VER, 'plugin storage version matches BRB_VER');
    brb_install_hold_table();

    $today = brb_now()->setTime(0, 0);
    $booked_day = $today->modify('+20 days')->format('Y-m-d');
    $hold_day = $today->modify('+21 days')->format('Y-m-d');
    $reserved_day = $today->modify('+22 days')->format('Y-m-d');
    $block_day = $today->modify('+23 days')->format('Y-m-d');
    $blackout_day = $today->modify('+24 days')->format('Y-m-d');
    $review_day = $today->modify('+25 days')->format('Y-m-d');
    $declined_day = $today->modify('+26 days')->format('Y-m-d');
    $cancelled_day = $today->modify('+27 days')->format('Y-m-d');
    $expired_day = $today->modify('+28 days')->format('Y-m-d');
    $past_booked = $today->modify('-4 days')->format('Y-m-d');
    $past_hold = $today->modify('-5 days')->format('Y-m-d');
    $past_block = $today->modify('-6 days')->format('Y-m-d');
    $migrated_day = $today->modify('+29 days')->format('Y-m-d');

    $paid_id = brb_pubcal_insert_booking($booked_day, 'Pubcal Booked Guest', 'qa+pubcal-booked@example.com', 'deposit_paid', 'phone');
    $review_id = brb_pubcal_insert_booking($review_day, 'Pubcal Review Guest', 'qa+pubcal-review@example.com', 'review');
    $declined_id = brb_pubcal_insert_booking($declined_day, 'Pubcal Declined Guest', 'qa+pubcal-declined@example.com', 'declined');
    $cancelled_id = brb_pubcal_insert_booking($cancelled_day, 'Pubcal Cancelled Guest', 'qa+pubcal-cancelled@example.com', 'cancelled');
    $expired_id = brb_pubcal_insert_booking($expired_day, 'Pubcal Expired Guest', 'qa+pubcal-expired@example.com', 'expired');
    $past_paid_id = brb_pubcal_insert_booking($past_booked, 'Pubcal Past Booked', 'qa+pubcal-past-booked@example.com', 'paid');
    $created_booking_ids = array_filter([$paid_id, $review_id, $declined_id, $cancelled_id, $expired_id, $past_paid_id]);
    brb_t(count($created_booking_ids) === 6 && !in_array(22, $created_booking_ids, true), 'seed bookings were inserted and none used hold 22');

    $hold_id = brb_pubcal_insert_hold($hold_day, 'Pubcal Tentative Hold', 'hold');
    $reserved_id = brb_pubcal_insert_hold($reserved_day, 'Pubcal Reserved Hold', 'reserved');
    $secret = 'Airbnb Secret Pubcal';
    $block_id = brb_pubcal_insert_hold($block_day, $secret, 'blocked', 'do not leak this note');
    $past_hold_id = brb_pubcal_insert_hold($past_hold, 'Pubcal Past Hold', 'hold');
    $past_block_id = brb_pubcal_insert_hold($past_block, 'Pubcal Past Block', 'blocked');
    $migrated_id = brb_pubcal_insert_hold($migrated_day, 'Pubcal Migrated Hold', 'hold', '', 999001);
    $created_hold_ids = array_filter([$hold_id, $reserved_id, $block_id, $past_hold_id, $past_block_id, $migrated_id]);
    brb_t(count($created_hold_ids) === 6, 'seed holds were inserted');

    $opt = brb_opt();
    $opt['blackouts'] = $blackout_day;
    update_option('brb_settings', $opt);
    brb_t(in_array($blackout_day, brb_blackouts(), true), 'seed blackout was saved');

    brb_pubcal_set_mode('calendar');
    brb_t(!brb_walkthrough_mode(), 'calendar mode is on for the baseline public-calendar checks');

    $before = brb_pubcal_fingerprint();

    $default = brb_pubcal_render();
    brb_t(strpos($default, 'Shown on public calendar') !== false, 'the view button is labeled Shown on public calendar');
    brb_t(strpos($default, 'entries=public') !== false || strpos($default, 'entries%3Dpublic') !== false, 'the public view keeps entries=public in its links');
    brb_t(strpos($default, 'Include past dates') !== false, 'the default view offers Include past dates');
    brb_t(strpos($default, 'When') !== false && strpos($default, 'Type') !== false && strpos($default, 'Guest or label') !== false && strpos($default, 'Status') !== false, 'the view shows When, Type, Guest or label, and Status');
    brb_t(strpos($default, 'Pubcal Booked Guest') !== false && strpos($default, '>Booked<') !== false, 'a deposit-paid booking appears as type Booked with the guest name');
    brb_t(strpos($default, 'Deposit paid') !== false, 'the booked row shows the booking status');
    brb_t(strpos($default, 'Pubcal Tentative Hold') !== false && strpos($default, '>Hold<') !== false, 'a tentative calendar hold appears as type Hold with its label');
    brb_t(strpos($default, 'Hold, unpaid') !== false, 'an unpaid hold shows the Hold, unpaid status');
    brb_t(strpos($default, 'Pubcal Reserved Hold') !== false && strpos($default, 'Reserved, paid elsewhere/cash') !== false, 'a reserved hold appears as Hold with its reserved status');
    brb_t(strpos($default, '>Blocked<') !== false, 'a staff block appears as type Blocked');
    brb_t(strpos($default, $secret) === false && strpos($default, 'do not leak this note') === false, 'a blocked hold does not show its name or notes');
    brb_t(strpos($default, 'Pubcal Review Guest') === false, 'calendar mode: a pending-review request is excluded from the public calendar view');
    brb_t(strpos($default, 'Pubcal Declined Guest') === false, 'a declined booking is excluded');
    brb_t(strpos($default, 'Pubcal Cancelled Guest') === false, 'a cancelled booking is excluded');
    brb_t(strpos($default, 'Pubcal Expired Guest') === false, 'an expired booking is excluded');
    brb_t(strpos($default, 'Pubcal Migrated Hold') === false, 'a hold already copied into a booking record is excluded');
    brb_t(strpos($default, 'Pubcal Past Booked') === false && strpos($default, 'Pubcal Past Hold') === false, 'past entries are omitted from the default view');
    brb_t(strpos($default, 'booking=' . $paid_id) !== false || strpos($default, 'booking%3D' . $paid_id) !== false, 'a booked row links to the booking record');
    brb_t(strpos($default, 'hold=' . $hold_id) !== false || strpos($default, 'hold%3D' . $hold_id) !== false, 'a hold row links to the hold editor');
    brb_t(strpos($default, 'blackout=' . $blackout_day) !== false || strpos($default, 'blackout%3D' . $blackout_day) !== false, 'a blackout row links to the date editor');
    brb_t(strpos($default, 'script>alert') === false, 'the view output does not include raw script tags');

    // Upcoming first: booked_day comes before later holds in the HTML.
    $pos_booked = strpos($default, 'Pubcal Booked Guest');
    $pos_hold = strpos($default, 'Pubcal Tentative Hold');
    $pos_block = strpos($default, 'brb-pubcal-blocked');
    brb_t($pos_booked !== false && $pos_hold !== false && $pos_booked < $pos_hold, 'upcoming entries are sorted soonest first');

    $all_view = brb_pubcal_render([]); // already public
    // Also confirm the button appears on the All bookings screen.
    $_GET = ['page' => 'brb'];
    $_REQUEST = $_GET;
    ob_start();
    brb_admin_list();
    $all_html = ob_get_clean();
    $_GET = [];
    $_REQUEST = [];
    brb_t(strpos($all_html, 'Shown on public calendar') !== false, 'the All bookings screen includes the Shown on public calendar button');
    brb_t(strpos($all_html, 'Pubcal Review Guest') !== false, 'the All bookings screen still lists a pending-review request');

    $past = brb_pubcal_render(['past' => '1']);
    brb_t(strpos($past, 'Hide past dates') !== false, 'including past dates offers Hide past dates');
    brb_t(strpos($past, 'Pubcal Past Booked') !== false && strpos($past, 'Pubcal Past Hold') !== false, 'include-past shows past booked and hold entries');
    brb_t(strpos($past, 'Pubcal Booked Guest') !== false, 'include-past still shows upcoming entries');
    $pos_up = strpos($past, 'Pubcal Booked Guest');
    $pos_past = strpos($past, 'Pubcal Past Booked');
    brb_t($pos_up !== false && $pos_past !== false && $pos_up < $pos_past, 'when past dates are included, upcoming rows still come first');

    $search = brb_pubcal_render(['q' => 'Tentative Hold']);
    brb_t(strpos($search, 'Pubcal Tentative Hold') !== false && strpos($search, 'Pubcal Booked Guest') === false, 'search matches a hold label and hides unrelated rows');

    $secret_search = brb_pubcal_render(['q' => $secret]);
    $secret_tbody = '';
    if (preg_match('/<tbody>(.*)<\/tbody>/s', $secret_search, $m)) $secret_tbody = $m[1];
    brb_t(
        strpos($secret_tbody, $secret) === false
        && strpos($secret_tbody, 'brb-pubcal-row') === false
        && strpos($secret_tbody, 'brb-pubcal-past') === false
        && strpos($secret_search, 'No booked or blocked dates') !== false,
        'search does not match a hidden blocked-hold name'
    );

    $type_search = brb_pubcal_render(['q' => 'Blocked']);
    brb_t(strpos($type_search, 'brb-pubcal-blocked') !== false && strpos($type_search, 'Pubcal Booked Guest') === false && strpos($type_search, $secret) === false, 'searching Blocked finds staff blocks without revealing hidden names');

    // Compare the new view's dates to the availability API.
    $months = array_unique([
        substr($booked_day, 0, 7),
        substr($hold_day, 0, 7),
        substr($blackout_day, 0, 7),
        substr($review_day, 0, 7),
        substr($declined_day, 0, 7),
        substr($cancelled_day, 0, 7),
        substr($expired_day, 0, 7),
        substr($migrated_day, 0, 7),
        substr($past_booked, 0, 7),
        $today->format('Y-m'),
    ]);
    $api_busy = [];
    $helper_matches = true;
    foreach ($months as $month) {
        $data = brb_pubcal_availability($month);
        brb_t(isset($data['days']) && is_array($data['days']), "availability returns days for $month");
        $first = new DateTimeImmutable($month . '-01 00:00:00', brb_tz());
        $next = $first->modify('+1 month');
        $occ = brb_public_calendar_occupancy($first, $next);
        foreach ((array) ($data['days'] ?? []) as $ymd => $day) {
            $d = new DateTimeImmutable($ymd . ' 00:00:00', brb_tz());
            $state = brb_public_calendar_day_state($d, $occ, $today);
            if (($state['status'] ?? '') !== ($day['status'] ?? '')) {
                $helper_matches = false;
            }
            if (in_array($day['status'] ?? '', ['booked', 'blocked'], true)) {
                $api_busy[$ymd] = $day['status'];
            }
        }
    }
    brb_t($helper_matches, 'the shared day-state helper matches every availability status in the seeded months');

    $entries = brb_public_calendar_entries(false);
    $view_dates = [];
    $has_booked = $has_hold = $has_blocked = false;
    foreach ($entries as $item) {
        if ($item['type'] === 'booked') $has_booked = true;
        if ($item['type'] === 'hold') $has_hold = true;
        if ($item['type'] === 'blocked') $has_blocked = true;
        foreach (brb_public_calendar_cover_dates($item['start_dt'], $item['end_dt']) as $ymd) {
            if ($ymd >= $today->format('Y-m-d')) {
                $view_dates[$ymd] = $item['type'];
            }
        }
    }
    brb_t($has_booked && $has_hold && $has_blocked, 'the entry helper returns booked, hold, and blocked types');

    $view_covers_api = true;
    $missing = [];
    foreach ($api_busy as $ymd => $st) {
        if (empty($view_dates[$ymd])) {
            $view_covers_api = false;
            $missing[] = $ymd . ':' . $st;
        }
    }
    brb_t($view_covers_api, 'every booked or blocked availability day has a matching view entry' . ($missing ? ' (missing ' . implode(', ', $missing) . ')' : ''));

    $api_covers_view = true;
    $extra = [];
    foreach ($view_dates as $ymd => $type) {
        if (!isset($api_busy[$ymd])) {
            $api_covers_view = false;
            $extra[] = $ymd . ':' . $type;
        }
    }
    brb_t($api_covers_view, 'every upcoming view date is booked or blocked on the availability calendar' . ($extra ? ' (extra ' . implode(', ', $extra) . ')' : ''));

    // Excluded statuses must not make the day booked/blocked unless something else occupies it.
    foreach ([$review_day, $declined_day, $cancelled_day, $expired_day, $migrated_day] as $ymd) {
        brb_t(!isset($api_busy[$ymd]), "$ymd (excluded status or migrated hold) is not booked or blocked on the public calendar");
        brb_t(!isset($view_dates[$ymd]), "$ymd does not appear in the public calendar view");
    }
    brb_t(isset($api_busy[$booked_day]) && $api_busy[$booked_day] === 'booked', 'the booked booking day is booked on the availability calendar');
    brb_t(isset($api_busy[$hold_day]) && $api_busy[$hold_day] === 'booked', 'the tentative hold day is booked on the availability calendar (same as the public calendar)');
    brb_t(isset($api_busy[$reserved_day]) && $api_busy[$reserved_day] === 'booked', 'the reserved hold day is booked on the availability calendar');
    brb_t(isset($api_busy[$block_day]) && $api_busy[$block_day] === 'blocked', 'the staff block day is blocked on the availability calendar');
    brb_t(isset($api_busy[$blackout_day]) && $api_busy[$blackout_day] === 'blocked', 'the blackout day is blocked on the availability calendar');

    $after = brb_pubcal_fingerprint();
    brb_t($before === $after, 'rendering the view and calling availability does not write bookings, holds, or blackouts');

    // Byte-identical availability vs frozen 0c947ea implementation, calendar mode.
    $cal_ident = true;
    $cal_bad = [];
    foreach ($months as $month) {
        $req = new WP_REST_Request('GET', '/brb/v1/availability');
        $req->set_param('month', $month);
        $ours = brb_rest_availability($req)->get_data();
        $base = brb_pubcal_availability_0c947ea($req)->get_data();
        brb_t(($ours['pricing'] ?? '') === 'calendar', "calendar mode availability pricing is calendar for $month");
        $has_price = true;
        foreach ((array) ($ours['days'] ?? []) as $day) {
            if (!array_key_exists('price', $day)) $has_price = false;
        }
        brb_t($has_price, "calendar mode days include the price field for $month");
        if (brb_pubcal_avail_canon($ours) !== brb_pubcal_avail_canon($base)) {
            $cal_ident = false;
            $cal_bad[] = $month;
        }
    }
    brb_t($cal_ident, 'calendar mode availability JSON is byte-identical to 0c947ea (cutoff stripped)' . ($cal_bad ? ' (diff ' . implode(', ', $cal_bad) . ')' : ''));

    // Walk-through mode: review and pending requests are tentative holds.
    $pending_day = $today->modify('+31 days')->format('Y-m-d');
    $pending_id = brb_pubcal_insert_booking($pending_day, 'Pubcal Pending Guest', 'qa+pubcal-pending@example.com', 'pending');
    if ($pending_id > 0) {
        $created_booking_ids[] = $pending_id;
    }
    brb_t($pending_id > 0 && $pending_id !== 22, 'a pending-status seed booking was inserted');
    $months[] = substr($pending_day, 0, 7);
    $months = array_unique($months);

    brb_pubcal_set_mode('walkthrough');
    brb_t(brb_walkthrough_mode(), 'walk-through mode is on');

    $walk_html = brb_pubcal_render();
    brb_t(strpos($walk_html, 'Pubcal Review Guest') !== false && strpos($walk_html, 'Tentative hold') !== false, 'walk mode: a review request appears as Tentative hold');
    brb_t(strpos($walk_html, 'Pubcal Pending Guest') !== false, 'walk mode: a pending request appears in the public calendar view');
    brb_t(strpos($walk_html, 'Pubcal Declined Guest') === false && strpos($walk_html, 'Pubcal Cancelled Guest') === false && strpos($walk_html, 'Pubcal Expired Guest') === false, 'walk mode: declined, cancelled, and expired bookings stay excluded');
    brb_t(strpos($walk_html, 'Pubcal Booked Guest') !== false && strpos($walk_html, 'Pubcal Tentative Hold') !== false, 'walk mode: booked events and calendar holds still appear');
    brb_t(strpos($walk_html, $secret) === false, 'walk mode still hides blocked-hold names');

    $walk_entries = brb_public_calendar_entries(false);
    $walk_dates = [];
    $has_tent = false;
    foreach ($walk_entries as $item) {
        if (($item['type'] ?? '') === 'tentative') $has_tent = true;
        foreach (brb_public_calendar_cover_dates($item['start_dt'], $item['end_dt']) as $ymd) {
            if ($ymd >= $today->format('Y-m-d')) $walk_dates[$ymd] = $item['type'];
        }
    }
    brb_t($has_tent, 'walk mode entries include type tentative');
    brb_t(($walk_dates[$review_day] ?? '') === 'tentative', 'walk mode: the review day is a tentative view entry');
    brb_t(($walk_dates[$pending_day] ?? '') === 'tentative', 'walk mode: the pending day is a tentative view entry');
    brb_t(!isset($walk_dates[$declined_day]) && !isset($walk_dates[$cancelled_day]) && !isset($walk_dates[$expired_day]) && !isset($walk_dates[$migrated_day]), 'walk mode: declined, cancelled, expired, and migrated days stay out of the view');

    $walk_ident = true;
    $walk_bad = [];
    foreach ($months as $month) {
        $req = new WP_REST_Request('GET', '/brb/v1/availability');
        $req->set_param('month', $month);
        $ours = brb_rest_availability($req)->get_data();
        $base = brb_pubcal_availability_0c947ea($req)->get_data();
        brb_t(($ours['pricing'] ?? '') === 'walkthrough', "walk mode availability pricing is walkthrough for $month");
        $no_price = true;
        foreach ((array) ($ours['days'] ?? []) as $day) {
            if (array_key_exists('price', $day)) $no_price = false;
        }
        brb_t($no_price, "walk mode days omit the price field for $month");
        if (brb_pubcal_avail_canon($ours) !== brb_pubcal_avail_canon($base)) {
            $walk_ident = false;
            $walk_bad[] = $month;
        }
        $st_rev = $ours['days'][$review_day]['status'] ?? '';
        $st_pen = $ours['days'][$pending_day]['status'] ?? '';
        if (substr($review_day, 0, 7) === $month) {
            brb_t($st_rev === 'tentative', "walk mode: review day $review_day is tentative on the availability calendar");
        }
        if (substr($pending_day, 0, 7) === $month) {
            brb_t($st_pen === 'tentative', "walk mode: pending day $pending_day is tentative on the availability calendar");
        }
    }
    brb_t($walk_ident, 'walk mode availability JSON is byte-identical to 0c947ea (cutoff stripped, pricing=walkthrough, no price field)' . ($walk_bad ? ' (diff ' . implode(', ', $walk_bad) . ')' : ''));
} finally {
    if ($created_hold_ids) {
        $in = implode(',', array_map('intval', $created_hold_ids));
        $wpdb->query('DELETE FROM ' . brb_hold_table() . " WHERE id IN ($in)");
    }
    if ($created_booking_ids) {
        $in = implode(',', array_map('intval', $created_booking_ids));
        $wpdb->query('DELETE FROM ' . brb_pay_table() . " WHERE booking_id IN ($in)");
        $wpdb->query('DELETE FROM ' . brb_table() . " WHERE id IN ($in)");
    }
    $wpdb->query("DELETE FROM " . brb_pay_table() . " WHERE booking_id IN (SELECT id FROM " . brb_table() . " WHERE email LIKE 'qa+pubcal-%@example.com')");
    $wpdb->query("DELETE FROM " . brb_table() . " WHERE email LIKE 'qa+pubcal-%@example.com'");
    $wpdb->query("DELETE FROM " . brb_hold_table() . " WHERE name IN ('Pubcal Tentative Hold','Pubcal Reserved Hold','Airbnb Secret Pubcal','Pubcal Past Hold','Pubcal Past Block','Pubcal Migrated Hold')");
    if ($snapshot !== false && $snapshot !== null) {
        update_option('brb_settings', $snapshot);
    } else {
        delete_option('brb_settings');
    }
}

echo "\n{$GLOBALS['brb_ok']} passed, {$GLOBALS['brb_fail']} failed\n";
exit($GLOBALS['brb_fail'] ? 1 : 0);
