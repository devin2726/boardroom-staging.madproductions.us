<?php
if (!defined('ABSPATH')) exit;

/** Minimum seconds between signed token issue and a human submit. */
function brb_spam_min_seconds() {
    return 2;
}

/** Matches the WordPress nonce lifetime (default one day). */
function brb_spam_token_ttl() {
    $life = (int) apply_filters('nonce_life', DAY_IN_SECONDS);
    return $life > 0 ? $life : DAY_IN_SECONDS;
}

function brb_spam_honeypot_name() {
    return 'brb_hp_unused';
}

function brb_spam_releasing() {
    return !empty($GLOBALS['brb_spam_releasing']);
}

function brb_spam_honeypot_html($class = 'hp') {
    $class = preg_replace('/[^a-z0-9_-]/i', '', (string) $class);
    if ($class === '') $class = 'hp';
    $name = brb_spam_honeypot_name();
    // autocomplete=off, not new-password: a hidden type=text trap must not
    // advertise password creation (Chrome / Safari / password managers).
    // data-1p-ignore, data-lpignore, and data-bwignore ask 1Password, LastPass,
    // and Bitwarden not to fill this field. The name is still not company,
    // organization, website, name, address, or phone.
    return '<p class="' . esc_attr($class) . '" aria-hidden="true"><label><input name="' . esc_attr($name) . '" type="text" value="" tabindex="-1" autocomplete="off" data-1p-ignore data-lpignore="true" data-bwignore></label></p>';
}

function brb_spam_token_secret() {
    return wp_salt('auth') . '|brb-spam-ts';
}

function brb_spam_create_token($now = null) {
    $now = (int) ($now ?? time());
    return $now . '.' . hash_hmac('sha256', (string) $now, brb_spam_token_secret());
}

/**
 * Issued-at unix time, or false if the token is missing/blank (no timing signal)
 * or the signature is invalid.
 *
 * @return int|false|null null = blank/missing, false = tampered, int = issued at
 */
function brb_spam_token_issued_at($token) {
    $token = is_string($token) ? trim($token) : '';
    if ($token === '') return null;
    if (!preg_match('/^(\d{10,11})\.([a-f0-9]{64})$/', $token, $m)) return false;
    $expect = hash_hmac('sha256', $m[1], brb_spam_token_secret());
    if (!hash_equals($expect, $m[2])) return false;
    return (int) $m[1];
}

function brb_spam_fields_html($include_honeypot = true, $honeypot_class = 'hp') {
    $html = '';
    if ($include_honeypot) $html .= brb_spam_honeypot_html($honeypot_class);
    $html .= '<input type="hidden" name="brb_ts" value="' . esc_attr(brb_spam_create_token()) . '">';
    $html .= brb_spam_captcha_widget_html();
    return $html;
}

function brb_spam_message_text($input) {
    if (!is_array($input)) return '';
    $parts = [];
    foreach (['message', 'notes', 'note', 'event_about'] as $key) {
        if (!isset($input[$key]) || !is_string($input[$key])) continue;
        $text = trim($input[$key]);
        if ($text !== '') $parts[] = $text;
    }
    return implode("\n", $parts);
}

function brb_spam_link_count($text) {
    if ($text === '') return 0;
    if (!preg_match_all('#(?:https?://|www\.)[^\s<>"\']+#i', $text, $found)) return 0;
    return count($found[0]);
}

function brb_spam_phrase_patterns() {
    return [
        '/freelance\s+writers?/i',
        '/thought\s+leadership/i',
        '/would you like a free\s+(call|consultation|demo|audit)/i',
        '/if you(?:\'|’)?re not the owner/i',
        '/not relevant\??\s*reply/i',
        '/\b(?:backlinks?|link[\s-]?building|guest\s+posts?)\b/i',
        '/\b(?:seo services|digital marketing agency)\b/i',
        '/increase (?:your )?(?:traffic|rankings?|seo)\b/i',
        '/we hope this is of interest/i',
        '/book a time with me/i',
        '/ai could do for your (?:event )?venue/i',
        '/free and open-source.{0,120}(platform|dashboard|bi\b)/i',
    ];
}

