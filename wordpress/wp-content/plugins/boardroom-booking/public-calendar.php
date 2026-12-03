<?php
/**
 * Shared public-calendar occupancy for /wp-json/brb/v1/availability
 * and the Bookings "Shown on public calendar" admin view (2.5.107).
 *
 * Occupancy matches /wp-json/brb/v1/availability: blocking bookings, live
 * (unmigrated) calendar holds, and blackouts. In walk-through mode, open
 * requests (review / pending) are tentative holds and show as "tentative".
 */
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bookings, live holds, and blackouts that occupy the public calendar in
 * the half-open range [$start, $end).
 *
 * @return array{bookings: array, holds: array, tentative: array, blackouts: string[], walk_mode: bool}
 */
function brb_public_calendar_occupancy(DateTimeImmutable $start, DateTimeImmutable $end) {
    global $wpdb;
    $start_sql = $start->format('Y-m-d H:i:s');
    $end_sql = $end->format('Y-m-d H:i:s');
    // Same queries and order as brb_rest_availability on 0c947ea (#105): no ORDER BY,
    // so busy-hour arrays stay identical (bookings then holds, insertion order).
    list($block, $args) = brb_blocking_sql();
    $sql = 'SELECT * FROM ' . brb_table() . " WHERE start_dt < %s AND end_dt > %s AND $block";
    $params = array_merge([$end_sql, $start_sql], $args);
    $bookings = $wpdb->get_results($wpdb->prepare($sql, $params));
    $walk_mode = function_exists('brb_walkthrough_mode') && brb_walkthrough_mode();
    $tentative = [];
    if ($walk_mode) {
        $tentative = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . brb_table() . " WHERE start_dt < %s AND end_dt > %s AND status IN ('review','pending')",
            $end_sql,
            $start_sql
        ));
        $firm = "'" . implode("','", array_diff(brb_blocking_statuses(), ['review', 'pending'])) . "'";
        $bookings = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . brb_table() . " WHERE start_dt < %s AND end_dt > %s AND status IN ($firm)",
            $end_sql,
            $start_sql
        ));
    }
    $holds = $wpdb->get_results($wpdb->prepare(
        'SELECT * FROM ' . brb_hold_table() . ' WHERE start_dt < %s AND end_dt > %s' . brb_hold_live_sql(),
        $end_sql,
        $start_sql
    ));
    $blackouts = [];
    $tz = $start->getTimezone();
    foreach (brb_blackouts() as $ymd) {
        $day = new DateTimeImmutable($ymd . ' 00:00:00', $tz);
        $next = $day->modify('+1 day');
        if ($day < $end && $next > $start) {
            $blackouts[] = $ymd;
        }
    }
    return [
        'bookings' => (array) $bookings,
        'holds' => (array) $holds,
        'tentative' => (array) $tentative,
        'blackouts' => $blackouts,
        'walk_mode' => $walk_mode,
    ];
}

/**
 * Classify one calendar day with the same rules as brb_rest_availability.
 *
 * @param array{bookings?: array, holds?: array, blackouts?: string[]} $occupancy
 * @return array{status: string, busy: array, full: bool, booked_span: bool, blocked_hold: bool}
 */
