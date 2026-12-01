<?php
/**
 * Spam filter 2.5.103. Run with wp eval-file. Fake data only; no real guest records, no outbound mail.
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

try {
    putenv('BRB_ENV=production');
    $_ENV['BRB_ENV'] = 'production';
    $_SERVER['BRB_ENV'] = 'production';
    if (function_exists('brb_install')) brb_install();

    brb_t(defined('BRB_VER') && BRB_VER === '2.5.103', 'BRB_VER is 2.5.103');
    brb_t(get_option('brb_version') === '2.5.103', 'plugin storage version is 2.5.103');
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
    $stale = brb_spam_create_token(time() - (8 * DAY_IN_SECONDS));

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
    $cached_human = $human;
    $cached_human['brb_ts'] = $cached;
    brb_t(brb_spam_reason($cached_human, 'contact') === '', 'a six-hour-old token from a cached page is allowed');
    $missing = $human;
    unset($missing['brb_ts']);
    brb_t(brb_spam_reason($missing, 'contact') === '', 'a missing token does not fail timing (forms rendered before this release, or tests)');
    $old_tok = $human;
    $old_tok['brb_ts'] = $stale;
    brb_t(brb_spam_reason($old_tok, 'contact') === 'token', 'a token older than the TTL is rejected');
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

    $hp = $human;
    $hp['company'] = 'Spam Co';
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

    $GLOBALS['brb_mails'] = [];
    $mail_before = count($GLOBALS['brb_mails']);
    $blocked = brb_tour_submit($datapallas);
    $after = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . brb_tour_table() . ' WHERE email=%s', 'vendor@example.com'));
    brb_t(is_wp_error($blocked) && $blocked->get_error_code() === 'spam', 'a spam contact inquiry is not stored');
    brb_t($after === 0 && count($GLOBALS['brb_mails']) === $mail_before, 'a blocked contact inquiry sends no email');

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
    brb_t(strpos($html, 'name="brb_ts"') !== false && strpos($html, 'name="company"') !== false, 'the contact form includes the token and honeypot');
    brb_t(strpos($html, 'cf-turnstile') === false && strpos($html, 'g-recaptcha') === false, 'no CAPTCHA widget is printed while it is off');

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
delete_transient(brb_tour_rate_key());
delete_transient(brb_spam_rate_key('book'));

echo $GLOBALS['brb_ok'] . " passed, " . $GLOBALS['brb_fail'] . " failed\n";
if ($GLOBALS['brb_fail']) exit(1);