function brb_spam_content_score($text) {
    $text = (string) $text;
    $score = 0;
    $links = brb_spam_link_count($text);
    if ($links >= 3) $score += 2;
    elseif ($links === 2) $score += 1;
    foreach (brb_spam_phrase_patterns() as $pattern) {
        if (preg_match($pattern, $text)) $score += 2;
    }
    return $score;
}

function brb_spam_captcha_provider() {
    $provider = sanitize_key((string) brb_opt('spam_captcha'));
    if (!in_array($provider, ['turnstile', 'recaptcha'], true)) return '';
    $site = trim((string) brb_opt('spam_captcha_site_key'));
    $secret = trim((string) brb_opt('spam_captcha_secret'));
    if ($site === '' || $secret === '') return '';
    return $provider;
}

function brb_spam_captcha_widget_html() {
    $provider = brb_spam_captcha_provider();
    if ($provider === '') return '';
    $site = trim((string) brb_opt('spam_captcha_site_key'));
    if ($provider === 'turnstile') {
        return '<div class="cf-turnstile" data-sitekey="' . esc_attr($site) . '"></div>';
    }
    return '<div class="g-recaptcha" data-sitekey="' . esc_attr($site) . '"></div>';
}

function brb_spam_enqueue_captcha() {
    if (is_admin()) return;
    $provider = brb_spam_captcha_provider();
    if ($provider === 'turnstile') {
        wp_enqueue_script('brb-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', [], null, true);
    } elseif ($provider === 'recaptcha') {
        wp_enqueue_script('brb-recaptcha', 'https://www.google.com/recaptcha/api.js', [], null, true);
    }
}

function brb_spam_captcha_response($input) {
    if (!is_array($input)) return '';
    foreach (['cf-turnstile-response', 'g-recaptcha-response', 'spam_captcha_response'] as $key) {
        if (!empty($input[$key]) && is_string($input[$key])) return trim($input[$key]);
    }
    return '';
}

function brb_spam_verify_captcha($input) {
    $provider = brb_spam_captcha_provider();
    if ($provider === '') return true;
    $response = brb_spam_captcha_response($input);
    if ($response === '') return false;
    $secret = trim((string) brb_opt('spam_captcha_secret'));
    $endpoint = ($provider === 'turnstile')
        ? 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
        : 'https://www.google.com/recaptcha/api/siteverify';
    $remote = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    $res = wp_remote_post($endpoint, [
        'timeout' => 8,
        'body' => [
            'secret' => $secret,
            'response' => $response,
            'remoteip' => $remote,
        ],
    ]);
    if (is_wp_error($res)) return false;
    $body = json_decode((string) wp_remote_retrieve_body($res), true);
    return is_array($body) && !empty($body['success']);
}

function brb_spam_rate_key($form) {
    $form = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $form));
    if ($form === '') $form = 'form';
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : 'cli';
    return 'brb_sf_' . $form . '_' . substr(md5($ip . '|' . wp_salt('auth')), 0, 16);
}

function brb_spam_rate_block($form) {
    $data = get_transient(brb_spam_rate_key($form));
    if (!is_array($data)) return '';
    $now = time();
    if (!empty($data['last']) && ($now - (int) $data['last']) < 20) return 'soon';
    if ((int) ($data['n'] ?? 0) >= 5) return 'hour';
    return '';
}

function brb_spam_rate_error($form) {
    $block = brb_spam_rate_block($form);
    if ($block === '') return null;
    brb_spam_log($form, 'rate');
    $message = ($block === 'soon')
        ? 'Please wait a moment and try the form again.'
        : 'Please wait a little while and try again.';
    return new WP_Error($block, $message);
}

function brb_spam_rate_bump($form) {
    $key = brb_spam_rate_key($form);
    $data = get_transient($key);
    if (!is_array($data)) $data = ['n' => 0, 'last' => 0];
    $data['n'] = (int) $data['n'] + 1;
    $data['last'] = time();
    set_transient($key, $data, HOUR_IN_SECONDS);
}

/**
 * @return string Reason code, or empty if the submit should proceed past this layer.
 */