function brb_public_calendar_day_state(DateTimeImmutable $day, array $occupancy, DateTimeImmutable $today = null) {
    $tz = $day->getTimezone();
    if (!$today) {
        $today = brb_now()->setTime(0, 0);
    }
    $o = brb_opt();
    $k = $day->format('Y-m-d');
    $busy = [];
    $open = $day->setTime((int) $o['open_hour'], 0);
    $close = $day->setTime((int) $o['close_hour'], 0);
    $full = false;
    $blocked_hold = false;
    $booked_span = false;
    $day_end = $day->modify('+1 day');
    $mark = function ($r) use ($day, $tz, $open, $close, $day_end, &$busy, &$full, &$booked_span, &$blocked_hold) {
        $s = new DateTimeImmutable($r->start_dt, $tz);
        $e = new DateTimeImmutable($r->end_dt, $tz);
        if (!($s < $day_end && $e > $day)) {
            return;
        }
        if (($r->hold_type ?? '') === 'blocked') {
            $blocked_hold = true;
            return;
        }
        $booked_span = true;
        if ($s <= $open && $e >= $close) {
            $full = true;
        }
        $busy[] = [
            max(0, (int) floor(($s->getTimestamp() - $day->getTimestamp()) / 3600)),
            min(24, (int) ceil(($e->getTimestamp() - $day->getTimestamp()) / 3600)),
        ];
    };
    foreach ((array) ($occupancy['bookings'] ?? []) as $r) {
        $mark($r);
    }
    foreach ((array) ($occupancy['holds'] ?? []) as $r) {
        $mark($r);
    }
    $tentative = false;
    foreach ((array) ($occupancy['tentative'] ?? []) as $r) {
        $ts = new DateTimeImmutable($r->start_dt, $tz);
        $te = new DateTimeImmutable($r->end_dt, $tz);
        if ($ts < $day_end && $te > $day) {
            $tentative = true;
        }
    }
    $slot = brb_slot_info($day);
    if ($day < $today) {
        $st = 'past';
    } elseif (in_array($k, brb_blackouts(), true) || $blocked_hold) {
        $st = 'blocked';
    } elseif ($full || $booked_span) {
        $st = 'booked';
    } elseif ($tentative) {
        $st = 'tentative';
    } elseif (!$slot['any']) {
        $st = 'soon';
    } else {
        $st = 'free';
    }
    return [
        'status' => $st,
        'busy' => $busy,
        'full' => $full,
        'booked_span' => $booked_span,
        'blocked_hold' => $blocked_hold,
    ];
}

function brb_public_calendar_type_label($type) {
    $map = [
        'booked' => 'Booked',
        'hold' => 'Hold',
        'tentative' => 'Tentative hold',
        'blocked' => 'Blocked',
    ];
    return $map[$type] ?? 'Blocked';
}

/**
 * Dates a booking or hold window covers, matching brb_admin_list_cover_dates().
 *
 * @return string[] Y-m-d
 */
function brb_public_calendar_cover_dates($start_dt, $end_dt) {
    $covered = [];
    $tz = brb_tz();
    $s = (new DateTimeImmutable($start_dt, $tz))->setTime(0, 0);
    $e = new DateTimeImmutable($end_dt, $tz);
    for ($d = $s; $d < $e; $d = $d->modify('+1 day')) {
        $covered[] = $d->format('Y-m-d');
    }
    if ($e->format('H:i') !== '00:00') {
        $ymd = $e->format('Y-m-d');
        if (!in_array($ymd, $covered, true)) {
            $covered[] = $ymd;
        }
    }
    return $covered;
}

function brb_public_calendar_booking_item($b) {
    return [
        'kind' => 'booking',
        'type' => 'booked',
        'id' => (int) $b->id,
        'start_dt' => (string) $b->start_dt,
        'end_dt' => (string) $b->end_dt,
        'name' => (string) $b->name,
        'status' => (string) $b->status,
        'status_label' => brb_status_label($b->status),
        'href' => admin_url('admin.php?page=brb&booking=' . (int) $b->id),
        'when' => brb_when($b),
        'sort' => 'booking-' . (int) $b->id,
    ];
}

function brb_public_calendar_tentative_item($b) {
    $item = brb_public_calendar_booking_item($b);
    $item['type'] = 'tentative';
    $item['status_label'] = 'Tentative hold';
    $item['sort'] = 'tentative-' . (int) $b->id;
    return $item;
}

function brb_public_calendar_hold_item($h) {
    $raw = isset(brb_hold_types()[$h->hold_type]) ? $h->hold_type : 'blocked';
    $blocked = $raw === 'blocked';
    $s = new DateTimeImmutable($h->start_dt, brb_tz());
    return [
        'kind' => 'hold',
        'type' => $blocked ? 'blocked' : 'hold',
        'id' => (int) $h->id,
        'start_dt' => (string) $h->start_dt,
        'end_dt' => (string) $h->end_dt,
        'name' => $blocked ? 'Blocked' : (string) $h->name,
        'hide_name' => $blocked,
        'status' => $blocked ? 'Blocked' : (string) (brb_hold_types()[$raw] ?? 'Hold, unpaid'),
        'status_label' => $blocked ? 'Blocked' : (string) (brb_hold_types()[$raw] ?? 'Hold, unpaid'),
        'href' => brb_cal_url(['m' => $s->format('Y-m'), 'hold' => (int) $h->id, 'date' => $s->format('Y-m-d')]) . '#brb-hold-form',
        'when' => brb_admin_list_calendar_when($h->start_dt, $h->end_dt),
        'sort' => 'hold-' . (int) $h->id,
    ];
}

