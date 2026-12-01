<?php
/**
 * Spam filter 2.5.104. Run with wp eval-file. Fake data only; no real guest records, no outbound mail.
 */
if (!defined('ABSPATH')) {
    fwrite(STDERR, "Load this with wp eval-file\n");
    exit(1);
}

$GLOBALS['brb_fail'] = 0;
$GLOBALS['brb_ok'] = 0;
function brb_t($cond, $msg) {
    if ($cond) {
        $GLOBALS['brb_ok']++;
        echo "ok  $msg\n";
    } else {
        $GLOBALS['brb_fail']++;
        echo "FAIL $msg\n";
    }
}

global $wpdb;
add_filter('pre_wp_mail', function ($short, $atts) {
    $GLOBALS['brb_mails'][] = $atts;
    return true;
}, 10, 2);
$GLOBALS['brb_mails'] = [];
$created_tours = [];
$created_books = [];
$snapshot = get_option('brb_settings');
$log_snapshot = get_option('brb_spam_log');
$hold_snapshot = get_option('brb_spam_hold');

try {
    putenv('BRB_ENV=production');
    $_ENV['BRB_ENV'] = 'production';
    $_SERVER['BRB_ENV'] = 'production';
    if (function_exists('brb_install')) brb_install();

    brb_t(defined('BRB_VER') && BRB_VER === '2.5.104', 'BRB_VER is 2.5.104');
    brb_t(get_option('brb_version') === '2.5.104', 'plugin storage version is 2.5.104');
    brb_t((string) brb_opt('spam_captcha') === '' && (string) brb_opt('spam_captcha_site_key') === '' && (string) brb_opt('spam_captcha_secret') === '', 'CAPTCHA is off by default and ships with no keys');
    brb_t(brb_spam_captcha_provider() === '', 'CAPTCHA provider stays off when keys are empty');

    $token = brb_spam_create_token();
    $issued = brb_spam_token_issued_at($token);
    brb_t(is_int($issued) && abs(time() - $issued) <= 1, 'a fresh token verifies');
    brb_t(brb_spam_token_issued_at('') === null, 'a blank token is a missing timing signal, not a forgery');
    brb_t(brb_spam_token_issued_at('not-a-token') === false, 'a garbage token is rejected');
    $bad = $issued . '.0000000000000000000000000000000000000000000000000000000000000000';
    brb_t(brb_spam_token_issued_at($bad) === false, 'a tampered token is rejected');

    $aged = brb_spam_create_token(time() - 3);
    $cached = brb_spam_create_token(time() - (6 * HOUR_IN_SECONDS));
    $instant = brb_spam_create_token(time());
    $stale = brb_spam_create_token(time() - DAY_IN_SECONDS - 60);
    brb_t(brb_spam_token_ttl() === (int) apply_filters('nonce_life', DAY_IN_SECONDS), 'the timing-token lifetime matches the WordPress nonce life');

    $human = [
        'name' => 'Ann Example',
        'email' => 'ann-example@example.com',
        'message' => 'Hi! We have rented next month and wanted to ask about chairs.',
        'company' => '',
        'brb_ts' => $aged,
    ];
    brb_t(brb_spam_reason($human, 'contact') === '', 'a normal guest message with a 3-second token is allowed');
    $fast_human = $human;
    $fast_human['brb_ts'] = $instant;
    brb_t(brb_spam_reason($fast_human, 'contact') === 'too_fast', 'a same-second token is too fast');
    $fast_err = brb_spam_guard($fast_human, 'contact');
    brb_t(is_wp_error($fast_err) && $fast_err->get_error_code() === 'soon' && $fast_err->get_error_message() === 'Please wait a moment and try the form again.', 'too_fast shows the same retry message as the rate limit');
    $cached_human = $human;
    $cached_human['brb_ts'] = $cached;
    brb_t(brb_spam_reason($cached_human, 'contact') === '', 'a six-hour-old token from a cached page is allowed');
    $missing = $human;
    unset($missing['brb_ts']);
    brb_t(brb_spam_reason($missing, 'contact') === '', 'a missing token does not fail timing (forms rendered before this release, or tests)');
    $old_tok = $human;
    $old_tok['brb_ts'] = $stale;
    brb_t(brb_spam_reason($old_tok, 'contact') === 'expired', 'a token older than the nonce life is expired');
    $expired_err = brb_spam_guard($old_tok, 'contact');
    brb_t(is_wp_error($expired_err) && $expired_err->get_error_code() === 'expired' && $expired_err->get_error_message() === 'Session expired, please try again.', 'an expired token shows the session-expired message');
    $forged = $human;
    $forged['brb_ts'] = $bad;
    brb_t(brb_spam_reason($forged, 'contact') === 'token', 'a forged token is rejected');

    $autofill = [
        'name' => 'Jordan Guest',
        'email' => 'jordan.guest@example.com',
        'message' => 'Hi, can we book a birthday for my daughter in March?',
        'company' => '',
        'brb_ts' => $aged,
    ];
    brb_t(brb_spam_reason($autofill, 'contact') === '', 'a short autofill-style message is allowed');
    $one_link = $autofill;
    $one_link['message'] = 'Here is the Facebook event: https://www.facebook.com/events/1234567890';
    brb_t(brb_spam_reason($one_link, 'contact') === '', 'one ordinary event link is allowed');

    $autofill_company = $human;
    $autofill_company['company'] = 'Acme Events LLC';
    $autofill_company[brb_spam_honeypot_name()] = '';
    brb_t(brb_spam_reason($autofill_company, 'contact') === '', 'a filled legacy company field from browser autofill is ignored');

    $hp = $human;
    $hp[brb_spam_honeypot_name()] = 'Spam Co';
    brb_t(brb_spam_reason($hp, 'contact') === 'honeypot', 'a filled honeypot is flagged');

    $datapallas = [
        'name' => 'Vendor Team',
        'email' => 'vendor@example.com',
        'company' => '',
        'brb_ts' => $aged,
        'message' => "Hello,\n\nWe hope this is of interest to you. We build a free and open-source BI and data platform. See https://example-vendor.test/download and https://example-vendor.test and https://example-vendor.test/docs.",
    ];
    brb_t(brb_spam_reason($datapallas, 'contact') === 'links', 'a product pitch with three links is blocked');

    $sales_call = [
        'name' => 'Sales Person',
        'email' => 'sales@example.com',
        'company' => '',
        'brb_ts' => $aged,
        'message' => "Hi, would you like a free call to talk through what AI could do for your event venue company?\n\nIf you're not the owner, please pass this on.",
    ];
    brb_t(brb_spam_reason($sales_call, 'contact') === 'content', 'a cold-call AI sales pitch is blocked');

    $writer = [
        'name' => 'Writer',
        'email' => 'writer@example.com',
        'company' => '',
        'brb_ts' => $aged,
        'message' => 'Hey! Do you have any use for a freelance writer? I can help with blog posts, case studies, and thought leadership. You can book a time with me to chat if interested.',
    ];
    brb_t(brb_spam_reason($writer, 'contact') === 'content', 'a freelance-writer outreach is blocked');

    delete_option('brb_spam_log');
    $err = brb_spam_guard($writer, 'contact');
    brb_t(is_wp_error($err) && $err->get_error_code() === 'spam', 'guard returns a quiet spam error');
    $entries = brb_spam_log_entries();
    brb_t(count($entries) === 1 && ($entries[0]['reason'] ?? '') === 'content' && ($entries[0]['form'] ?? '') === 'contact', 'the log stores a reason and form');
    $blob = wp_json_encode($entries);
    brb_t(strpos($blob, 'writer@example.com') === false && strpos($blob, 'freelance writer') === false && strpos($blob, 'Writer') === false, 'the log does not store guest details');

    $summary = brb_spam_admin_summary_html();
    brb_t(strpos($summary, 'content (1)') !== false && strpos($summary, 'writer@example.com') === false, 'staff can see a count and reason without guest data');

    // Contact form store / mail
    delete_transient(brb_tour_rate_key());
    $GLOBALS['brb_mails'] = [];
    $before = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . brb_tour_table() . ' WHERE email=%s', 'ann-example@example.com'));
    $ok = brb_tour_submit($human);
    brb_t(!is_wp_error($ok) && $ok && !empty($ok->id), 'a real contact inquiry is stored');
    if (!is_wp_error($ok) && $ok) $created_tours[] = (int) $ok->id;
    brb_t(count($GLOBALS['brb_mails']) > 0, 'a real contact inquiry sends email');

    delete_transient(brb_tour_rate_key());
    $GLOBALS['brb_mails'] = [];
    $autofill_company['email'] = 'ann-autofill@example.com';
    $autofill_row = brb_tour_submit($autofill_company);
    brb_t(!is_wp_error($autofill_row) && $autofill_row && !empty($autofill_row->id), 'an autofilled company field does not drop a real contact inquiry');
    if (!is_wp_error($autofill_row) && $autofill_row) $created_tours[] = (int) $autofill_row->id;

    $GLOBALS['brb_mails'] = [];
    $mail_before = count($GLOBALS['brb_mails']);
    $blocked = brb_tour_submit($datapallas);
    $after = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . brb_tour_table() . ' WHERE email=%s', 'vendor@example.com'));
    brb_t(is_wp_error($blocked) && $blocked->get_error_code() === 'spam', 'a spam contact inquiry is not stored');
    brb_t($after === 0 && count($GLOBALS['brb_mails']) === $mail_before, 'a blocked contact inquiry sends no email');
    $held = null;
    foreach (brb_spam_hold_items() as $item) {
        if (($item['fields']['email'] ?? '') === 'vendor@example.com') $held = $item;
    }
    brb_t($held && ($held['reason'] ?? '') === 'links' && ($held['form'] ?? '') === 'contact', 'a blocked contact inquiry is held for staff');

    // Chat lead: honeypot already covered in chat-assistant; pitch should quiet-succeed
    $GLOBALS['brb_mails'] = [];
    $lead_before = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . brb_tour_table() . ' WHERE email=%s', 'sales@example.com'));
    $lead = brb_chat_save_lead([
        'name' => 'Sales Person',
        'email' => 'sales@example.com',
        'note' => $sales_call['message'],
        'consent' => '1',
        'company' => '',
        'brb_ts' => $aged,
    ]);
    $lead_after = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . brb_tour_table() . ' WHERE email=%s', 'sales@example.com'));
    brb_t(is_array($lead) && !empty($lead['ok']) && empty($lead['stored']) && $lead['message'] === brb_chat_thanks(), 'a spam chat lead returns the thank-you and is not stored');
    brb_t($lead_after === $lead_before && count($GLOBALS['brb_mails']) === 0, 'a blocked chat lead sends no email');

    $good_lead = brb_chat_save_lead([
        'name' => 'Jordan Guest',
        'email' => 'jordan.guest@example.com',
        'note' => 'We would like a Saturday in March for a birthday.',
        'consent' => '1',
        'company' => '',
        'brb_ts' => $aged,
    ]);
    brb_t(is_array($good_lead) && !empty($good_lead['stored']), 'a real chat lead is stored');
    if (is_array($good_lead) && !empty($good_lead['id'])) $created_tours[] = (int) $good_lead['id'];

    // Booking form
    $date = brb_now()->modify('+21 days')->format('Y-m-d');
    $book_human = [
        'date' => $date,
        'type' => 'day',
        'guests' => '20',
        'name' => 'Pat Guest',
        'email' => 'pat-guest@example.com',
        'phone' => '555-0100',
        'policy' => '1',
        'waiver' => '1',
        'event_about' => 'Family birthday, about 20 people.',
        'public_event' => '0',
        'free_admission' => '1',
        'alcohol' => '0',
        'end_time' => '22:00',
        'host_age' => '35',
        'company' => '',
        'brb_ts' => $aged,
    ];
    if (function_exists('brb_walkthrough_mode') && brb_walkthrough_mode()) {
        $book_human['walk_days'] = ['wed'];
        $book_human['walk_window'] = ['morning'];
    }
    $GLOBALS['brb_mails'] = [];
    delete_transient(brb_spam_rate_key('book'));
    $book = brb_process_public_booking($book_human);
    brb_t(!is_wp_error($book) && $book && !empty($book->id), 'a real booking request is stored');
    if (!is_wp_error($book) && $book) $created_books[] = (int) $book->id;

    $book_spam = $book_human;
    $book_spam['email'] = 'vendor-book@example.com';
    $book_spam['event_about'] = $datapallas['message'];
    $GLOBALS['brb_mails'] = [];
    $mail_n = count($GLOBALS['brb_mails']);
    $book_blocked = brb_process_public_booking($book_spam);
    $book_count = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . brb_table() . ' WHERE email=%s', 'vendor-book@example.com'));
    brb_t(is_wp_error($book_blocked) && $book_blocked->get_error_code() === 'spam', 'a spam booking request is not stored');
    brb_t($book_count === 0 && count($GLOBALS['brb_mails']) === $mail_n, 'a blocked booking request sends no email and has no reference');

    // Rate limit on booking
    delete_transient(brb_spam_rate_key('book'));
    brb_spam_rate_bump('book');
    $data = get_transient(brb_spam_rate_key('book'));
    if (is_array($data)) {
        $data['n'] = 5;
        $data['last'] = time() - 30;
        set_transient(brb_spam_rate_key('book'), $data, HOUR_IN_SECONDS);
    }
    $rate_err = brb_spam_rate_error('book');
    brb_t(is_wp_error($rate_err) && $rate_err->get_error_code() === 'hour', 'a sixth booking in an hour gets a wait message, not a fake hold');
    delete_transient(brb_spam_rate_key('book'));

    $html = brb_tour_form();
    $hp_name = brb_spam_honeypot_name();
    brb_t(strpos($html, 'name="brb_ts"') !== false && strpos($html, 'name="' . $hp_name . '"') !== false, 'the contact form includes the token and the renamed honeypot');
    preg_match('/<input[^>]*name="' . preg_quote($hp_name, '/') . '"[^>]*>/', $html, $hp_tag);
    $hp_tag = $hp_tag[0] ?? '';
    brb_t(strpos($html, 'name="company"') === false && strpos($html, '>Company<') === false && $hp_tag !== '' && strpos($hp_tag, 'type="text"') !== false && strpos($hp_tag, 'autocomplete="off"') !== false && strpos($hp_tag, 'autocomplete="new-password"') === false && strpos($hp_tag, 'data-1p-ignore') !== false && strpos($hp_tag, 'data-lpignore="true"') !== false && strpos($hp_tag, 'data-bwignore') !== false, 'the contact honeypot uses autocomplete=off and password-manager ignore attributes');
    $chat_html = brb_spam_fields_html(true, 'brb-chat-hp');
    $book_html = brb_spam_fields_html();
    brb_t(strpos($chat_html, 'name="' . $hp_name . '"') !== false && strpos($chat_html, 'brb-chat-hp') !== false && strpos($chat_html, 'name="company"') === false && strpos($chat_html, 'Company') === false && strpos($chat_html, 'autocomplete="off"') !== false && strpos($chat_html, 'data-1p-ignore') !== false && strpos($chat_html, 'data-lpignore="true"') !== false && strpos($chat_html, 'data-bwignore') !== false && strpos($chat_html, 'autocomplete="new-password"') === false, 'the Walter lead honeypot uses autocomplete=off and password-manager ignore attributes');
    brb_t(strpos($book_html, 'name="' . $hp_name . '"') !== false && strpos($book_html, 'name="company"') === false && strpos($book_html, 'Company') === false && strpos($book_html, 'autocomplete="off"') !== false && strpos($book_html, 'data-1p-ignore') !== false && strpos($book_html, 'data-lpignore="true"') !== false && strpos($book_html, 'data-bwignore') !== false && strpos($book_html, 'autocomplete="new-password"') === false, 'the Hold a Date honeypot uses autocomplete=off and password-manager ignore attributes');
    $chat_src = (string) file_get_contents(dirname(__DIR__) . '/wordpress/wp-content/plugins/boardroom-booking/chat.php');
    $book_src = (string) file_get_contents(dirname(__DIR__) . '/wordpress/wp-content/plugins/boardroom-booking/boardroom-booking.php');
    brb_t(strpos($chat_src, 'name="company"') === false && strpos($book_src, 'name="company"') === false, 'contact, booking, and Walter source no longer render a company honeypot');
    brb_t(strpos($html, 'cf-turnstile') === false && strpos($html, 'g-recaptcha') === false, 'no CAPTCHA widget is printed while it is off');

    $user = get_user_by('login', 'admin');
    if ($user) wp_set_current_user($user->ID);
    brb_t($user && current_user_can('manage_options'), 'an administrator is available to release a held submission');
    wp_set_current_user(0);
    $denied = brb_spam_hold_release($held['id'] ?? '');
    brb_t(is_wp_error($denied) && $denied->get_error_code() === 'forbidden', 'release is refused without the manage_options capability');
    if ($user) wp_set_current_user($user->ID);
    delete_transient(brb_tour_rate_key());
    $GLOBALS['brb_mails'] = [];
    $released = $held ? brb_spam_hold_release($held['id']) : new WP_Error('missing', 'no hold');
    $released_row = (is_object($released) && !empty($released->id)) ? $released : null;
    if ($released_row) $created_tours[] = (int) $released_row->id;
    $staff_mail = 0;
    $guest_mail = 0;
    foreach ($GLOBALS['brb_mails'] as $mail) {
        $to = is_array($mail) ? (string) ($mail['to'] ?? '') : '';
        $subject = is_array($mail) ? (string) ($mail['subject'] ?? '') : '';
        if ($subject === 'New contact inquiry') $staff_mail++;
        if ($subject === 'We got your message, The Boardroom') $guest_mail++;
        if ($to === 'vendor@example.com') $guest_mail++;
    }
    $still_held = false;
    foreach (brb_spam_hold_items() as $item) {
        if (($item['id'] ?? '') === ($held['id'] ?? '')) $still_held = true;
    }
    $released_count = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . brb_tour_table() . ' WHERE email=%s', 'vendor@example.com'));
    brb_t(!is_wp_error($released) && $released_row && $released_count === 1, 'release creates the contact inquiry');
    brb_t($staff_mail >= 1 && $guest_mail === 0, 'release sends the staff notice and no guest email');
    brb_t(!$still_held, 'the held fields are deleted on release');

    $old_hold = [
        'id' => 'oldholdtest123456',
        't' => time() - (31 * DAY_IN_SECONDS),
        'form' => 'contact',
        'reason' => 'content',
        'fields' => ['name' => 'Old', 'email' => 'old-hold@example.com', 'message' => 'gone'],
    ];
    $items = brb_spam_hold_items(true);
    $items[] = $old_hold;
    update_option('brb_spam_hold', $items, false);
    brb_spam_hold_prune();
    $still_old = false;
    foreach (brb_spam_hold_items(true) as $item) {
        if (($item['id'] ?? '') === 'oldholdtest123456') $still_old = true;
    }
    brb_t(!$still_old, 'held submissions older than 30 days are deleted');

    $old_on_store = [
        'id' => 'oldonstore1234567',
        't' => time() - (31 * DAY_IN_SECONDS),
        'form' => 'contact',
        'reason' => 'content',
        'fields' => ['name' => 'Old', 'email' => 'old-on-store@example.com', 'message' => 'gone'],
    ];
    $current = get_option('brb_spam_hold', []);
    if (!is_array($current)) $current = [];
    $current[] = $old_on_store;
    update_option('brb_spam_hold', $current, false);
    brb_spam_hold_store('contact', 'content', ['name' => 'Fresh', 'email' => 'fresh-hold@example.com', 'message' => 'new']);
    $still_old_on_store = false;
    $fresh_held = false;
    foreach (get_option('brb_spam_hold', []) as $item) {
        if (!is_array($item)) continue;
        if (($item['id'] ?? '') === 'oldonstore1234567') $still_old_on_store = true;
        if (($item['fields']['email'] ?? '') === 'fresh-hold@example.com') $fresh_held = $item;
    }
    brb_t(!$still_old_on_store && $fresh_held, 'storing a new held item also deletes rows older than 30 days');
    if ($fresh_held) brb_spam_hold_delete($fresh_held['id']);

    brb_t(has_action(brb_spam_hold_cron_hook(), 'brb_spam_hold_prune') === 10, 'a daily cron hook is registered to purge held items');
    brb_spam_hold_schedule_cron();
    brb_t((bool) wp_next_scheduled(brb_spam_hold_cron_hook()), 'the held-item purge is scheduled');
    brb_spam_hold_unschedule_cron();
    brb_t(!wp_next_scheduled(brb_spam_hold_cron_hook()), 'deactivation unschedules the held-item purge');
    brb_spam_hold_schedule_cron();
    brb_t((bool) wp_next_scheduled(brb_spam_hold_cron_hook()), 'the held-item purge can be scheduled again after unscheduling');
    $cron_old = [
        'id' => 'oldcronhold123456',
        't' => time() - (31 * DAY_IN_SECONDS),
        'form' => 'contact',
        'reason' => 'content',
        'fields' => ['name' => 'Old', 'email' => 'old-cron@example.com', 'message' => 'gone'],
    ];
    $current = get_option('brb_spam_hold', []);
    if (!is_array($current)) $current = [];
    $current[] = $cron_old;
    update_option('brb_spam_hold', $current, false);
    do_action(brb_spam_hold_cron_hook());
    $still_cron = false;
    foreach (get_option('brb_spam_hold', []) as $item) {
        if (is_array($item) && ($item['id'] ?? '') === 'oldcronhold123456') $still_cron = true;
    }
    brb_t(!$still_cron, 'the daily cron purge deletes held items older than 30 days');

    $keep_token = brb_spam_keep_store([
        'name' => 'Keep Guest',
        'email' => 'keep-guest@example.com',
        'message' => 'Please keep this birthday question.',
        'preferred' => '2027-03-15',
        'party_size' => '12',
    ], 'contact');
    brb_t(is_string($keep_token) && preg_match('/^[a-zA-Z0-9]{8,}$/', $keep_token) && strpos($keep_token, '@') === false && strpos($keep_token, 'Keep') === false, 'the keep token is an opaque key without guest data');
    $keep_url = add_query_arg(['inquiry' => 'soon', 'brb_keep' => $keep_token], home_url('/contact/'));
    brb_t(strpos($keep_url, 'keep-guest@example.com') === false && strpos($keep_url, rawurlencode('Please keep this birthday question.')) === false, 'guest data is not placed in the redirect URL');
    $_GET['brb_keep'] = $keep_token;
    $_GET['inquiry'] = 'soon';
    $kept_html = brb_tour_form();
    unset($_GET['brb_keep'], $_GET['inquiry']);
    brb_t(strpos($kept_html, 'value="Keep Guest"') !== false && strpos($kept_html, 'value="keep-guest@example.com"') !== false && strpos($kept_html, 'Please keep this birthday question.') !== false && strpos($kept_html, 'value="2027-03-15"') !== false && strpos($kept_html, 'Please wait a moment and try the form again.') !== false, 'a too-fast contact form is repopulated from the short-lived keep token');
    $second = brb_spam_keep_take($keep_token);
    brb_t($second === [], 'the kept fields are one-time and are deleted after the form is shown');
    $keep_log = wp_json_encode(brb_spam_log_entries());
    brb_t(strpos($keep_log, 'keep-guest@example.com') === false && strpos($keep_log, 'Please keep this birthday question.') === false, 'the spam log does not store kept guest fields');

    brb_t(has_action('template_redirect', 'brb_spam_keep_send_headers') === 0 && has_action('send_headers', 'brb_spam_keep_send_headers') === 0, 'keep-request cache headers are sent on send_headers and template_redirect');
    $plain_robots = brb_spam_keep_wp_robots(['index' => true, 'follow' => true]);
    brb_t(empty($plain_robots['noindex']) && !empty($plain_robots['index']), 'a normal form page is not noindexed');
    $_GET['brb_keep'] = 'HeaderTestToken12ab';
    brb_t(brb_spam_is_keep_request(), 'a keep query string is detected without reading the transient');
    brb_spam_keep_disable_cache();
    brb_t(defined('DONOTCACHEPAGE') && DONOTCACHEPAGE && defined('DONOTCACHEOBJECT') && DONOTCACHEOBJECT && defined('DONOTCACHEDB') && DONOTCACHEDB, 'DONOTCACHEPAGE, DONOTCACHEOBJECT, and DONOTCACHEDB are set on a keep request');
    $cc = brb_spam_keep_cache_control();
    brb_t($cc === 'no-store, private' || (strpos($cc, 'no-store') !== false && strpos($cc, 'private') !== false), 'the keep page Cache-Control is no-store, private');
    $keep_robots = apply_filters('wp_robots', ['index' => true, 'follow' => true]);
    brb_t(!empty($keep_robots['noindex']) && !empty($keep_robots['nofollow']) && !empty($keep_robots['noarchive']) && empty($keep_robots['index']), 'a keep request is noindexed');
    brb_t(apply_filters('wpseo_robots', 'index, follow') === 'noindex, nofollow', 'Yoast also noindexes a keep request');
    unset($_GET['brb_keep']);
    brb_t(!brb_spam_is_keep_request(), 'clearing the keep query string ends the keep request');

    if ($user) {
        $_GET = [];
        ob_start();
        brb_admin_tours();
        $admin_html = ob_get_clean();
        brb_t(strpos($admin_html, 'Spam filter log') !== false && strpos($admin_html, 'When (America/Chicago)') !== false, 'the Inquiries page shows the spam log table');
        brb_t(strpos($admin_html, 'Held submissions') !== false, 'the Inquiries page shows the held-submissions list');
    }

    ob_start();
    brb_view_spam_quiet_thanks();
    $thanks = ob_get_clean();
    brb_t(strpos($thanks, 'Thanks, we received your request.') !== false && strpos($thanks, 'BR-') === false, 'the quiet booking thanks has no reference number');

    $settings = (string) brb_opt('spam_captcha_secret');
    brb_t($settings === '', 'no CAPTCHA secret is stored after the tests');
    brb_t(strpos(file_get_contents(__DIR__ . '/../wordpress/wp-content/plugins/boardroom-booking/spam-filter.php') ?: '', '309-722-1984') === false, 'the filter does not add a site phone number');
} catch (Throwable $e) {
    $GLOBALS['brb_fail']++;
    echo "FAIL uncaught " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine() . "\n";
}

foreach ($created_tours as $id) {
    if ($id) $wpdb->delete(brb_tour_table(), ['id' => $id]);
}
foreach ($created_books as $id) {
    if ($id) {
        $wpdb->query($wpdb->prepare('DELETE FROM ' . brb_line_table() . ' WHERE booking_id=%d', $id));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . brb_pay_table() . ' WHERE booking_id=%d', $id));
        $wpdb->delete(brb_table(), ['id' => $id]);
    }
}
if (is_array($snapshot)) update_option('brb_settings', $snapshot);
if ($log_snapshot === false) delete_option('brb_spam_log');
else update_option('brb_spam_log', $log_snapshot, false);
if ($hold_snapshot === false) delete_option('brb_spam_hold');
else update_option('brb_spam_hold', $hold_snapshot, false);
delete_transient(brb_tour_rate_key());
delete_transient(brb_spam_rate_key('book'));

echo $GLOBALS['brb_ok'] . " passed, " . $GLOBALS['brb_fail'] . " failed\n";
if ($GLOBALS['brb_fail']) exit(1);