function brb_spam_reason($input, $form = 'contact') {
    if (!is_array($input)) $input = [];
    $hp_name = brb_spam_honeypot_name();
    if (trim((string) ($input[$hp_name] ?? '')) !== '') return 'honeypot';
    // Legacy name="company" is ignored: cached pages and browser autofill may
    // still send it. Treating that as spam is the autofill false positive.

    $issued = brb_spam_token_issued_at($input['brb_ts'] ?? '');
    if ($issued === false) return 'token';
    if (is_int($issued)) {
        $age = time() - $issued;
        if ($age < brb_spam_min_seconds()) return 'too_fast';
        if ($age > brb_spam_token_ttl()) return 'expired';
    }

    $text = brb_spam_message_text($input);
    $links = brb_spam_link_count($text);
    $score = brb_spam_content_score($text);
    if ($links >= 3 && $score >= 2) return 'links';
    if ($score >= 2) return ($links >= 2) ? 'links' : 'content';

    if (!brb_spam_verify_captcha($input)) return 'captcha';
    return '';
}

function brb_spam_guard($input, $form = 'contact') {
    if (brb_spam_releasing()) return true;
    $reason = brb_spam_reason($input, $form);
    if ($reason === '') return true;
    brb_spam_log($form, $reason);
    if (in_array($reason, ['honeypot', 'content', 'links', 'too_fast'], true)) {
        brb_spam_hold_store($form, $reason, $input);
    }
    if ($reason === 'too_fast') {
        return new WP_Error('soon', 'Please wait a moment and try the form again.');
    }
    if ($reason === 'expired') {
        return new WP_Error('expired', 'Session expired, please try again.');
    }
    if ($reason === 'captcha') {
        return new WP_Error('captcha', 'Please complete the check and try again.');
    }
    return new WP_Error('spam', 'Ignored.');
}

function brb_spam_log($form, $reason) {
    $allowed_forms = ['contact', 'book', 'chat-lead'];
    $form = in_array($form, $allowed_forms, true) ? $form : 'contact';
    $allowed_reasons = ['honeypot', 'too_fast', 'token', 'expired', 'rate', 'links', 'content', 'captcha'];
    $reason = in_array($reason, $allowed_reasons, true) ? $reason : 'content';
    $entries = get_option('brb_spam_log', []);
    if (!is_array($entries)) $entries = [];
    $entries[] = [
        't' => time(),
        'form' => $form,
        'reason' => $reason,
    ];
    if (count($entries) > 100) $entries = array_slice($entries, -100);
    update_option('brb_spam_log', $entries, false);
}

function brb_spam_log_entries() {
    $entries = get_option('brb_spam_log', []);
    return is_array($entries) ? $entries : [];
}

function brb_spam_admin_summary_html() {
    $entries = brb_spam_log_entries();
    $cutoff = time() - (7 * DAY_IN_SECONDS);
    $recent = [];
    $counts = [];
    foreach ($entries as $row) {
        if (!is_array($row)) continue;
        $t = (int) ($row['t'] ?? 0);
        if ($t < $cutoff) continue;
        $reason = sanitize_key((string) ($row['reason'] ?? 'content'));
        $recent[] = $row;
        $counts[$reason] = (int) ($counts[$reason] ?? 0) + 1;
    }
    $n = count($recent);
    $html = '<div class="brb-spam-log"><h2>Spam filter log</h2>';
    $html .= '<p>Blocked submissions in the last 7 days: <strong>' . (int) $n . '</strong>. ';
    $html .= 'This log stores a time, the form, and a short reason. It does not store names, emails, messages, or IP addresses.</p>';
    if ($counts) {
        ksort($counts);
        $bits = [];
        foreach ($counts as $reason => $count) {
            $bits[] = esc_html($reason) . ' (' . (int) $count . ')';
        }
        $html .= '<p>Reasons: ' . implode(', ', $bits) . '.</p>';
    }
    if ($recent) {
        $html .= '<table class="widefat striped" style="max-width:640px"><thead><tr><th>When (America/Chicago)</th><th>Form</th><th>Reason</th></tr></thead><tbody>';
        $tz = new DateTimeZone('America/Chicago');
        foreach (array_reverse(array_slice($recent, -50)) as $row) {
            $dt = (new DateTime('@' . (int) $row['t']))->setTimezone($tz);
            $html .= '<tr><td>' . esc_html($dt->format('M j, Y g:i A')) . '</td><td>' . esc_html((string) $row['form']) . '</td><td>' . esc_html((string) $row['reason']) . '</td></tr>';
        }
        $html .= '</tbody></table>';
    }
    $html .= '</div>';
    return $html;
}