function brb_public_calendar_blackout_item($ymd) {
    $tz = brb_tz();
    $start = $ymd . ' 00:00:00';
    $end = $ymd . ' 23:59:00';
    return [
        'kind' => 'blackout',
        'type' => 'blocked',
        'id' => 0,
        'start_dt' => $start,
        'end_dt' => $end,
        'name' => 'Blocked',
        'hide_name' => true,
        'status' => 'Blocked',
        'status_label' => 'Blocked',
        'href' => brb_cal_url(['m' => substr($ymd, 0, 7), 'blackout' => $ymd, 'date' => $ymd]) . '#brb-hold-form',
        'when' => brb_admin_list_calendar_when($start, $end),
        'sort' => 'blackout-' . $ymd,
    ];
}

/**
 * Entries that make a date show as booked or blocked on the public calendar.
 * Upcoming first (soonest at the top). When $include_past is true, past
 * entries follow, most recent first.
 *
 * @return array<int, array<string, mixed>>
 */
function brb_public_calendar_entries($include_past = false) {
    $tz = brb_tz();
    $today = brb_now()->setTime(0, 0);
    $start = $include_past ? new DateTimeImmutable('2000-01-01 00:00:00', $tz) : $today;
    $end = $today->modify('+10 years');
    $occ = brb_public_calendar_occupancy($start, $end);
    $items = [];
    foreach ($occ['bookings'] as $b) {
        $items[] = brb_public_calendar_booking_item($b);
    }
    foreach ($occ['tentative'] as $b) {
        $items[] = brb_public_calendar_tentative_item($b);
    }
    foreach ($occ['holds'] as $h) {
        $items[] = brb_public_calendar_hold_item($h);
    }
    foreach ($occ['blackouts'] as $ymd) {
        $items[] = brb_public_calendar_blackout_item($ymd);
    }
    $upcoming = [];
    $past = [];
    foreach ($items as $item) {
        $ended = new DateTimeImmutable($item['end_dt'], $tz);
        if ($ended <= $today) {
            $past[] = $item;
        } else {
            $upcoming[] = $item;
        }
    }
    usort($upcoming, function ($a, $b) {
        if ($a['start_dt'] === $b['start_dt']) {
            return strcmp((string) $a['sort'], (string) $b['sort']);
        }
        return strcmp((string) $a['start_dt'], (string) $b['start_dt']);
    });
    usort($past, function ($a, $b) {
        if ($a['start_dt'] === $b['start_dt']) {
            return strcmp((string) $a['sort'], (string) $b['sort']);
        }
        return strcmp((string) $b['start_dt'], (string) $a['start_dt']);
    });
    return $include_past ? array_merge($upcoming, $past) : $upcoming;
}

/**
 * Keep an entry if the search query matches its visible label, type, status, or booking ref.
 */
function brb_public_calendar_entry_matches($item, $q) {
    $q = trim((string) $q);
    if ($q === '') {
        return true;
    }
    $hay = [
        (string) ($item['name'] ?? ''),
        brb_public_calendar_type_label($item['type'] ?? ''),
        (string) ($item['status_label'] ?? ''),
        (string) ($item['when'] ?? ''),
    ];
    if (($item['kind'] ?? '') === 'booking' && !empty($item['id'])) {
        $hay[] = brb_ref((object) ['id' => (int) $item['id']]);
        $hay[] = (string) (int) $item['id'];
    }
    $needle = function_exists('mb_strtolower') ? mb_strtolower($q) : strtolower($q);
    foreach ($hay as $part) {
        $haystack = function_exists('mb_strtolower') ? mb_strtolower($part) : strtolower($part);
        if ($haystack !== '' && strpos($haystack, $needle) !== false) {
            return true;
        }
    }
    return false;
}
