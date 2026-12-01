<?php
if (!defined('ABSPATH')) exit;

/** Minimum seconds between signed token issue and a human submit. */
function brb_spam_min_seconds() {
    return 2;
}

/** Cached or long-open pages stay valid this long. */
function brb_spam_token_ttl() {
    return 7 * DAY_IN_SECONDS;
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

function brb_spam_fields_html($include_honeypot = true) {
    $html = '';
    if ($include_honeypot) {
        $html .= '<label class="hp">Company<input name="company" tabindex="-1" autocomplete="off"></label>';
    }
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
    if (trim((string) ($input['company'] ?? '')) !== '') return 'honeypot';

    $issued = brb_spam_token_issued_at($input['brb_ts'] ?? '');
    if ($issued === false) return 'token';
    if (is_int($issued)) {
        $age = time() - $issued;
        if ($age < brb_spam_min_seconds()) return 'too_fast';
        if ($age > brb_spam_token_ttl()) return 'token';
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
    $reason = brb_spam_reason($input, $form);
    if ($reason === '') return true;
    brb_spam_log($form, $reason);
    if ($reason === 'captcha') {
        return new WP_Error('captcha', 'Please complete the check and try again.');
    }
    return new WP_Error('spam', 'Ignored.');
}

function brb_spam_log($form, $reason) {
    $allowed_forms = ['contact', 'book', 'chat-lead'];
    $form = in_array($form, $allowed_forms, true) ? $form : 'contact';
    $allowed_reasons = ['honeypot', 'too_fast', 'token', 'rate', 'links', 'content', 'captcha'];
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

add_action('wp_enqueue_scripts', 'brb_spam_enqueue_captcha');