function brb_view_spam_quiet_thanks() {
    echo '<div class="brb-thanks"><h2>Thanks, we received your request.</h2><p>If we need anything else we will email you.</p></div>';
}


function brb_spam_hold_ttl() {
    return 30 * DAY_IN_SECONDS;
}

function brb_spam_hold_field_keys() {
    return ['name', 'email', 'phone', 'message', 'notes', 'note', 'event_about', 'preferred', 'event_date', 'date', 'type', 'days', 'guests', 'policy', 'waiver', 'free_admission', 'alcohol', 'end_time', 'host_age', 'public_event', 'consent', 'topic', 'party_size', 'transcript', 'turns', 'event_type'];
}

function brb_spam_hold_sanitize_fields($input) {
    if (!is_array($input)) return [];
    $out = [];
    foreach (brb_spam_hold_field_keys() as $key) {
        if (!array_key_exists($key, $input)) continue;
        $value = $input[$key];
        if ($key === 'turns' && is_array($value)) {
            $turns = [];
            foreach ($value as $turn) {
                if (!is_array($turn)) continue;
                $text = sanitize_text_field((string) ($turn['text'] ?? ''));
                $role = sanitize_key((string) ($turn['role'] ?? ''));
                if ($text === '') continue;
                $turns[] = ['role' => $role, 'text' => $text];
                if (count($turns) >= 24) break;
            }
            if ($turns) $out[$key] = $turns;
            continue;
        }
        if (is_array($value)) continue;
        $text = is_string($value) || is_numeric($value) ? (string) $value : '';
        if (in_array($key, ['message', 'notes', 'note', 'event_about', 'transcript'], true)) {
            $text = sanitize_textarea_field($text);
            if (strlen($text) > 4000) $text = substr($text, 0, 4000);
        } else {
            $text = sanitize_text_field($text);
            if (strlen($text) > 190 && !in_array($key, ['email'], true)) $text = substr($text, 0, 190);
        }
        $out[$key] = $text;
    }
    return $out;
}

function brb_spam_hold_items($include_expired = false) {
    brb_spam_hold_prune();
    $items = get_option('brb_spam_hold', []);
    if (!is_array($items)) return [];
    if ($include_expired) return $items;
    $cutoff = time() - brb_spam_hold_ttl();
    return array_values(array_filter($items, function ($row) use ($cutoff) {
        return is_array($row) && (int) ($row['t'] ?? 0) >= $cutoff;
    }));
}

function brb_spam_hold_prune() {
    $items = get_option('brb_spam_hold', []);
    if (!is_array($items)) {
        delete_option('brb_spam_hold');
        return;
    }
    $cutoff = time() - brb_spam_hold_ttl();
    $kept = [];
    foreach ($items as $row) {
        if (!is_array($row)) continue;
        if ((int) ($row['t'] ?? 0) < $cutoff) continue;
        $kept[] = $row;
    }
    if (count($kept) > 200) $kept = array_slice($kept, -200);
    if ($kept) update_option('brb_spam_hold', array_values($kept), false);
    else delete_option('brb_spam_hold');
}

function brb_spam_hold_store($form, $reason, $input) {
    brb_spam_hold_prune();
    $allowed_forms = ['contact', 'book', 'chat-lead'];
    $form = in_array($form, $allowed_forms, true) ? $form : 'contact';
    $allowed_reasons = ['honeypot', 'too_fast', 'links', 'content'];
    $reason = in_array($reason, $allowed_reasons, true) ? $reason : 'content';
    $items = get_option('brb_spam_hold', []);
    if (!is_array($items)) $items = [];
    $items[] = [
        'id' => wp_generate_password(16, false, false),
        't' => time(),
        'form' => $form,
        'reason' => $reason,
        'fields' => brb_spam_hold_sanitize_fields($input),
    ];
    if (count($items) > 200) $items = array_slice($items, -200);
    update_option('brb_spam_hold', $items, false);
}

function brb_spam_hold_get($id) {
    $id = sanitize_text_field((string) $id);
    if ($id === '') return null;
    foreach (brb_spam_hold_items() as $row) {
        if (($row['id'] ?? '') === $id) return $row;
    }
    return null;
}

function brb_spam_hold_delete($id) {
    $id = sanitize_text_field((string) $id);
    $items = get_option('brb_spam_hold', []);
    if (!is_array($items)) return;
    $kept = [];
    foreach ($items as $row) {
        if (!is_array($row) || ($row['id'] ?? '') === $id) continue;
        $kept[] = $row;
    }
    if ($kept) update_option('brb_spam_hold', $kept, false);
    else delete_option('brb_spam_hold');
}

function brb_spam_hold_release($id) {
    if (!current_user_can('manage_options')) return new WP_Error('forbidden', 'You cannot release that submission.');
    $row = brb_spam_hold_get($id);
    if (!$row) return new WP_Error('missing', 'That held submission was not found or has expired.');
    $fields = is_array($row['fields'] ?? null) ? $row['fields'] : [];
    $form = $row['form'] ?? 'contact';
    $GLOBALS['brb_spam_releasing'] = true;
    try {
        if ($form === 'book') {
            $result = brb_process_public_booking($fields);
        } elseif ($form === 'chat-lead') {
            $result = brb_chat_save_lead($fields);
        } else {
            $result = brb_tour_submit($fields);
        }
    } finally {
        $GLOBALS['brb_spam_releasing'] = false;
    }
    if (is_wp_error($result)) return $result;
    if ($form === 'chat-lead' && is_array($result) && empty($result['stored']) && empty($result['id'])) {
        return new WP_Error('store', 'We could not save that message. Please try again.');
    }
    if ($form !== 'chat-lead' && !$result) {
        return new WP_Error('store', 'We could not save that request. Please try again.');
    }
    brb_spam_hold_delete($id);
    return $result;
}

function brb_spam_hold_message_preview($fields) {
    if (!is_array($fields)) return '';
    foreach (['message', 'note', 'event_about', 'notes'] as $key) {
        $text = trim((string) ($fields[$key] ?? ''));
        if ($text !== '') return $text;
    }
    return '';
}

function brb_spam_hold_admin_html() {
    if (!current_user_can('manage_options')) return '';
    $items = brb_spam_hold_items();
    $html = '<div class="brb-spam-hold"><h2>Held submissions</h2>';
    $html .= '<p>Blocked form submissions are kept here for 30 days so staff can release a real request. Release creates the inquiry or booking request and emails staff only, not the guest. The stored fields are deleted after 30 days or when the row is released.</p>';
    if (!$items) {
        $html .= '<p>No held submissions.</p></div>';
        return $html;
    }
    $tz = new DateTimeZone('America/Chicago');
    $html .= '<table class="widefat striped"><thead><tr><th>When (America/Chicago)</th><th>Form</th><th>Reason</th><th>Name</th><th>Email</th><th>Message</th><th></th></tr></thead><tbody>';
    foreach (array_reverse($items) as $row) {
        $fields = is_array($row['fields'] ?? null) ? $row['fields'] : [];
        $dt = (new DateTime('@' . (int) ($row['t'] ?? 0)))->setTimezone($tz);
        $preview = brb_spam_hold_message_preview($fields);
        if (strlen($preview) > 140) $preview = substr($preview, 0, 137) . '...';
        $id = (string) ($row['id'] ?? '');
        $html .= '<tr><td>' . esc_html($dt->format('M j, Y g:i A')) . '</td>';
        $html .= '<td>' . esc_html((string) ($row['form'] ?? '')) . '</td>';
        $html .= '<td>' . esc_html((string) ($row['reason'] ?? '')) . '</td>';
        $html .= '<td>' . esc_html((string) ($fields['name'] ?? '')) . '</td>';
        $html .= '<td>' . esc_html((string) ($fields['email'] ?? '')) . '</td>';
        $html .= '<td>' . esc_html($preview) . '</td><td>';
        $html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:0">';
        $html .= '<input type="hidden" name="action" value="brb_spam_release">';
        $html .= '<input type="hidden" name="id" value="' . esc_attr($id) . '">';
        $html .= wp_nonce_field('brb_spam_release_' . $id, '_wpnonce', true, false);
        $html .= '<button type="submit" class="button">Release</button></form></td></tr>';
    }
    $html .= '</tbody></table></div>';
    return $html;
}

function brb_spam_release_post() {
    if (!current_user_can('manage_options')) wp_die('You cannot release that submission.');
    $id = isset($_POST['id']) ? sanitize_text_field(wp_unslash($_POST['id'])) : '';
    check_admin_referer('brb_spam_release_' . $id);
    $result = brb_spam_hold_release($id);
    if (is_wp_error($result)) {
        brb_tour_admin_back(0, $result->get_error_message());
    }
    brb_tour_admin_back(0, 'Released. Staff were notified. The guest was not emailed.');
}
add_action('admin_post_brb_spam_release', 'brb_spam_release_post');


function brb_spam_keep_ttl() {
    return 15 * MINUTE_IN_SECONDS;
}

function brb_spam_keep_store($input, $form) {
    $fields = brb_spam_hold_sanitize_fields(is_array($input) ? $input : []);
    $token = wp_generate_password(20, false, false);
    set_transient('brb_keep_' . $token, [
        'form' => in_array($form, ['contact', 'book', 'chat-lead'], true) ? $form : 'contact',
        'fields' => $fields,
    ], brb_spam_keep_ttl());
    return $token;
}

function brb_spam_keep_take($token) {
    $token = preg_replace('/[^a-zA-Z0-9]/', '', (string) $token);
    if ($token === '' || strlen($token) > 40) return [];
    $key = 'brb_keep_' . $token;
    $data = get_transient($key);
    delete_transient($key);
    if (!is_array($data) || !is_array($data['fields'] ?? null)) return [];
    return $data['fields'];
}

function brb_spam_kept_from_request() {
    if (empty($_GET['brb_keep'])) return [];
    return brb_spam_keep_take(sanitize_text_field(wp_unslash($_GET['brb_keep'])));
}

function brb_spam_kept_value($fields, $key, $default = '') {
    if (!is_array($fields) || !array_key_exists($key, $fields)) return $default;
    return (string) $fields[$key];
}

function brb_spam_is_keep_request() {
    if (empty($_GET['brb_keep'])) return false;
    $token = preg_replace('/[^a-zA-Z0-9]/', '', (string) wp_unslash($_GET['brb_keep']));
    return $token !== '';
}

function brb_spam_keep_disable_cache() {
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    if (!defined('DONOTCACHEOBJECT')) define('DONOTCACHEOBJECT', true);
    if (!defined('DONOTCACHEDB')) define('DONOTCACHEDB', true);
}

function brb_spam_keep_cache_control() {
    return 'no-store, private';
}

function brb_spam_keep_send_headers() {
    if (!brb_spam_is_keep_request()) return;
    brb_spam_keep_disable_cache();
    if (headers_sent()) return;
    nocache_headers();
    header('Cache-Control: ' . brb_spam_keep_cache_control());
    header('X-Robots-Tag: noindex, nofollow, noarchive');
}

function brb_spam_keep_wp_robots($robots) {
    if (!brb_spam_is_keep_request()) return $robots;
    if (!is_array($robots)) $robots = [];
    unset($robots['index'], $robots['follow'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview']);
    $robots['noindex'] = true;
    $robots['nofollow'] = true;
    $robots['noarchive'] = true;
    return $robots;
}

add_action('init', function () {
    if (brb_spam_is_keep_request()) brb_spam_keep_disable_cache();
}, 0);
add_action('send_headers', 'brb_spam_keep_send_headers', 0);
add_action('template_redirect', 'brb_spam_keep_send_headers', 0);
add_filter('wp_robots', 'brb_spam_keep_wp_robots', PHP_INT_MAX);
add_filter('wpseo_robots', function ($robots) {
    return brb_spam_is_keep_request() ? 'noindex, nofollow' : $robots;
}, 999);
add_filter('wpseo_robots_array', function ($robots) {
    return brb_spam_keep_wp_robots(is_array($robots) ? $robots : []);
}, 999);

function brb_spam_hold_cron_hook() {
    return 'brb_cron_spam_hold';
}

function brb_spam_hold_schedule_cron() {
    $hook = brb_spam_hold_cron_hook();
    if (!wp_next_scheduled($hook)) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', $hook);
    }
}

function brb_spam_hold_unschedule_cron() {
    wp_clear_scheduled_hook(brb_spam_hold_cron_hook());
}

add_action('init', 'brb_spam_hold_schedule_cron');
add_action('brb_cron_spam_hold', 'brb_spam_hold_prune');

add_action('wp_enqueue_scripts', 'brb_spam_enqueue_captcha');
