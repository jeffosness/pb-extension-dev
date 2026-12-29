<?php
// generic_crm/utils.php

function cfg()
{
    static $cfg;
    if (!$cfg) {
        $cfg = require __DIR__ . '/config.php';
    }
    return $cfg;
}

function ensure_dir($dir)
{
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
}

// NOTE: the log_msg function was deleted in #228 phase 4 (all callers
// migrated to _pb_write_api_log / api_log). Everything logs to ONE file,
// pb_log_dir() . '/api.log' — see SUPPORT_RUNBOOK.md. The old LOG_FILE config
// key and the pre-#228 log file are gone; CI (.github/workflows/no-log-msg.yml)
// fails a PR that names that old file or calls the deleted log_msg again.

/**
 * The server's log directory: PB_LOG_DIR when defined, else <repo>/var/log
 * (/opt/pb-extension{,-dev}/var/log on the VPS). Same rule api_log() and
 * _pb_write_api_log() use, so api.log, token-audit.log and health/ always sit
 * together.
 */
function pb_log_dir(): string
{
    $dir = defined('PB_LOG_DIR') ? (string)PB_LOG_DIR : (dirname(__DIR__, 2) . '/var/log');
    return rtrim($dir, '/\\');
}

function json_input()
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        $data = [];
    }
    return $data;
}

function json_response($data, $code = 200)
{
    http_response_code($code);
    header('Content-Type: application/json');
    header('Access-Control-Allow-Origin: *'); 
    echo json_encode($data);
    exit;
}

/**
 * We’ll have the extension send a client_id with every API call.
 */
function get_client_id_or_fail($from = null)
{
    $client_id = null;

    // 1) Prefer explicit value from parsed JSON/body
    if ($from && isset($from['client_id'])) {
        $client_id = $from['client_id'];
    }
    // 2) Fallback: URL ?client_id=...
    elseif (isset($_GET['client_id'])) {
        $client_id = $_GET['client_id'];
    }
    // 3) Fallback: X-Client-Id header (used by HubSpot popup hsPost)
    elseif (!empty($_SERVER['HTTP_X_CLIENT_ID'])) {
        $client_id = $_SERVER['HTTP_X_CLIENT_ID'];
    }

    $clean = normalize_client_id($client_id);
    if ($clean === null) {
        json_response(['ok' => false, 'error' => 'Missing client_id'], 400);
    }
    // A rotated (retired) id no longer authenticates anything; see
    // rotate_client_id(). Internal code still follows it to the new id.
    if (client_id_retired($clean)) {
        json_response(['ok' => false, 'error' => ['code' => 'client_id_retired', 'message' => 'This browser was reconnected. Reload the extension and try again.']], 401);
    }
    return $clean;
}

/**
 * The filesystem-safe form of a caller-supplied client_id, or null when there
 * isn't a usable one: missing, falsy ("0"), not a scalar, or made only of
 * characters we strip (which would otherwise send every such caller to the
 * same token/session file name). Pure, so it can be unit-tested;
 * get_client_id_or_fail() turns null into a 400.
 */
function normalize_client_id($client_id): ?string
{
    if (!$client_id || !is_scalar($client_id)) {
        return null;
    }
    $clean = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$client_id);
    return $clean === '' ? null : $clean;
}

// -------------------------
// Temporary session code management (for secure dial session URLs)
// -------------------------
// Instead of embedding session tokens in URLs (?s=token), we use temporary codes (?code=CODE)
// The code is exchanged for the token once, then deleted.
// TTL: 5 minutes (300 seconds)

function temp_code_file_path(string $code): string {
    $cacheDir = cfg()['CACHE_DIR'] ?? (__DIR__ . '/cache');
    ensure_dir($cacheDir);
    // Sanitize code to prevent directory traversal
    $safe_code = preg_replace('/[^a-zA-Z0-9_-]/', '', $code);
    return $cacheDir . '/temp_code_' . $safe_code . '.json';
}

function temp_code_store(string $sessionToken, int $ttlSec = 300): string {
    $code = bin2hex(random_bytes(16));
    $data = [
        'session_token' => $sessionToken,
        'created_at' => time(),
        'expires_at' => time() + $ttlSec,
    ];
    $path = temp_code_file_path($code);
    @file_put_contents($path, json_encode($data, JSON_UNESCAPED_SLASHES), LOCK_EX);
    // Set file permissions restrictive
    @chmod($path, 0600);
    return $code;
}

function temp_code_retrieve_and_delete(string $code): ?string {
    $path = temp_code_file_path($code);
    if (!is_file($path)) return null;
    
    $raw = @file_get_contents($path);
    $data = $raw ? json_decode($raw, true) : null;
    
    if (!is_array($data)) {
        @unlink($path);
        return null;
    }
    
    // Check expiration
    $expires = isset($data['expires_at']) ? (int)$data['expires_at'] : 0;
    if ($expires < time()) {
        @unlink($path);
        return null;
    }
    
    $token = $data['session_token'] ?? null;
    @unlink($path);
    return $token;
}

// -------------------------
// OAuth "state" codes (HubSpot / Close / Apollo connect flows)
// -------------------------
// The OAuth state must be unguessable, single-use and short-lived, and must
// never carry the extension client_id (a bearer identifier) into CRM-side
// URLs, browser history or access logs. So start stores the client_id
// server-side under a random one-time code and uses that code as the state;
// finish redeems it exactly once, within OAUTH_STATE_TTL, for the same
// provider, and saves tokens under the client_id recorded at start.
//
// Stored in the same cache dir/naming as temp codes, so the existing cron
// cleanup (temp_code_*.json older than 10 min) also reaps abandoned states.
// A `purpose` tag keeps the two kinds from being redeemed as each other.

const OAUTH_STATE_TTL = 600; // 10 min; must stay <= the cron cleanup age
// NOTE: the cron cleanup only reaps {REPO_DIR}/server/public/cache. If
// CACHE_DIR is ever set in config.php, add a matching cron line too, or
// abandoned states (each holding a client_id) are never deleted.

function oauth_state_create(string $client_id, string $provider): string {
    // The start endpoints are unauthenticated and this writes $client_id to
    // disk, so bound it before writing (real ids are 36-char UUIDs).
    // get_client_id_or_fail() only strips characters; it doesn't cap length.
    if (!preg_match('/^[A-Za-z0-9_-]{8,128}$/', $client_id)) {
        throw new InvalidArgumentException('Invalid client_id for OAuth state');
    }
    $code = bin2hex(random_bytes(16));
    $data = [
        'purpose'    => 'oauth:' . $provider,
        'client_id'  => $client_id,
        'created_at' => time(),
        'expires_at' => time() + OAUTH_STATE_TTL,
    ];
    $path = temp_code_file_path($code);
    if (@file_put_contents($path, json_encode($data, JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
        throw new RuntimeException('Unable to store OAuth state');
    }
    @chmod($path, 0600);
    return $code;
}

/**
 * Redeem an OAuth state code. Returns the client_id it was issued for, or null
 * if the code is malformed, unknown, already used, expired, or for another
 * provider. Single-use even under concurrent requests: the file is claimed by
 * atomic rename before it is read, so only one caller can win it.
 */
function oauth_state_consume(string $state, string $provider): ?string {
    if (!preg_match('/^[a-f0-9]{32}$/', $state)) return null;

    $path = temp_code_file_path($state);
    // Claimed name keeps the temp_code_*.json shape so the cron cleanup reaps
    // it if this request dies between rename and unlink.
    $claimed = substr($path, 0, -5) . '_claimed_' . bin2hex(random_bytes(4)) . '.json';
    if (!@rename($path, $claimed)) return null; // unknown, or another request won it

    $raw = @file_get_contents($claimed);
    @unlink($claimed);
    $data = $raw ? json_decode($raw, true) : null;
    if (!is_array($data)) return null;

    if (($data['purpose'] ?? '') !== 'oauth:' . $provider) return null;
    if ((int)($data['expires_at'] ?? 0) < time()) return null;

    $client_id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($data['client_id'] ?? ''));
    if ($client_id === '' || strlen($client_id) > 128) return null;
    // Started before this browser rotated its client_id: the old id may be a
    // leaked copy, so its connect can't land on the new id. The user retries.
    if (client_id_retired($client_id)) return null;
    return $client_id;
}

// -------------------------
// Safe file path validation (defensive path traversal protection)
// -------------------------
// Ensures a constructed file path stays within the intended base directory.
// Uses realpath() to resolve symlinks and relative path components (../).
function safe_file_path(string $baseDir, string $relativePath): ?string {
    // Canonicalize base directory
    $base = @realpath($baseDir);
    if ($base === false) {
        return null;  // Base dir doesn't exist or isn't readable
    }
    
    // Construct and canonicalize the full path
    $full = @realpath($base . DIRECTORY_SEPARATOR . $relativePath);
    if ($full === false) {
        // File might not exist yet; resolve the parent directory instead
        $candidate = $base . DIRECTORY_SEPARATOR . $relativePath;
        $candidate = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $candidate);

        $parentDir = @realpath(dirname($candidate));
        if ($parentDir === false) {
            return null;  // Parent directory doesn't exist
        }
        $full = $parentDir . DIRECTORY_SEPARATOR . basename($candidate);
    }
    
    // Verify the resolved path is within base directory
    $base = realpath($base);  // Re-canonicalize for comparison
    if ($base === false || strpos($full, $base) !== 0) {
        return null;  // Path escapes base directory
    }
    
    return $full;
}

// -------------------------
// Token storage helpers
// -------------------------

/**
 * Create directory securely (0700) if missing.
 * We do NOT use ensure_dir() for tokens because it creates 0775.
 */
function ensure_dir_secure(string $dir): void
{
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    @chmod($dir, 0700);
}

/**
 * Atomic write with safe permissions (0600).
 */
function atomic_write_json(string $path, array $data): void
{
    $dir = dirname($path);
    ensure_dir_secure($dir);

    $tmp = tempnam($dir, 'tmp_');
    if ($tmp === false) {
        throw new Exception('Unable to create temp file for token write');
    }

    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        @unlink($tmp);
        throw new Exception('Unable to encode token JSON');
    }

    // A short or failed write (disk full, quota) must never be renamed over the
    // good file: that would replace a token with an empty or truncated one.
    if (file_put_contents($tmp, $json, LOCK_EX) !== strlen($json)) {
        @unlink($tmp);
        throw new Exception('Unable to write token temp file');
    }
    @chmod($tmp, 0600);

    if (!rename($tmp, $path)) {
        @unlink($tmp);
        throw new Exception('Unable to write token file');
    }

    @chmod($path, 0600);
}

/**
 * Return the new base tokens dir from config.
 */
function tokens_base_dir(): string
{
    $dir = cfg()['TOKENS_DIR'] ?? (__DIR__ . '/tokens');
    return rtrim($dir, '/\\');
}

// -------------------------------------------------------------------------
// client_id rotation (security sweep 2026-12-28)
//
// The extension's random client_id is the credential for every token we hold
// for that user, and launches used to send it to PhoneBurner. Rotation gives
// the install a new id and RETIRES the old one:
//   - API endpoints refuse a retired id (get_client_id_or_fail), so a copy of
//     the old id is useless from then on.
//   - Internal code that still holds the old id (session files, transcript
//     targets and retries, AgencyZoom queue items, click-to-call intents) keeps
//     working for CLIENT_ID_FOLLOW_GRACE: every *_token_path() follows the
//     forward record to the new id, for reads AND writes. After the grace the
//     old id resolves to nothing, so a leaked session token can't ride it.
//   - OAuth states and softphone codes minted for the old id are refused.
//   - A second, DIFFERENT rotation of the same old id means someone else held
//     it: the id it was first moved to is REVOKED (tokens wiped, member link
//     removed, API refuses it), so nobody keeps the tokens. The real user
//     starts fresh and reconnects.
// Records live in TOKENS_DIR/rotated/<id>.json (forward or revoked), kept forever.
// -------------------------------------------------------------------------

const CLIENT_ID_TOKEN_PROVIDERS = ['pb', 'hubspot', 'close', 'apollo', 'forth', 'leapcrm', 'agencyzoom'];
const CLIENT_ID_FOLLOW_GRACE = 8 * 86400; // longest-lived holder: session files (7 days)

function client_id_forward_path(string $client_id): ?string
{
    $id = normalize_client_id($client_id);
    if ($id === null) return null;
    return tokens_base_dir() . '/rotated/' . $id . '.json';
}

/** The rotation record for $client_id (forward or revoked), or null. */
function client_id_forward_record(string $client_id): ?array
{
    $path = client_id_forward_path($client_id);
    if ($path === null || !is_file($path)) return null;
    $data = json_decode((string)@file_get_contents($path), true);
    if (!is_array($data)) return null;
    $to = normalize_client_id($data['to'] ?? null);
    $data['to'] = ($to !== null && $to !== $client_id) ? $to : null;
    if ($data['to'] === null && empty($data['revoked'])) return null;
    return $data;
}

/** True once a rotation finished, was contested, or the id was revoked. */
function client_id_retired(string $client_id): bool
{
    $rec = client_id_forward_record($client_id);
    return $rec !== null
        && (!empty($rec['complete']) || !empty($rec['contested']) || !empty($rec['revoked']));
}

function client_id_record_fresh(array $rec): bool
{
    $at = strtotime((string)($rec['rotated_at'] ?? '')) ?: 0;
    return time() - $at <= CLIENT_ID_FOLLOW_GRACE;
}

/**
 * Follow forward records (at most 5 hops, each within the grace period) to the
 * id that holds the data now.
 */
function client_id_current(string $client_id): string
{
    $id = $client_id;
    for ($i = 0; $i < 5; $i++) {
        $rec = client_id_forward_record($id);
        if ($rec === null || $rec['to'] === null || !empty($rec['contested']) || !empty($rec['revoked'])) break;
        if (!client_id_record_fresh($rec)) break;
        $id = $rec['to'];
    }
    return $id;
}

/** Token file for $client_id under its CURRENT id, with no forward lookup. */
function client_token_path_raw(string $provider, string $client_id): string
{
    $dir = tokens_base_dir() . '/' . $provider;
    ensure_dir_secure($dir);
    return $dir . '/' . $client_id . '.json';
}

/**
 * Token file for $client_id, following a rotation. While a rotation is moving
 * files, an old-id caller still gets the old file if the new one isn't there
 * yet, so a read never comes back empty mid-move. A REVOKED id gets a fresh,
 * never-existing path: reads find nothing and a write (a refresh that was in
 * flight when it was revoked) goes nowhere anyone reads.
 */
function client_token_path(string $provider, string $client_id): string
{
    $rec = client_id_forward_record($client_id);
    if ($rec !== null && !empty($rec['revoked'])) {
        $sink = tokens_base_dir() . '/rotated/revoked_writes';
        ensure_dir_secure($sink);
        return $sink . '/' . $provider . '-' . bin2hex(random_bytes(8)) . '.json';
    }
    $current = client_id_current($client_id);
    client_id_mark_used($current);
    $path = client_token_path_raw($provider, $current);
    if ($current !== $client_id && !is_file($path)) {
        $old = client_token_path_raw($provider, $client_id);
        if (is_file($old)) return $old;
    }
    return $path;
}

// -------------------------------------------------------------------------
// Idle token purge (Jeff, 2026-12-28): a browser that hasn't used the
// extension for TOKEN_IDLE_DAYS loses every stored token (PhoneBurner PAT and
// all CRM tokens) and reconnects. PhoneBurner PATs unused for 30 days stop
// working anyway. "Used" is any token access from a web request (popup,
// launch, webhook, logger); CLI jobs (the AgencyZoom/CINC keep-alive crons,
// this purge) don't count, or nobody would ever go idle. CINC site tokens are
// per site, not per browser, and are not touched.
// Marker: TOKENS_DIR/last_used/<client_id>, mtime = last use (throttled).
// -------------------------------------------------------------------------

const TOKEN_IDLE_DAYS = 30;
const TOKEN_USED_THROTTLE = 3600;

function client_id_last_used_path(string $client_id): ?string
{
    $id = normalize_client_id($client_id);
    return $id === null ? null : tokens_base_dir() . '/last_used/' . $id;
}

function client_id_mark_used(string $client_id): void
{
    if (PHP_SAPI === 'cli') return;
    $path = client_id_last_used_path($client_id);
    if ($path === null) return;
    clearstatcache(true, $path);
    $m = @filemtime($path);
    if ($m !== false && time() - $m < TOKEN_USED_THROTTLE) return;
    ensure_dir_secure(dirname($path));
    @touch($path);
}

/**
 * Delete every token for browsers idle longer than TOKEN_IDLE_DAYS. A browser
 * with tokens but no marker yet (stored before this shipped) gets one dated
 * $now, so the 30 days start at deploy, never retroactively.
 * Returns counts; with $dryRun nothing is written or deleted.
 */
function purge_idle_client_tokens(?int $now = null, bool $dryRun = false): array
{
    $now = $now ?? time();
    $cutoff = $now - TOKEN_IDLE_DAYS * 86400;
    $stats = ['clients' => 0, 'active' => 0, 'clock_started' => 0, 'purged' => 0, 'files' => 0, 'stale_markers' => 0, 'errors' => 0];

    $ids = [];
    foreach (CLIENT_ID_TOKEN_PROVIDERS as $prov) {
        foreach (glob(tokens_base_dir() . '/' . $prov . '/*.json') ?: [] as $f) {
            $id = basename($f, '.json');
            // (atomic_write_json temp files have no .json suffix, so never match)
            if (preg_match('/^[a-zA-Z0-9_-]+$/', $id)) $ids[$id] = true;
        }
    }

    foreach (array_keys($ids) as $id) {
        $stats['clients']++;
        $marker = client_id_last_used_path($id);
        clearstatcache(true, $marker);
        $m = @filemtime($marker);
        if ($m === false) {
            $stats['clock_started']++;
            if (!$dryRun) {
                ensure_dir_secure(dirname($marker));
                if (!@touch($marker, $now)) {
                    $stats['errors']++;
                    _pb_write_api_log('token_idle_purge.marker_failed', [
                        'client_id_hash' => substr(hash('sha256', $id), 0, 12),
                    ]);
                }
            }
            continue;
        }
        if ($m >= $cutoff) { $stats['active']++; continue; }

        $stats['purged']++;
        if ($dryRun) {
            foreach (CLIENT_ID_TOKEN_PROVIDERS as $prov) {
                if (is_file(client_token_path_raw($prov, $id))) $stats['files']++;
            }
            continue;
        }
        // AgencyZoom's keep-alive refresh re-reads under this lock, so it
        // can't write the tokens back after we delete them.
        $azLocks = client_id_lock_files('agencyzoom', [$id]);
        $removed = [];
        $failed = [];
        try {
            // Re-check right before deleting: the user may have come back
            // since the marker was read.
            clearstatcache(true, $marker);
            if ((@filemtime($marker) ?: 0) >= $cutoff) {
                $stats['purged']--;
                $stats['active']++;
                continue;
            }
            foreach (CLIENT_ID_TOKEN_PROVIDERS as $prov) {
                $f = client_token_path_raw($prov, $id);
                if (!is_file($f)) continue;
                if (@unlink($f)) {
                    $removed[] = $prov;
                    $stats['files']++;
                    // Own event name: a mass purge must not read as a delete spike.
                    audit_token_event('idle_purge', $prov, $id, 'ok');
                } else {
                    $failed[] = $prov;
                }
            }
        } finally {
            client_id_unlock_files($azLocks);
        }
        // Keep the marker when a delete failed, so tomorrow's run tries again
        // instead of granting the leftover tokens another 30 days.
        if (!$failed) @unlink($marker);
        if ($failed) $stats['errors']++;
        _pb_write_api_log('token_idle_purge', [
            'client_id_hash' => substr(hash('sha256', $id), 0, 12),
            'idle_days'      => (int)floor(($now - $m) / 86400),
            'providers'      => $removed,
            'failed'         => $failed,
        ]);
    }

    // Markers left by browsers that disconnected everything (no tokens now).
    foreach (glob(tokens_base_dir() . '/last_used/*') ?: [] as $marker) {
        $id = basename($marker);
        if (isset($ids[$id])) continue;
        if ((@filemtime($marker) ?: $now) < $cutoff) {
            $stats['stale_markers']++;
            if (!$dryRun) @unlink($marker);
        }
    }
    return $stats;
}

/**
 * Move one provider's token file from $old to $new. If both exist, the newer
 * file wins (a tie keeps the old one: it can only be there because a write
 * landed after the move). Returns true when a file ended up at $new.
 */
function client_id_move_token_file(string $provider, string $old, string $new): bool
{
    $from = client_token_path_raw($provider, $old);
    $to   = client_token_path_raw($provider, $new);
    clearstatcache(true, $from);
    clearstatcache(true, $to);
    if (!is_file($from)) return is_file($to);
    if (is_file($to) && filemtime($to) > filemtime($from)) {
        @unlink($from);
        return true;
    }
    if (!@rename($from, $to)) return false;
    @chmod($to, 0600);
    return true;
}

/**
 * Open and exclusively lock "<token file>.lock" for each id (the lock name
 * az_with_token_lock() uses); returns the handles, in order.
 */
function client_id_lock_files(string $provider, array $ids): array
{
    $handles = [];
    foreach ($ids as $id) {
        $old = umask(0077);
        $fh = @fopen(client_token_path_raw($provider, $id) . '.lock', 'c');
        umask($old);
        if ($fh !== false && flock($fh, LOCK_EX)) $handles[] = $fh;
        elseif ($fh !== false) fclose($fh);
    }
    return $handles;
}

function client_id_unlock_files(array $handles): void
{
    foreach ($handles as $fh) { flock($fh, LOCK_UN); fclose($fh); }
}

/** Remove $client_id from the client index and its member's client_ids. */
function client_id_unlink_member(string $client_id): void
{
    $memberUserId = load_client_index()[$client_id] ?? null;
    $path = client_index_file_path();
    $fh = @fopen($path, 'c+');
    if ($fh !== false && flock($fh, LOCK_EX)) {
        $raw = stream_get_contents($fh);
        $idx = ($raw !== false && $raw !== '') ? json_decode($raw, true) : [];
        if (is_array($idx) && isset($idx[$client_id])) {
            unset($idx[$client_id]);
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($idx, JSON_PRETTY_PRINT));
            fflush($fh);
        }
        flock($fh, LOCK_UN);
    }
    if ($fh !== false) fclose($fh);
    if ($memberUserId) {
        $settings = load_user_settings($memberUserId);
        if (is_array($settings) && is_array($settings['client_ids'] ?? null)) {
            $settings['client_ids'] = array_values(array_diff($settings['client_ids'], [$client_id]));
            save_user_settings($memberUserId, $settings);
        }
    }
}

/** Revoke $client_id: wipe its tokens, drop its member link, refuse it at the API. */
function client_id_revoke(string $client_id, string $why): void
{
    // Record first (from here client_token_path() sends any write nowhere),
    // under the AgencyZoom lock so a refresh in flight finishes before the wipe.
    $azLocks = client_id_lock_files('agencyzoom', [$client_id]);
    try {
        atomic_write_json(client_id_forward_path($client_id), [
            'revoked' => true, 'revoked_at' => date('c'), 'why' => $why,
        ]);
    } finally {
        client_id_unlock_files($azLocks);
    }
    foreach (CLIENT_ID_TOKEN_PROVIDERS as $prov) {
        $f = client_token_path_raw($prov, $client_id);
        if (is_file($f)) {
            @unlink($f);
            audit_token_event('rotate_wipe', $prov, $client_id, 'ok');
        }
    }
    client_id_unlink_member($client_id);
}

/** Move every token file and link the member. Returns the failed providers. */
function client_id_finish_rotation(string $old, string $new, array &$moved): array
{
    $failed = [];
    foreach (CLIENT_ID_TOKEN_PROVIDERS as $prov) {
        if (!is_file(client_token_path_raw($prov, $old))) continue;
        if (client_id_move_token_file($prov, $old, $new)) {
            if (!in_array($prov, $moved, true)) {
                $moved[] = $prov;
                // Own event names, not write/delete: a release day of rotations
                // must not trip the dashboard's delete-spike anomaly.
                audit_token_event('rotate_from', $prov, $old, 'ok');
                audit_token_event('rotate_to', $prov, $new, 'ok');
            }
        } else {
            $failed[] = $prov;
        }
    }

    $idx = load_client_index();
    $memberUserId = isset($idx[$old]) && $idx[$old] !== '' ? (string)$idx[$old] : resolve_member_user_id_for_client($old);
    if ($memberUserId) {
        $settings = load_user_settings($memberUserId);
        if (is_array($settings)) {
            $ids = is_array($settings['client_ids'] ?? null) ? $settings['client_ids'] : [];
            if (!in_array($new, $ids, true)) {
                $ids[] = $new;
                $settings['client_ids'] = array_values($ids);
                $settings['updated_at'] = date('c');
                save_user_settings($memberUserId, $settings);
            }
        }
        update_client_index($new, $memberUserId);
    }
    return $failed;
}

/**
 * Move the files (two passes: the second catches a write that resolved the
 * old path just before the forward record existed) while holding the
 * AgencyZoom token lock under both names, then retire the old id.
 */
function client_id_move_and_retire(string $old, string $new, array $rec, array $azLocks): array
{
    try {
        $moved = [];
        client_id_finish_rotation($old, $new, $moved);
        $failed = client_id_finish_rotation($old, $new, $moved);
    } finally {
        client_id_unlock_files($azLocks);
    }
    if ($failed) return ['status' => 'incomplete', 'moved' => $moved, 'failed' => $failed];
    atomic_write_json(client_id_forward_path($old), array_merge($rec, ['complete' => true, 'completed_at' => date('c')]));
    return ['status' => 'rotated', 'moved' => $moved, 'failed' => []];
}

/**
 * Rotate $old to $new. $new is generated by the extension (crypto.randomUUID)
 * so a retried request is idempotent without the server ever revealing a new
 * id to someone who only holds the old one.
 *
 * Returns ['status' => 'rotated'|'already'|'incomplete'|'conflict'|'new_in_use'|'invalid'|'busy'|'error',
 *          'moved' => [provider, ...], 'failed' => [provider, ...]]
 */
function rotate_client_id(string $old, string $new): array
{
    $old = normalize_client_id($old) ?? '';
    if ($old === ''
        || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $new)
        || $old === $new) {
        return ['status' => 'invalid', 'moved' => [], 'failed' => []];
    }

    $dir = tokens_base_dir() . '/rotated';
    ensure_dir_secure($dir);
    $lock = @fopen($dir . '/.lock', 'c');
    if ($lock === false) return ['status' => 'error', 'moved' => [], 'failed' => []];
    // Never queue a worker behind a flood: give up after ~3 s.
    $locked = false;
    for ($i = 0; $i < 30 && !($locked = flock($lock, LOCK_EX | LOCK_NB)); $i++) usleep(100000);
    if (!$locked) {
        fclose($lock);
        return ['status' => 'busy', 'moved' => [], 'failed' => []];
    }

    try {
        $rec = client_id_forward_record($old);
        if ($rec !== null && !empty($rec['revoked'])) {
            return ['status' => 'conflict', 'moved' => [], 'failed' => []];
        }
        if ($rec !== null) {
            if ($rec['to'] === $new && empty($rec['contested'])) {
                if (!empty($rec['complete'])) return ['status' => 'already', 'moved' => [], 'failed' => []];
                // An earlier attempt stopped partway: finish it.
                $azLocks = client_id_lock_files('agencyzoom', [$old, $new]);
                return client_id_move_and_retire($old, $new, $rec, $azLocks);
            }
            // Two different rotations of one old id: one caller held a copy it
            // shouldn't have, and we can't tell which. Revoke the id it was
            // first moved to, so neither side keeps the tokens. Revoke BEFORE
            // marking contested, and re-check on every conflict, so a failed
            // revoke is retried rather than skipped.
            // Follow the whole chain from the first target (A->B->C...): every
            // id on it is revoked, or a second hop would keep the tokens.
            $target = $rec['to'];
            for ($hop = 0; $hop < 5 && $target !== null && $target !== $old && $target !== $new; $hop++) {
                $trec = client_id_forward_record($target);
                if ($trec !== null && !empty($trec['revoked'])) break;
                $next = $trec['to'] ?? null; // read before the revoke overwrites it
                client_id_revoke($target, 'contested_rotation');
                $target = $next;
            }
            if (empty($rec['contested'])) {
                $rec['contested'] = true;
                $rec['contested_at'] = date('c');
                atomic_write_json(client_id_forward_path($old), $rec);
            }
            return ['status' => 'conflict', 'moved' => [], 'failed' => []];
        }

        // The new id must be unused: no record, no tokens, no profile link.
        $idx = load_client_index();
        if (client_id_forward_record($new) !== null || isset($idx[$new])) {
            return ['status' => 'new_in_use', 'moved' => [], 'failed' => []];
        }
        $hasData = isset($idx[$old]);
        foreach (CLIENT_ID_TOKEN_PROVIDERS as $prov) {
            if (is_file(client_token_path_raw($prov, $new))) {
                return ['status' => 'new_in_use', 'moved' => [], 'failed' => []];
            }
            $hasData = $hasData || is_file(client_token_path_raw($prov, $old));
        }
        // Nothing stored for the old id: nothing to protect, and no record
        // (an unauthenticated caller can't fill rotated/ with junk).
        if (!$hasData) return ['status' => 'rotated', 'moved' => [], 'failed' => []];

        // AgencyZoom refresh tokens are single-use. Take its token lock under
        // both names BEFORE the forward record exists: a refresh already in
        // flight on the old id finishes first, and nobody can start one on
        // either name until the file has moved.
        $azLocks = client_id_lock_files('agencyzoom', [$old, $new]);

        // Forward record (not yet complete: the old id still authenticates
        // until every file has moved). From here every *_token_path() write
        // for the old id lands on the new one.
        $rec = ['to' => $new, 'rotated_at' => date('c'), 'complete' => false];
        try {
            atomic_write_json(client_id_forward_path($old), $rec);
        } catch (\Throwable $e) {
            client_id_unlock_files($azLocks);
            throw $e;
        }
        return client_id_move_and_retire($old, $new, $rec, $azLocks);
    } catch (\Throwable $e) {
        return ['status' => 'error', 'moved' => [], 'failed' => [], 'error' => get_class($e)];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * PB token file path.
 */
function pb_token_path(string $client_id): string
{
    return client_token_path('pb', $client_id);
}

/**
 * HubSpot token file path.
 */
function hs_token_path(string $client_id): string
{
    return client_token_path('hubspot', $client_id);
}

// -------------------------------------------------------------------------
// Token audit log
//
// Every token read/write/delete logs a structured event to a SEPARATE log
// file (not api.log) so we can keep it on a different retention schedule.
// Token VALUES are never logged — only the event metadata. The client_id is
// hashed before logging so the log itself isn't a customer-identifier index.
//
// The dashboard at /metrics/crm_usage_dashboard.php reads this file to
// surface a 24-hour Token Security section + anomaly detection. See
// SECURITY.md for the full security model.
// -------------------------------------------------------------------------

/**
 * Return the path to the token-audit log file, next to api.log but separate
 * so its retention (365 days) can differ.
 */
function audit_token_log_path(): string
{
    return pb_log_dir() . '/token-audit.log';
}

/**
 * Log a token event.
 *
 * @param string $event   One of 'read', 'write', 'delete'.
 * @param string $provider One of 'pb', 'hubspot', 'close', 'apollo'.
 * @param string $client_id Customer client_id — will be hashed before logging.
 * @param string $result  'ok' (success), 'missing' (file not found), 'error' (parse/IO failure).
 */
function audit_token_event(string $event, string $provider, string $client_id, string $result = 'ok'): void
{
    $record = [
        't'    => date('c'),
        'evt'  => $event,
        'prov' => $provider,
        'cid'  => substr(hash('sha256', (string)$client_id), 0, 12),
        'ep'   => basename($_SERVER['SCRIPT_FILENAME'] ?? 'cli', '.php'),
        'ip'   => $_SERVER['REMOTE_ADDR'] ?? '',
        'res'  => $result,
    ];
    @file_put_contents(
        audit_token_log_path(),
        json_encode($record) . "\n",
        FILE_APPEND | LOCK_EX
    );
}

// -------------------------
// PhoneBurner PAT helpers
// -------------------------

function save_pb_token($client_id, $pat)
{
    $client_id = (string)$client_id;
    $path = pb_token_path($client_id);

    $data = [
        'pat'      => $pat,
        'saved_at' => date('c'),
    ];

    atomic_write_json($path, $data);
    audit_token_event('write', 'pb', $client_id, 'ok');
}

function load_pb_token($client_id)
{
    $client_id = (string)$client_id;
    $path = pb_token_path($client_id);

    if (!is_file($path)) {
        audit_token_event('read', 'pb', $client_id, 'missing');
        return null;
    }

    $data = json_decode(@file_get_contents($path), true);
    $pat = is_array($data) ? ($data['pat'] ?? null) : null;
    audit_token_event('read', 'pb', $client_id, $pat ? 'ok' : 'error');
    return $pat;
}

function clear_pb_token($client_id)
{
    $client_id = (string)$client_id;
    $path = pb_token_path($client_id);

    $existed = is_file($path);
    if ($existed) {
        @unlink($path);
    }
    audit_token_event('delete', 'pb', $client_id, $existed ? 'ok' : 'missing');
}

// -------------------------------------------------------------------------
// HubSpot token helpers (per client_id)
// -------------------------------------------------------------------------

function save_hs_tokens($client_id, array $tokens)
{
    $client_id = (string)$client_id;
    $path = hs_token_path($client_id);

    $tokens['saved_at'] = date('c');
    atomic_write_json($path, $tokens);
    audit_token_event('write', 'hubspot', $client_id, 'ok');
}

function load_hs_tokens($client_id)
{
    $client_id = (string)$client_id;
    $path = hs_token_path($client_id);

    if (!is_file($path)) {
        audit_token_event('read', 'hubspot', $client_id, 'missing');
        return null;
    }

    $data = json_decode(@file_get_contents($path), true);
    $result = is_array($data) ? $data : null;
    audit_token_event('read', 'hubspot', $client_id, $result ? 'ok' : 'error');
    return $result;
}

function clear_hs_tokens($client_id)
{
    $client_id = (string)$client_id;
    $path = hs_token_path($client_id);

    $existed = is_file($path);
    if ($existed) {
        @unlink($path);
    }
    audit_token_event('delete', 'hubspot', $client_id, $existed ? 'ok' : 'missing');
}

// -------------------------------------------------------------------------
// Close token helpers (per client_id)
// -------------------------------------------------------------------------

function close_token_path(string $client_id): string
{
    return client_token_path('close', $client_id);
}

function save_close_tokens($client_id, array $tokens)
{
    $client_id = (string)$client_id;
    $path = close_token_path($client_id);

    $tokens['saved_at'] = date('c');
    atomic_write_json($path, $tokens);
    audit_token_event('write', 'close', $client_id, 'ok');
}

function load_close_tokens($client_id)
{
    $client_id = (string)$client_id;
    $path = close_token_path($client_id);

    if (!is_file($path)) {
        audit_token_event('read', 'close', $client_id, 'missing');
        return null;
    }

    $data = json_decode(@file_get_contents($path), true);
    $result = is_array($data) ? $data : null;
    audit_token_event('read', 'close', $client_id, $result ? 'ok' : 'error');
    return $result;
}

function clear_close_tokens($client_id)
{
    $client_id = (string)$client_id;
    $path = close_token_path($client_id);

    $existed = is_file($path);
    if ($existed) {
        @unlink($path);
    }
    audit_token_event('delete', 'close', $client_id, $existed ? 'ok' : 'missing');
}



// -------------------------------------------------------------------------
// Apollo token helpers (per client_id)
// -------------------------------------------------------------------------

function apollo_token_path(string $client_id): string
{
    return client_token_path('apollo', $client_id);
}

function save_apollo_tokens($client_id, array $tokens)
{
    $client_id = (string)$client_id;
    $path = apollo_token_path($client_id);

    $tokens['saved_at'] = date('c');
    atomic_write_json($path, $tokens);
    audit_token_event('write', 'apollo', $client_id, 'ok');
}

function load_apollo_tokens($client_id)
{
    $client_id = (string)$client_id;
    $path = apollo_token_path($client_id);

    if (!is_file($path)) {
        audit_token_event('read', 'apollo', $client_id, 'missing');
        return null;
    }

    $data = json_decode(@file_get_contents($path), true);
    $result = is_array($data) ? $data : null;
    audit_token_event('read', 'apollo', $client_id, $result ? 'ok' : 'error');
    return $result;
}

function clear_apollo_tokens($client_id)
{
    $client_id = (string)$client_id;
    $path = apollo_token_path($client_id);

    $existed = is_file($path);
    if ($existed) {
        @unlink($path);
    }
    audit_token_event('delete', 'apollo', $client_id, $existed ? 'ok' : 'missing');
}


// -------------------------------------------------------------------------
// Forth CRM token helpers (per client_id)
//
// Forth auth model (differs from OAuth providers above): the customer mints a
// durable API credential pair in Forth (User Type = Service) — a `client_id`
// (Key ID) + `client_secret` (Secret). Those are exchanged at
// POST https://api.forthcrm.com/v1/auth/token for a short-lived `api_key`
// access token (10-day TTL, `expires_in` = 864000s) that is sent as the
// `Api-Key:` request header on every other call. There is NO refresh_token —
// re-minting just re-posts the durable client_id/client_secret. So the token
// file persists BOTH the durable creds and the cached api_key:
//   { client_id, client_secret, api_key, created_at, expires_at, saved_at }
// -------------------------------------------------------------------------

function forth_token_path(string $client_id): string
{
    return client_token_path('forth', $client_id);
}

function save_forth_tokens($client_id, array $tokens)
{
    $client_id = (string)$client_id;
    $path = forth_token_path($client_id);

    $tokens['saved_at'] = date('c');
    atomic_write_json($path, $tokens);
    audit_token_event('write', 'forth', $client_id, 'ok');
}

function load_forth_tokens($client_id)
{
    $client_id = (string)$client_id;
    $path = forth_token_path($client_id);

    if (!is_file($path)) {
        audit_token_event('read', 'forth', $client_id, 'missing');
        return null;
    }

    $data = json_decode(@file_get_contents($path), true);
    $result = is_array($data) ? $data : null;
    audit_token_event('read', 'forth', $client_id, $result ? 'ok' : 'error');
    return $result;
}

function clear_forth_tokens($client_id)
{
    $client_id = (string)$client_id;
    $path = forth_token_path($client_id);

    $existed = is_file($path);
    if ($existed) {
        @unlink($path);
    }
    audit_token_event('delete', 'forth', $client_id, $existed ? 'ok' : 'missing');
}

// -------------------------------------------------------------------------
// Leap CRM token helpers (per client_id) — GH #292
//
// Leap (leaptodigital.com, formerly JobProgress) auth model: an admin
// generates a long-lived bearer token in Leap under Settings > Developer and
// pastes it into the extension. There is no OAuth, no refresh and no secret
// exchange: the pasted token IS the access token, sent as
// `Authorization: Bearer <token>` to https://api.jobprogress.com/api/v3/.
// save_credentials.php checks its shape, validates it against Leap
// (GET /workflow/stages) and saves:
//   { api_key, created_at, saved_at }
// -------------------------------------------------------------------------

function leapcrm_token_path(string $client_id): string
{
    return client_token_path('leapcrm', $client_id);
}

function save_leapcrm_tokens($client_id, array $tokens)
{
    $client_id = (string)$client_id;
    $path = leapcrm_token_path($client_id);

    $tokens['saved_at'] = date('c');
    atomic_write_json($path, $tokens);
    audit_token_event('write', 'leapcrm', $client_id, 'ok');
}

function load_leapcrm_tokens($client_id)
{
    $client_id = (string)$client_id;
    $path = leapcrm_token_path($client_id);

    if (!is_file($path)) {
        audit_token_event('read', 'leapcrm', $client_id, 'missing');
        return null;
    }

    $data = json_decode(@file_get_contents($path), true);
    $result = is_array($data) ? $data : null;
    audit_token_event('read', 'leapcrm', $client_id, $result ? 'ok' : 'error');
    return $result;
}

function clear_leapcrm_tokens($client_id)
{
    $client_id = (string)$client_id;
    $path = leapcrm_token_path($client_id);

    $existed = is_file($path);
    if ($existed) {
        @unlink($path);
    }
    audit_token_event('delete', 'leapcrm', $client_id, $existed ? 'ok' : 'missing');
}

// -------------------------------------------------------------------------
// AgencyZoom token helpers (per client_id)
//
// AgencyZoom has no OAuth app program. The rep types their AgencyZoom email +
// password ONCE; save_credentials.php exchanges them at POST /v1/api/auth/login
// (version 2) and we persist ONLY the resulting tokens, never the password:
//   { jwt, refresh_token, expires_at, refresh_expires_at, user_id,
//     assignee_id, needs_reconnect, created_at, saved_at }
// The jwt lives 24h; the refresh token lives 7 days and ROTATES on every use
// (the old one is rejected), so refreshes run under a per-client lock and a
// daily cron keeps the window from lapsing. See agencyzoom_helpers.php.
// -------------------------------------------------------------------------

function agencyzoom_token_path(string $client_id): string
{
    return client_token_path('agencyzoom', $client_id);
}

function save_agencyzoom_tokens($client_id, array $tokens)
{
    $client_id = (string)$client_id;
    $path = agencyzoom_token_path($client_id);

    $tokens['saved_at'] = date('c');
    atomic_write_json($path, $tokens);
    audit_token_event('write', 'agencyzoom', $client_id, 'ok');
}

function load_agencyzoom_tokens($client_id)
{
    $client_id = (string)$client_id;
    $path = agencyzoom_token_path($client_id);

    if (!is_file($path)) {
        audit_token_event('read', 'agencyzoom', $client_id, 'missing');
        return null;
    }

    $data = json_decode(@file_get_contents($path), true);
    $result = is_array($data) ? $data : null;
    audit_token_event('read', 'agencyzoom', $client_id, $result ? 'ok' : 'error');
    return $result;
}

function clear_agencyzoom_tokens($client_id)
{
    $client_id = (string)$client_id;
    $path = agencyzoom_token_path($client_id);

    $existed = is_file($path);
    if ($existed) {
        @unlink($path);
    }
    audit_token_event('delete', 'agencyzoom', $client_id, $existed ? 'ok' : 'missing');
}

// -------------------------------------------------------------------------
// CINC token helpers (per CINC SITE, not per client_id) — GH #307
//
// Only a broker or site owner can authorize CINC's API, and their token covers
// the whole site, so there is ONE connection per site, shared by its agents.
// The file is keyed by cinc_site_key(host), where host comes from CINC's own
// GET site/me (never from the extension), so nobody can file a token under
// another brokerage's site. Shape:
//   { access_token, refresh_token, expires_at, scope, site_host,
//     connected_by: { member_user_id, client_id_hash, agent_id, roles },
//     needs_reconnect, created_at, refreshed_at, saved_at }
// The refresh token can rotate and the token is shared, so every write runs
// under cinc_with_site_lock() (api/crm/cinc/cinc_helpers.php).
// -------------------------------------------------------------------------

/**
 * Canonical CINC site host: lowercase, no scheme/port/path/trailing dot, and no
 * leading "www." (so "www.brokerage.com" from the page and "brokerage.com" from
 * the API are the same site). Accepts a bare host or a URL with or without a
 * scheme ("test.com/dashboard/spa#leads/..." is how CINC returns info.url).
 * Returns null when it isn't a plausible hostname.
 */
function cinc_normalize_host($value): ?string
{
    if (!is_string($value)) return null;
    $h = strtolower(trim($value));
    $h = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $h);
    $h = preg_split('#[/?\#]#', $h, 2)[0];
    $h = preg_replace('/:\d+$/', '', $h);
    $h = rtrim($h, '.');
    if (strpos($h, 'www.') === 0) $h = substr($h, 4);
    if (strlen($h) < 4 || strlen($h) > 253) return null;
    if (!preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/', $h)) return null;
    return $h;
}

/** File key for a CINC site: a hash of the canonical host (never the raw host). */
function cinc_site_key(string $canonicalHost): string
{
    return substr(hash('sha256', 'cinc|' . $canonicalHost), 0, 40);
}

function cinc_site_token_path(string $siteKey): string
{
    if (!preg_match('/^[a-f0-9]{40}$/', $siteKey)) {
        throw new InvalidArgumentException('Invalid CINC site key');
    }
    $dir = tokens_base_dir() . '/cinc';
    ensure_dir_secure($dir);
    return $dir . '/site_' . $siteKey . '.json';
}

function save_cinc_site_tokens(string $siteKey, array $tokens)
{
    $path = cinc_site_token_path($siteKey);

    $tokens['saved_at'] = date('c');
    atomic_write_json($path, $tokens);
    audit_token_event('write', 'cinc', 'site_' . $siteKey, 'ok');
}

function load_cinc_site_tokens(string $siteKey)
{
    $path = cinc_site_token_path($siteKey);

    if (!is_file($path)) {
        audit_token_event('read', 'cinc', 'site_' . $siteKey, 'missing');
        return null;
    }

    $data = json_decode(@file_get_contents($path), true);
    $result = is_array($data) ? $data : null;
    audit_token_event('read', 'cinc', 'site_' . $siteKey, $result ? 'ok' : 'error');
    return $result;
}

function clear_cinc_site_tokens(string $siteKey)
{
    $path = cinc_site_token_path($siteKey);

    $existed = is_file($path);
    if ($existed) {
        @unlink($path);
    }
    audit_token_event('delete', 'cinc', 'site_' . $siteKey, $existed ? 'ok' : 'missing');
}

// -------------------------------------------------------------------------
// PhoneBurner contact address (shared by all L3 providers)
// -------------------------------------------------------------------------

/**
 * Map a provider-normalized address to PhoneBurner's /dialsession contact
 * address keys. Each L3 normalizer returns an `address` array that contains
 * ONLY the parts the CRM actually returned — any of
 * address1, address2, city, state, zip, country — with the raw value (null
 * and '' both mean "the CRM has this field and it's blank"). Every launch
 * path merges this function's output into the PB contact.
 *
 * Why presence matters: when PB matches an existing record (external CRM ID /
 * lead_id) it applies each key as `$params[key] ?? existing` — a key we SEND
 * overwrites, even when empty; a key we OMIT is left alone. So:
 *   - Field returned by the CRM (blank or not) → sent, so the CRM wins and a
 *     field cleared in the CRM clears in PB.
 *   - Field the CRM doesn't model or didn't return (HubSpot contacts have no
 *     address2; Apollo task payloads are partial) → omitted, so we never wipe
 *     PB data the CRM can't speak for. `state_other` is never sent.
 *   - No non-empty part at all → send nothing, so an address someone typed
 *     into PB isn't wiped by an empty CRM record.
 *
 * State: PB displays a full name only for 2-letter codes, so US state names
 * are normalized to their code ("California" → "CA") when the country is US
 * or unknown; otherwise it passes through. Country: common US spellings
 * become "US"; others pass through (PB falls back to the stored text).
 */
function pb_address_fields($addr): array {
  if (!is_array($addr)) return [];

  $clean = static function ($v): string {
    if (!is_scalar($v)) return '';
    $s = trim(preg_replace('/\s+/', ' ', (string)$v));
    // PB's user_address columns are varchar(255).
    return function_exists('mb_substr') ? mb_substr($s, 0, 255) : substr($s, 0, 255);
  };

  $out = [];
  foreach (['address1', 'address2', 'city', 'state', 'zip', 'country'] as $k) {
    if (!array_key_exists($k, $addr)) continue;
    $v = $addr[$k];
    // An object/array/bool isn't an address value we understand — skip it
    // rather than send '' (which would clear PB). null means "blank".
    if ($v !== null && (is_bool($v) || !is_scalar($v))) continue;
    $out[$k] = $clean($v);
  }
  if (isset($out['country'])) $out['country'] = pb_normalize_country($out['country']);
  if (isset($out['state']) && (($out['country'] ?? '') === '' || $out['country'] === 'US')) {
    $out['state'] = pb_normalize_us_state($out['state']);
  }

  foreach ($out as $v) {
    if ($v !== '') return $out;
  }
  return [];
}

/**
 * Number of PB contacts that carry any address key — logged as `addr_sent` on
 * every L3 launch so "addresses silently stopped flowing" (a renamed CRM
 * field, a wrong guess) shows up in api.log. The key name deliberately avoids
 * the substring "address", which redact_pii_recursive collapses.
 */
function pb_count_contacts_with_addr(array $pbContacts): int {
  $n = 0;
  foreach ($pbContacts as $pc) {
    if (!is_array($pc)) continue;
    foreach (['address1', 'address2', 'city', 'state', 'zip', 'country'] as $k) {
      if (array_key_exists($k, $pc)) { $n++; break; }
    }
  }
  return $n;
}

/**
 * "California" / "california" / "CA" → "CA". Unrecognized values (non-US
 * regions, typos) are returned unchanged.
 */
function pb_normalize_us_state(string $state): string {
  static $codes = null;
  if ($codes === null) {
    $codes = [
      'alabama' => 'AL', 'alaska' => 'AK', 'arizona' => 'AZ', 'arkansas' => 'AR',
      'california' => 'CA', 'colorado' => 'CO', 'connecticut' => 'CT', 'delaware' => 'DE',
      'district of columbia' => 'DC', 'florida' => 'FL', 'georgia' => 'GA', 'hawaii' => 'HI',
      'idaho' => 'ID', 'illinois' => 'IL', 'indiana' => 'IN', 'iowa' => 'IA',
      'kansas' => 'KS', 'kentucky' => 'KY', 'louisiana' => 'LA', 'maine' => 'ME',
      'maryland' => 'MD', 'massachusetts' => 'MA', 'michigan' => 'MI', 'minnesota' => 'MN',
      'mississippi' => 'MS', 'missouri' => 'MO', 'montana' => 'MT', 'nebraska' => 'NE',
      'nevada' => 'NV', 'new hampshire' => 'NH', 'new jersey' => 'NJ', 'new mexico' => 'NM',
      'new york' => 'NY', 'north carolina' => 'NC', 'north dakota' => 'ND', 'ohio' => 'OH',
      'oklahoma' => 'OK', 'oregon' => 'OR', 'pennsylvania' => 'PA', 'rhode island' => 'RI',
      'south carolina' => 'SC', 'south dakota' => 'SD', 'tennessee' => 'TN', 'texas' => 'TX',
      'utah' => 'UT', 'vermont' => 'VT', 'virginia' => 'VA', 'washington' => 'WA',
      'west virginia' => 'WV', 'wisconsin' => 'WI', 'wyoming' => 'WY',
      'puerto rico' => 'PR', 'guam' => 'GU', 'u.s. virgin islands' => 'VI',
      'virgin islands' => 'VI', 'american samoa' => 'AS', 'northern mariana islands' => 'MP',
    ];
  }
  if ($state === '') return '';
  $key = strtolower($state);
  if (isset($codes[$key])) return $codes[$key];
  if (strlen($state) === 2 && in_array(strtoupper($state), $codes, true)) return strtoupper($state);
  return $state;
}

/**
 * Common US spellings → "US"; everything else unchanged.
 */
function pb_normalize_country(string $country): string {
  $key = strtolower(str_replace('.', '', $country));
  if (in_array($key, ['us', 'usa', 'united states', 'united states of america'], true)) return 'US';
  return $country;
}


// -------------------------------------------------------------------------
// PhoneBurner API: create dial session (shared by all L3 providers)
// -------------------------------------------------------------------------

function pb_call_dialsession($pat, array $payload) {
  // PB's /dialsession intake iterates contacts sequentially with per-contact
  // duplicate checks + Doctrine flush (see salt/classes/Controller/Rest/1/
  // Resource/Contacts.php::postMultipleContacts). For 500-contact payloads on
  // accounts with large existing contact databases this legitimately takes
  // 25-45s. Salt has no server-side timeout and their own sample client uses
  // 30s. We give it 60s of headroom — the extension shows progress messaging
  // during the wait so it doesn't look like a hang.
  //
  // Belt-and-suspenders: bump PHP's max_execution_time so a 60s curl wait
  // doesn't get killed by a stock php.ini default of 30s. Only bumps when
  // the current limit is strictly between 0 and 90 — set_time_limit RESETS
  // the timer (not max()), so we mustn't call it when we'd shrink a higher
  // existing allowance or downgrade "unlimited" (0) to 90. @-suppressed so
  // hardened setups that disable set_time_limit fail silently rather than
  // erroring out (curl still runs, just capped by whatever ini returns).
  $currentLimit = (int)ini_get('max_execution_time');
  if ($currentLimit > 0 && $currentLimit < 90) {
    @set_time_limit(90);
  }

  if (function_exists('pb_api_call')) {
    return pb_api_call($pat, 'POST', '/dialsession', $payload, 60);
  }
  if (function_exists('pb_api')) {
    $resp = pb_api($pat, 'POST', '/dialsession', $payload);
    return [['http_code' => is_array($resp) && isset($resp['_http_code']) ? (int)$resp['_http_code'] : 200], $resp];
  }
  api_error('PhoneBurner API helper not found (pb_api_call/pb_api)', 'server_error', 500);
}

/**
 * Scrub OAuth-style token patterns from a text string. Belt-and-suspenders
 * used at any boundary where provider response text may reach a customer's
 * popup, a support ticket screenshot, or a log file. Two patterns:
 *
 *   1. JSON-string form: `"access_token":"..."` → `"access_token":"[REDACTED]"`
 *   2. Bearer / query-string form: `Bearer XXX`, `access_token=XXX` → `[REDACTED_TOKEN]`
 *
 * See LESSONS.md 2026-08-03 — a fifth adversarial-review round found that
 * scrubbing only inside describe_api_failure missed sibling paths in
 * apollo_helpers.php and close_call_logger.php that also surfaced raw
 * provider text. Factoring out this helper prevents the next drift.
 */
function _pb_scrub_tokens(string $text): string {
    if ($text === '') return '';
    $text = preg_replace(
        '/"(access_token|refresh_token|refreshToken|id_token|token|jwt|api_key|client_secret)"\s*:\s*"[^"]*"/i',
        '"$1":"[REDACTED]"',
        $text
    );
    // Bare JWTs (header.payload.signature, header always starts "eyJ"), e.g.
    // AgencyZoom's jwt/refreshToken echoed outside a JSON key we recognize.
    $text = preg_replace('/eyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}/', '[REDACTED_JWT]', $text);
    $text = preg_replace(
        '/(?:Bearer\s+|access_token=|refresh_token=|api_key=)[A-Za-z0-9._~+\/=-]{20,}/i',
        '[REDACTED_TOKEN]',
        $text
    );
    return $text;
}

/**
 * Build a structured description of a failed external API call so callers can
 * log/surface it consistently. Pure function — no side effects.
 *
 * REQUIRED for every external API call site (PB, HubSpot, Close, Apollo, OAuth
 * exchanges, token refreshes) — see CRMS.md "Error handling requirements" and
 * CLAUDE.md Security Checklist. The point is that when an integration fails,
 * "what did the provider actually say?" must always be captured — not just the
 * HTTP code. See LESSONS.md 2026-07-27 for the customer report (Kimberly /
 * Supervest) where the diagnostic gap cost us a triage cycle.
 *
 * $info: curl_getinfo output augmented with 'raw_body' + optionally 'curl_error'.
 * $decoded: JSON-decoded body if it parsed, or null.
 *
 * Returns:
 *   [
 *     'status'       => int HTTP code,
 *     'message'      => string provider's own error message (from common shapes),
 *     'response'     => array PII-redacted decoded body, or null if unparseable,
 *     'body_snippet' => string first 500 chars of raw body, WITH OAuth token
 *                       patterns scrubbed (only populated when decode failed),
 *     'curl_error'   => string network-level error, if any,
 *   ]
 */
function describe_api_failure(?array $info, $decoded): array {
    $info = $info ?: [];
    $rawStr = (string)($info['raw_body'] ?? '');
    $bodySnippet = $rawStr !== '' ? substr($rawStr, 0, 500) : '';

    // Belt-and-suspenders scrub of OAuth/API-key patterns in the raw snippet.
    // redact_pii_recursive() only sees keys after JSON decode; when decode
    // FAILS (BOM prefix, HTML wrapper, mid-stream truncation on a CDN), the
    // raw string reaches Loggly. If a 200-OK-with-tokens body happens to fail
    // decode, we don't want the tokens on disk. See _pb_scrub_tokens above.
    $bodySnippet = _pb_scrub_tokens($bodySnippet);

    // Provider error text — try common shapes in order of specificity.
    //   {"error":{"message":"..."}}                 — some HubSpot endpoints
    //   {"error_description":"..."}                 — OAuth 2.0 spec (HS/Close/Apollo OAuth)
    //   {"message":"..."}                           — HubSpot general
    //   {"error":"..."}                             — Close, some OAuth error responses
    //   {"debug_codes":[{"reason":"..."}]}          — PhoneBurner API (see LESSONS.md 2026-08-02)
    // Trimmed to 200 chars + control chars stripped before surfacing back to
    // the customer's popup via api_error extras — provider text is untrusted.
    $message = '';
    if (is_array($decoded)) {
        $message = (string)(
            $decoded['error']['message']
            ?? $decoded['error_description']
            ?? $decoded['message']
            ?? (is_string($decoded['error'] ?? null) ? $decoded['error'] : '')
            ?? ''
        );
        // PhoneBurner shape: {"status":"error","debug_codes":[{"code":N,"reason":"..."}]}
        // Only checked if nothing above matched — belt-and-suspenders for other
        // providers that might use `debug_codes` differently.
        if ($message === '' && isset($decoded['debug_codes'][0]['reason'])) {
            $message = (string)$decoded['debug_codes'][0]['reason'];
        }
    }
    if ($message !== '') {
        // Scrub OAuth token patterns before the message reaches the customer's
        // popup (via api_error extras -> getErrorMessage) or Loggly. Providers
        // occasionally echo tokens in error text ("Invalid token: pat-na1-XXXX...").
        // See _pb_scrub_tokens above and LESSONS.md 2026-08-03.
        $message = _pb_scrub_tokens($message);
        $message = preg_replace('/[\x00-\x1F\x7F]/', ' ', $message);
        if (strlen($message) > 200) {
            $message = substr($message, 0, 200) . '…';
        }
    }

    // redact_pii_recursive lives in api/core/bootstrap.php. Guarded so unit
    // tests that only load utils.php still resolve the symbol.
    $responseRedacted = null;
    if (is_array($decoded) && function_exists('redact_pii_recursive')) {
        $responseRedacted = redact_pii_recursive($decoded);
    } elseif (is_array($decoded)) {
        $responseRedacted = $decoded;
    }

    return [
        'status'       => (int)($info['http_code'] ?? 0),
        'message'      => $message,
        'response'     => $responseRedacted,
        'body_snippet' => is_array($decoded) ? '' : $bodySnippet,
        'curl_error'   => (string)($info['curl_error'] ?? ''),
    ];
}

/**
 * PII-redaction fallback for the webhook context. bootstrap.php defines the
 * canonical redact_pii_recursive; when webhooks (which don't load bootstrap)
 * need to scrub before logging, they use this. Kept in sync with bootstrap's
 * version — if you extend the deny lists, extend BOTH. See LESSONS.md
 * 2026-08-02 for the incident: adversarial re-review caught that the webhook
 * fallback of `_pb_write_api_log` was writing unredacted data to Loggly.
 *
 * Guarded by `function_exists` so endpoints that already loaded bootstrap
 * (endpoint context) keep their canonical version. Webhook-only loads get
 * this fallback defined instead.
 */
if (!function_exists('redact_pii_recursive')) {
    function redact_pii_recursive(array $data): array {
        $denyPatterns = [
            '/^.*email.*$/i',
            '/^.*phone.*$/i',
            '/^.*token.*$/i',
            '/^.*password.*$/i',
            '/^.*secret.*$/i',
            '/^.*auth.*$/i',
            '/^.*(paypal|credit|card).*$/i',
            '/^.*(first_name|last_name|full_name|contact_name)$/i',
            '/^.*crm_identifier.*$/i',
            // Agent-typed call notes / note bodies — a provider that echoes the
            // submitted field back in a 4xx error must not leak them to api.log.
            '/^.*note.*$/i',
            '/^.*content.*$/i',
            '/^.*(ssn|social.?security).*$/i',
            // Contact address parts. Bare `state` is deliberately NOT matched —
            // session/OAuth code logs `state` keys and a state alone isn't
            // identifying; `address` (the normalized wrapper) collapses whole.
            '/^.*(address|street|city|zip|postal|postcode|state_other).*$/i',
        ];
        // KEEP IN SYNC with bootstrap.php's redact_pii_recursive $denyKeys.
        // See bootstrap.php for the rationale on each entry (added in the
        // #235/#239 sweep, 2026-09-23).
        $denyKeys = [
            'payload', 'contacts', 'response_body', 'request_body',
            'raw', 'record_url', 'body_snippet',
            'close_error', 'apollo_error', 'forth_error', 'hubspot_error',
        ];

        // KEEP IN SYNC with bootstrap.php's redact_pii_recursive walk logic.
        // Rewrote 2026-09-23 to check wrapper keys BEFORE descending —
        // array_walk_recursive only fires on non-array LEAVES, so array-
        // valued wrappers like `payload`/`close_error` were slipping past
        // the deny-list. See bootstrap.php for the full rationale (Codex
        // review of PR #244 caught it).
        $keyMatches = static function ($key) use ($denyPatterns, $denyKeys) {
            if (in_array($key, $denyKeys, true)) return true;
            foreach ($denyPatterns as $pattern) {
                if (preg_match($pattern, (string)$key)) return true;
            }
            return false;
        };
        $walk = static function (array $node) use (&$walk, $keyMatches) {
            foreach ($node as $k => $v) {
                if ($keyMatches($k)) {
                    $node[$k] = '[REDACTED]';
                    continue;
                }
                if (is_array($v)) {
                    $node[$k] = $walk($v);
                }
            }
            return $node;
        };
        return $walk($data);
    }
}

/**
 * Webhook-safe api_log fallback. Writes a JSON line to the same api.log file
 * bootstrap.php's api_log writes to, so support can grep by Support ID from
 * ANY context (endpoint or webhook). Callable when bootstrap.php isn't loaded
 * — webhooks (call_done.php, softphone_call_done.php) intentionally avoid
 * bootstrap.php's HTTP-response setup, so functions defined there (api_log,
 * redact_pii_recursive) aren't available.
 *
 * See LESSONS.md 2026-08-02 for the incident that surfaced this — direct
 * api_log() calls in the call-logger token-refresh path (PR #190) would have
 * fatal-errored the moment a webhook fired during token expiry. The bug lay
 * dormant because no Close/Apollo token happened to need refresh during a
 * webhook fire in the dev soak window. Caught by adversarial review before
 * prod, but the class needs the fallback below to actually close.
 */
/**
 * Mask a payload down to its SHAPE: every key and the nesting kept, values
 * replaced (letters → x/X, digits → 9, other characters kept; true/false/null
 * and "" kept; lists cut to 2 items; strings cut to 60 chars). Same rules as
 * scripts/scrub-payload.php. No PII survives, only field names, types and lengths.
 */
function pb_mask_shape($v)
{
    if (is_array($v)) {
        if (array_is_list($v)) {
            return array_map('pb_mask_shape', array_slice($v, 0, 2));
        }
        $out = [];
        foreach ($v as $k => $x) $out[$k] = pb_mask_shape($x);
        return $out;
    }
    if (is_int($v)) return (int)str_repeat('9', strlen((string)abs($v)));
    if (is_float($v)) return (float)preg_replace('/\d/', '9', (string)$v);
    if (!is_string($v) || $v === '') return $v;
    $s = mb_substr($v, 0, 60);
    // Uppercase → X, then EVERY other letter of any script (incl. uncased CJK,
    // Arabic, Hebrew) → x, combining marks dropped, every number → 9.
    $s = preg_replace(['/\p{Lu}/u', '/[\p{Ll}\p{Lt}\p{Lm}\p{Lo}]/u', '/\p{M}/u', '/\p{N}/u'], ['X', 'x', '', '9'], $s);
    return mb_strlen($v) > 60 ? $s . '…' : $s;
}

/**
 * DEV ONLY: log the masked shape of a PhoneBurner webhook payload as a
 * `pb_payload_capture` event, so we learn PB's real field names from live
 * traffic instead of guessing (LESSONS.md 2026-12-05). The shape goes in as a
 * JSON string so key-based redaction doesn't hide which field a value lives in.
 * Never runs on prod: gated on the INSTALL PATH (this file lives under
 * /opt/pb-extension-dev/ on dev, /opt/pb-extension/ on prod), not on config,
 * so it can't be switched on by a config value. Read with:
 *   ssh pbx-logs grep dev pb_payload_capture
 */
function pb_dev_payload_capture(string $kind, $payload): void
{
    try {
        $isDevInstall = strpos(str_replace('\\', '/', __DIR__), 'pb-extension-dev/') !== false;
        if (!$isDevInstall || !is_array($payload)) return;
        $json = json_encode(pb_mask_shape($payload), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            _pb_write_api_log('pb_payload_capture.failed', ['kind' => $kind, 'reason' => 'json:' . json_last_error_msg()]);
            return;
        }
        $bytes = strlen($json);
        // mb_strcut, never substr: a byte cut through a multibyte char (the
        // mask's "…" is 3 bytes) makes the log line invalid UTF-8, and the
        // logger's json_encode then drops it SILENTLY. That's why the first
        // dev captures (2026-12-05) never appeared.
        if ($bytes > 16000) $json = mb_strcut($json, 0, 16000, 'UTF-8') . '…';
        $extra = [];
        // contact.notes is PB's running notes history (newest entry first, it
        // appears); the 60-char mask cut hides how entries are delimited.
        // Show the first 600 chars, masked the same way, as ch_head / ch_len (keys
        // containing "note" are redacted by the logger) (2026-12-05, finding
        // where a disposition's required note travels).
        $cn = $payload['contact']['notes'] ?? null;
        if (is_string($cn) && $cn !== '') {
            $head = mb_substr($cn, 0, 600);
            $extra['ch_head'] = preg_replace(
                ['/\p{Lu}/u', '/[\p{Ll}\p{Lt}\p{Lm}\p{Lo}]/u', '/\p{M}/u', '/\p{N}/u'],
                ['X', 'x', '', '9'],
                $head
            );
            $extra['ch_len'] = mb_strlen($cn);
        }
        _pb_write_api_log('pb_payload_capture', ['kind' => $kind, 'bytes' => $bytes, 'shape_json' => $json] + $extra);
    } catch (\Throwable $e) {
        // Diagnostics must never affect the webhook, but must not fail silently either.
        _pb_write_api_log('pb_payload_capture.failed', ['kind' => $kind, 'reason' => get_class($e) . ': ' . substr($e->getMessage(), 0, 200)]);
    }
}

function _pb_write_api_log(string $event, array $fields): void {
    // Prefer bootstrap.php's api_log if loaded (endpoint context) — same
    // shape, same file, plus the request_id/duration wired via bootstrap's
    // globals. bootstrap.php's api_log redacts internally.
    if (function_exists('api_log')) {
        api_log($event, $fields);
        return;
    }

    // Fallback path — no bootstrap loaded. Mirror bootstrap.php's file
    // destination, JSON shape, AND redaction so entries land uniformly for
    // Support-ID grep. redact_pii_recursive is conditionally defined above
    // for exactly this case. Path calc: utils.php is at server/public/,
    // dirname(__DIR__, 2) = repo root, matches bootstrap.php's dirname(__DIR__, 4).
    $fields = redact_pii_recursive($fields);

    $logDir = defined('PB_LOG_DIR')
        ? PB_LOG_DIR
        : (dirname(__DIR__, 2) . '/var/log');
    $logFile = rtrim($logDir, '/\\') . '/api.log';
    if (!is_dir($logDir)) @mkdir($logDir, 0770, true);

    global $REQUEST_ID, $START_TS;
    $base = [
        'ts'          => date('c'),
        'request_id'  => $REQUEST_ID ?? null,
        'event'       => $event,
        'duration_ms' => isset($START_TS) ? (int) round((microtime(true) - $START_TS) * 1000) : null,
        'ip'          => $_SERVER['REMOTE_ADDR'] ?? null,
        'method'      => $_SERVER['REQUEST_METHOD'] ?? null,
        'path'        => $_SERVER['REQUEST_URI'] ?? null,
    ];

    // Silent-drop protection (#242). KEEP IN SYNC with bootstrap.php's
    // api_log — same $base shape, same collision class. See that file for
    // the full rationale.
    $collisions = array_intersect_key($fields, $base);
    if (!empty($collisions)) {
        $fields['_field_collisions'] = array_keys($collisions);
    }

    $line = json_encode($base + $fields, JSON_UNESCAPED_SLASHES) . PHP_EOL;
    @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
}

/**
 * Log a structured api_log entry for a failed external-API call, given the
 * [$code, $json, $raw] tuple shape that provider helpers like hs_api_get_json,
 * close_api_get_json, and apollo_api_post_json return. Thin wrapper around
 * describe_api_failure that constructs the $info shape it expects.
 *
 * Use at any callsite that receives a [$code, $json, $raw] tuple from a
 * provider helper — e.g.:
 *
 *   list($code, $json, $raw) = hs_api_get_json($access, $url);
 *   if ($code !== 200) {
 *     log_api_failure_from_tuple($code, $json, $raw, 'hs_lists.fetch_failed', [
 *       'client_id_hash' => $hash,
 *       'list_id'        => $listId,
 *     ]);
 *     api_error('Failed to load HubSpot list', 'hs_error', 502);
 *   }
 *
 * The api_log entry always includes status + provider_msg + response +
 * body_snippet + curl_error alongside any per-callsite context in $extra.
 * See LESSONS.md 2026-07-27 and 2026-08-02 for the class of gap this closes.
 */
function log_api_failure_from_tuple(int $code, $json, $raw, string $event, array $extra = []): array {
    $info = [
        'http_code' => $code,
        'raw_body'  => is_string($raw) ? $raw : '',
    ];
    $fail = describe_api_failure($info, $json);
    _pb_write_api_log($event, array_merge([
        'status'       => $fail['status'],
        'provider_msg' => $fail['message'],
        'response'     => $fail['response'],
        'body_snippet' => $fail['body_snippet'],
        'curl_error'   => $fail['curl_error'],
    ], $extra));
    // Return $fail so callers can reuse it for api_error extras
    // (pb_message) without re-invoking describe_api_failure.
    return $fail;
}

/**
 * Call PhoneBurner /dialsession and, on failure, log + api_error with enough
 * detail to actually diagnose. On success returns a tuple:
 *
 *     ['response' => array, 'pb_ms' => int, 'pb_http' => int]
 *
 * Callers unpack it — the helper exposes pb_ms + pb_http so downstream
 * api_log / api_ok_flat calls can still surface the timing and status
 * breadcrumbs that used to live inline. On failure calls api_error (which
 * exits), so callers don't need to handle the failure return.
 *
 * $endpointLabel: short slug identifying the calling endpoint (e.g.
 * "hs_selection", "close_selection", "generic_scan"). Surfaced in the log
 * line so a customer report can be correlated to the exact code path.
 *
 * $extraLog: additional per-endpoint context (client_id_hash, contact count,
 * etc.) merged into the api_log entry. Runs through PII redaction — safe to
 * include names/emails/phones if the caller wants them for triage.
 *
 * Why this exists: on 2026-07-27 a customer (Kimberly, Supervest) reported
 * "PhoneBurner dialsession failed" with no way to diagnose — we'd stripped
 * PB's error body before logging anything, and 6 endpoints had inlined the
 * same shallow failure handler independently. Centralizing that handler
 * fixes both the diagnostic gap and the drift-across-copies risk.
 */
function pb_dialsession_or_fail(string $pat, array $payload, string $endpointLabel, array $extraLog = []): array {
    $t0 = microtime(true);
    list($info, $resp) = pb_call_dialsession($pat, $payload);
    $pb_ms = (int) round((microtime(true) - $t0) * 1000);

    $httpCode = (int)($info['http_code'] ?? 0);
    if ($httpCode >= 200 && $httpCode < 400 && is_array($resp)) {
        // Log successful calls too so we can see the pb_ms distribution across
        // customers/endpoints — needed to right-size the /dialsession curl
        // timeout empirically instead of by guess. Added 2026-08-12 alongside
        // the 20s->60s timeout bump; before this line we only had visibility
        // into the failure tail. Pure additive log — no functional impact.
        //
        // Key order matters: extraLog first, canonical keys second. array_merge
        // resolves collisions in favor of the LATER arg, so our endpoint/pb_ms
        // /pb_http always win over any caller-supplied same-named key. Without
        // this order a future caller passing e.g. `pb_ms` in their extras would
        // silently overwrite our timing value (the very metric this line
        // exists to feed). Adversarial reviewers 2026-08-12 converged on this.
        if (function_exists('api_log')) {
            api_log('pb_dialsession.ok', array_merge($extraLog, [
                'endpoint' => $endpointLabel,
                'pb_ms'    => $pb_ms,
                'pb_http'  => $httpCode,
            ]));
        }
        return [
            'response' => $resp,
            'pb_ms'    => $pb_ms,
            'pb_http'  => $httpCode,
        ];
    }

    // Failure path — use the shared descriptor so every provider-integration
    // failure logs the same structured shape (see describe_api_failure).
    $fail = describe_api_failure($info, $resp);

    // Key order: extraLog first, canonical keys second (later wins). Prevents
    // a future caller from silently shadowing our diagnostic fields — see the
    // .ok log path above for the same guard. Fixes a latent failure mode
    // introduced with the original error-log helper (PR #190); paired here
    // with the success-log addition (2026-08-12).
    $logFields = array_merge($extraLog, [
        'endpoint'        => $endpointLabel,
        'pb_http'         => $fail['status'],
        'pb_ms'           => $pb_ms,
        'pb_message'      => $fail['message'],
        'pb_response'     => $fail['response'],
        'pb_body_snippet' => $fail['body_snippet'],
        'curl_error'      => $fail['curl_error'],
    ]);

    if (function_exists('api_log')) {
        api_log('pb_dialsession.error', $logFields);
    }

    if (function_exists('api_error')) {
        api_error('PhoneBurner dialsession failed', 'pb_error', 502, [
            'pb_http'    => $fail['status'],
            'pb_ms'      => $pb_ms,
            'pb_message' => $fail['message'] ?: null,
        ]);
    }

    // Only reachable if api_error is missing (test context). Return the same
    // shape the success path uses so a strict-mode caller doesn't hit a type
    // error — response is an empty array (falsy) so callers can still
    // detect the anomaly.
    return [
        'response' => [],
        'pb_ms'    => $pb_ms,
        'pb_http'  => $fail['status'],
    ];
}

function get_user_settings_dir()
{
    $cfg = cfg();
    return isset($cfg['USER_SETTINGS_DIR'])
        ? $cfg['USER_SETTINGS_DIR']
        : __DIR__ . '/user_settings';
}

/**
 * Path to the client_id -> member_user_id index file.
 * Lives inside the user_settings dir but is filtered out of file scans
 * by the leading underscore.
 */
function client_index_file_path()
{
    $dir = get_user_settings_dir();
    ensure_dir($dir);
    return $dir . '/_client_index.json';
}

/**
 * Load the client_id -> member_user_id index. Returns [] if missing/unreadable.
 */
function load_client_index()
{
    $path = client_index_file_path();
    if (!file_exists($path)) {
        return [];
    }
    $json = @file_get_contents($path);
    if ($json === false || $json === '') {
        return [];
    }
    $data = json_decode($json, true);
    return is_array($data) ? $data : [];
}

/**
 * Insert/update a single client_id -> member_user_id mapping in the index.
 * Uses flock for read-modify-write safety. Best-effort: failures are logged
 * but never thrown (lookups self-heal via fallback scan).
 */
function update_client_index($client_id, $memberUserId)
{
    $client_id = (string)$client_id;
    $memberUserId = (string)$memberUserId;
    if ($client_id === '' || $memberUserId === '') {
        return;
    }

    $path = client_index_file_path();
    $fh = @fopen($path, 'c+');
    if ($fh === false) {
        _pb_write_api_log('update_client_index.file_open_failed', ['file_path' => $path]);
        return;
    }
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);
        _pb_write_api_log('update_client_index.file_lock_failed', ['file_path' => $path]);
        return;
    }

    $raw = stream_get_contents($fh);
    $idx = ($raw !== false && $raw !== '') ? json_decode($raw, true) : [];
    if (!is_array($idx)) {
        $idx = [];
    }

    if (!isset($idx[$client_id]) || $idx[$client_id] !== $memberUserId) {
        $idx[$client_id] = $memberUserId;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($idx, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        fflush($fh);
    }

    flock($fh, LOCK_UN);
    fclose($fh);
}

/**
 * Find the PhoneBurner member_user_id for a given client_id.
 *
 * Strategy:
 *   1. O(1) lookup in _client_index.json (the cache).
 *   2. On miss, fall back to scanning user_settings/*.json (legacy / first call
 *      before the index is populated) and self-heal the index with the result.
 *
 * Returns member_user_id (string) or null if not found.
 */
function resolve_member_user_id_for_client($client_id)
{
    $client_id = (string)$client_id;
    if ($client_id === '') {
        return null;
    }

    // 1) Fast path: index lookup
    $idx = load_client_index();
    if (isset($idx[$client_id]) && $idx[$client_id] !== '') {
        return (string)$idx[$client_id];
    }
    // A rotated id: the member is linked to the id it moved to.
    $current = client_id_current($client_id);
    if ($current !== $client_id && isset($idx[$current]) && $idx[$current] !== '') {
        return (string)$idx[$current];
    }

    // 2) Fallback: scan user_settings files
    $dir = get_user_settings_dir();
    if (!is_dir($dir)) {
        return null;
    }

    $files = glob($dir . '/*.json');
    if (!$files) {
        return null;
    }

    foreach ($files as $file) {
        // Skip internal files (e.g. _client_index.json)
        if (strpos(basename($file), '_') === 0) {
            continue;
        }

        $json = file_get_contents($file);
        if ($json === false || $json === '') {
            continue;
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            continue;
        }

        $clientIds = $data['client_ids'] ?? [];
        if (!is_array($clientIds)) {
            continue;
        }

        if (in_array($client_id, $clientIds, true)) {
            $memberUserId = isset($data['member_user_id'])
                ? (string)$data['member_user_id']
                : null;

            // Self-heal the index so the next call is O(1)
            if ($memberUserId !== null && $memberUserId !== '') {
                update_client_index($client_id, $memberUserId);
            }
            return $memberUserId;
        }
    }

    return null;
}

/**
 * Save user settings back to disk (full overwrite for that member_user_id).
 */
function save_user_settings($memberUserId, array $settings)
{
    $path = user_settings_file_path($memberUserId);
    $result = file_put_contents($path, json_encode($settings, JSON_PRETTY_PRINT), LOCK_EX);
    if ($result === false) {
        _pb_write_api_log('save_user_settings.write_failed', ['file_path' => $path]);
    }
}



function user_settings_file_path($memberUserId)
{
    // Use the configured USER_SETTINGS_DIR if present; fall back to ./user_settings
    $cfg = cfg();
    $dir = isset($cfg['USER_SETTINGS_DIR'])
        ? $cfg['USER_SETTINGS_DIR']
        : __DIR__ . '/user_settings';

    ensure_dir($dir);

    // Keep filenames safe
    $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$memberUserId);

    return $dir . '/' . $safeId . '.json';
}

function load_user_settings($memberUserId)
{
    $path = user_settings_file_path($memberUserId);
    if (!file_exists($path)) {
        return null;
    }

    $json = file_get_contents($path);
    if ($json === false || $json === '') {
        return null;
    }

    $data = json_decode($json, true);
    return is_array($data) ? $data : null;
}

/**
 * Save or update the per-user settings file when a PAT is saved.
 *
 * - Keyed by PhoneBurner member_user_id (agent id)
 * - Tracks which browser client_ids are associated with this PB user
 * - Stores a "profile" section from /members/me
 * - Leaves room for crm_patterns and goals later
 */
function save_user_profile($client_id, $memberUserId, $memberData)
{
    $path = user_settings_file_path($memberUserId);

    // Load existing settings if present
    $existing = load_user_settings($memberUserId);

    $now = date('c');

    $settings = [
        'member_user_id' => (string)$memberUserId,
        'client_ids'     => [],
        'profile'        => [],
        // Placeholders for future config:
        'crm_patterns'   => [],
        'goals'          => [],
        'created_at'     => $now,
        'updated_at'     => $now,
    ];

    if (is_array($existing)) {
        // Preserve existing data (patterns, goals, timestamps)
        $settings['crm_patterns'] = $existing['crm_patterns'] ?? [];
        $settings['goals']        = $existing['goals']        ?? [];
        $settings['created_at']   = $existing['created_at']   ?? $now;
        $settings['client_ids']   = $existing['client_ids']   ?? [];
    }

    // Merge this client_id into the list (avoid duplicates)
    if (!in_array($client_id, $settings['client_ids'], true)) {
        $settings['client_ids'][] = $client_id;
    }

    // Store some basic profile info from /members/me
    $settings['profile'] = [
        'username'      => $memberData['username']      ?? null,
        'first_name'    => $memberData['first_name']    ?? null,
        'last_name'     => $memberData['last_name']     ?? null,
        'email_address' => $memberData['email_address'] ?? null,
        'display_name'  => $memberData['display_name']  ?? null,
    ];

    $settings['updated_at'] = $now;

    file_put_contents($path, json_encode($settings, JSON_PRETTY_PRINT));

    // Maintain the client_id -> member_user_id index for O(1) reverse lookups.
    update_client_index($client_id, $memberUserId);
}


function session_file_path($session_token)
{
    $safe = preg_replace('/[^a-zA-Z0-9]/', '', $session_token);
    return __DIR__ . '/sessions/' . $safe . '.json';
}

function save_session_state($session_token, array $state)
{
    $path = session_file_path($session_token);
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0770, true);
    }
    $json = json_encode($state, JSON_UNESCAPED_SLASHES);
    file_put_contents($path, $json, LOCK_EX);
    @chmod($path, 0660);
}

function load_session_state($session_token)
{
    $path = session_file_path($session_token);
    if (!file_exists($path)) {
        return null;
    }
    $json = file_get_contents($path);
    if ($json === false || $json === '') {
        return null;
    }
    $data = json_decode($json, true);
    return is_array($data) ? $data : null;
}

// -----------------------------------------------------------------------------
// Call transcripts (PB EXP-5135): correlation store, update decisions, retries.
//
// Transcripts arrive minutes AFTER the call (api_transcript for dial sessions,
// softphone_transcript for click-to-call). Neither payload names our CRM
// activity, so when a provider call-logger logs the call it drops a small
// "target" record we read back when the transcript lands.
//
// Store: tokens_base_dir()/transcripts — OUTSIDE the webroot, www-data-owned,
// 0700 dir / 0600 files (like ctc_intents). Holds targets (CRM ids + call note),
// per-transcript summary markers (seen_*) and queued retries (retry_*, which
// carry transcript text). Everything is swept after 7 days by
// transcript_targets_cleanup(), run from scripts/cron/transcript_retry.php.
//
// Keys:
//   dial session  → transcript_dial_target_key(call_id, session_token): bound to
//                   the session, so a forged call_done on ANOTHER session (every
//                   customer holds their own token) can never overwrite it.
//   click-to-call → PB's UUID call_id (the softphone webhooks are HMAC-signed
//                   with our registration secret).
// -----------------------------------------------------------------------------
function transcripts_dir(): string
{
    $dir = tokens_base_dir() . '/transcripts';
    ensure_dir_secure($dir);
    return $dir;
}

/**
 * Target key for a dial-session call: sha256 over call_id + the session token's
 * hash. Returns null when either part is missing.
 */
function transcript_dial_target_key($call_id, $session_token): ?string
{
    if (!is_scalar($call_id) || (string)$call_id === '' || !is_string($session_token) || $session_token === '') {
        return null;
    }
    return 'd' . substr(hash('sha256', (string)$call_id . '|' . hash('sha256', $session_token)), 0, 40);
}

function transcript_target_path($key): ?string
{
    // Keys are 'd' + hex (dial) or a UUID (softphone). safe_file_path blocks
    // traversal; the regex is defence-in-depth on the basename.
    if (!is_scalar($key)) {
        return null;
    }
    $safe = preg_replace('/[^a-zA-Z0-9-]/', '', (string)$key);
    if ($safe === '' || $safe === null) {
        return null;
    }
    return safe_file_path(transcripts_dir(), $safe . '.json');
}

function transcript_target_store($key, array $data): bool
{
    $path = transcript_target_path($key);
    if ($path !== null) {
        $data['created_at'] = $data['created_at'] ?? time();
        try {
            atomic_write_json($path, $data); // 0600, atomic rename
            return true;
        } catch (\Throwable $e) {
            // fall through to the log below
        }
    }
    _pb_write_api_log('transcript_target.store_failed', [
        'provider' => $data['provider'] ?? null,
        'source'   => $data['source'] ?? 'dial_session',
    ]);
    return false;
}

function transcript_target_load($key): ?array
{
    $path = transcript_target_path($key);
    if ($path === null || !file_exists($path)) {
        return null;
    }
    $data = json_decode((string)@file_get_contents($path), true);
    return is_array($data) ? $data : null;
}

function transcript_target_delete($key): void
{
    $path = transcript_target_path($key);
    if ($path !== null && file_exists($path)) {
        @unlink($path);
    }
}

/**
 * Sweep every *.json in the transcript store (targets, seen_ markers, retry_
 * items) older than $maxAgeSeconds — the 7-day retention the privacy policy
 * promises. Called by scripts/cron/transcript_retry.php. Returns the count.
 */
function transcript_targets_cleanup(int $maxAgeSeconds = 604800): int
{
    $removed = 0;
    $cutoff  = time() - max(0, $maxAgeSeconds);
    foreach (glob(transcripts_dir() . '/*.json') ?: [] as $file) {
        if (@filemtime($file) < $cutoff && @unlink($file)) {
            $removed++;
        }
    }
    return $removed;
}

/** sha256 of the trimmed summary, or '' when there is none. */
function transcript_summary_fp($summary): string
{
    $summary = trim(is_scalar($summary) ? (string)$summary : '');
    return $summary === '' ? '' : hash('sha256', $summary);
}

/** Marker file for one transcript of one target (null when the id is unusable). */
function transcript_marker_path(string $targetKey, $transcript_id): ?string
{
    if (!is_scalar($transcript_id) || (string)$transcript_id === '' || $targetKey === '') {
        return null;
    }
    return safe_file_path(
        transcripts_dir(),
        'seen_' . substr(hash('sha256', $targetKey . '|' . (string)$transcript_id), 0, 40) . '.json'
    );
}

/** The summary fingerprint last recorded for this transcript, or null if none. */
function transcript_marker_fp(string $targetKey, $transcript_id): ?string
{
    $path = transcript_marker_path($targetKey, $transcript_id);
    if ($path === null || !file_exists($path)) {
        return null;
    }
    $data = json_decode((string)@file_get_contents($path), true);
    return is_array($data) ? (string)($data['summary_fp'] ?? '') : null;
}

/**
 * Decide whether a transcript delivery should be written. PhoneBurner sends ONE
 * delivery per transcript and NO retries, but may send the same transcript_id
 * AGAIN once its AI summary arrives or changes (the first can carry
 * summary:null). A repeat is an UPDATE, not a duplicate:
 *   - first delivery                               → apply (is_update=false)
 *   - repeat whose summary is new and non-empty    → apply (is_update=true)
 *   - repeat with the same summary, or no summary  → skip
 * Decided + recorded under an exclusive flock so concurrent deliveries can't
 * both win. Markers are keyed by target + transcript_id, so one tenant can't
 * pre-claim another's transcript.
 *
 * Returns ['apply','is_update','reason','prev_fp'] — prev_fp (null = no prior
 * marker) lets a caller roll back with transcript_marker_restore() when the
 * write fails and can't be queued for retry.
 */
function transcript_should_apply(string $targetKey, $transcript_id, $summary): array
{
    $fp   = transcript_summary_fp($summary);
    $path = transcript_marker_path($targetKey, $transcript_id);
    if ($path === null) {
        return ['apply' => true, 'is_update' => false, 'reason' => 'untracked_id', 'prev_fp' => null];
    }

    $old = umask(0077);
    $fh  = @fopen($path, 'c+');
    umask($old);
    if ($fh === false) {
        return ['apply' => true, 'is_update' => false, 'reason' => 'marker_unavailable', 'prev_fp' => null];
    }
    try {
        flock($fh, LOCK_EX);
        $prev   = json_decode((string)stream_get_contents($fh), true);
        $prevFp = is_array($prev) ? (string)($prev['summary_fp'] ?? '') : null;
        if ($prevFp !== null) {
            if ($fp === '') {
                return ['apply' => false, 'is_update' => true, 'reason' => 'repeat_without_summary', 'prev_fp' => $prevFp];
            }
            if (hash_equals($prevFp, $fp)) {
                return ['apply' => false, 'is_update' => true, 'reason' => 'repeat_same_summary', 'prev_fp' => $prevFp];
            }
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode(['summary_fp' => $fp, 'seen_at' => time()]));
        fflush($fh);
        return $prevFp !== null
            ? ['apply' => true, 'is_update' => true, 'reason' => 'summary_updated', 'prev_fp' => $prevFp]
            : ['apply' => true, 'is_update' => false, 'reason' => 'first_delivery', 'prev_fp' => null];
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/**
 * Undo a transcript_should_apply() record (prev_fp null → remove the marker),
 * so a write that failed AND couldn't be queued doesn't block a later repeat.
 */
function transcript_marker_restore(string $targetKey, $transcript_id, ?string $prevFp): void
{
    $path = transcript_marker_path($targetKey, $transcript_id);
    if ($path === null) {
        return;
    }
    if ($prevFp === null) {
        @unlink($path);
        return;
    }
    try {
        atomic_write_json($path, ['summary_fp' => $prevFp, 'seen_at' => time()]);
    } catch (\Throwable $e) {
    }
}

/**
 * Exclusive per-transcript lock held across the WHOLE handling of a delivery:
 * the update decision, the CRM write and the retry bookkeeping. Without it an
 * original and its update (or a retry and a live update) could overlap and the
 * slower Close PUT could overwrite the newer summary. Blocks until free; PB
 * sends repeats minutes apart, so contention is rare. Returns the handle for
 * transcript_unlock(), or null when no lock could be taken (proceed unlocked).
 */
function transcript_lock(string $targetKey, $transcript_id)
{
    if ($targetKey === '' || !is_scalar($transcript_id) || (string)$transcript_id === '') {
        return null;
    }
    $path = safe_file_path(
        transcripts_dir(),
        'lock_' . substr(hash('sha256', $targetKey . '|' . (string)$transcript_id), 0, 40) . '.json'
    );
    $fh = $path === null ? false : @fopen($path, 'c');
    if ($fh === false) {
        return null;
    }
    flock($fh, LOCK_EX);
    return $fh;
}

function transcript_unlock($fh): void
{
    if (is_resource($fh)) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/**
 * Write a transcript to the CRM the target points at. Pure dispatch (provider
 * logic lives in each provider's *_transcript_logger.php), shared by both
 * webhooks and the retry cron. Returns true on a successful CRM write.
 */
function transcript_apply(array $target, array $payload, bool $isUpdate): bool
{
    $provider = (string)($target['provider'] ?? '');
    try {
        if ($provider === 'close') {
            require_once __DIR__ . '/api/crm/close/close_transcript_logger.php';
            return close_log_transcript($target, $payload);
        }
        if ($provider === 'forth') {
            require_once __DIR__ . '/api/crm/forth/forth_transcript_logger.php';
            return forth_log_transcript($target, $payload, $isUpdate);
        }
        if ($provider === 'agencyzoom') {
            require_once __DIR__ . '/api/crm/agencyzoom/agencyzoom_transcript_logger.php';
            return agencyzoom_log_transcript($target, $payload, $isUpdate);
        }
    } catch (\Throwable $e) {
        _pb_write_api_log('transcript_apply.error', ['provider' => $provider, 'message' => $e->getMessage()]);
        return false;
    }
    _pb_write_api_log('transcript_apply.skip', ['reason' => 'unknown_provider', 'provider' => $provider]);
    return false;
}

// Backoff before each retry attempt (seconds). PB never retries a transcript
// webhook, so a CRM/network blip at delivery time would otherwise lose it.
const TRANSCRIPT_RETRY_BACKOFF = [300, 900, 3600];

// Cap on queued retries before an EARLY transcript (no target yet) is refused.
const TRANSCRIPT_RETRY_MAX_QUEUED = 500;

// A queued retry holds the whole payload; refuse anything larger than this.
const TRANSCRIPT_RETRY_MAX_BYTES = 1048576;

/** Common identity fields for transcript log lines (no transcript text). */
function transcript_log_ids(array $target, $call_id, $transcript_id): array
{
    $clientId = (string)($target['client_id'] ?? '');
    return [
        'client_id_hash' => $clientId !== '' ? substr(hash('sha256', $clientId), 0, 12) : null,
        'provider'       => $target['provider'] ?? null,
        'call_id'        => is_scalar($call_id) ? (string)$call_id : null,
        'transcript_id'  => is_scalar($transcript_id) ? (string)$transcript_id : null,
    ];
}

/**
 * Queue a failed transcript write for the retry cron. One file per target +
 * transcript_id + summary, so an update never overwrites a pending original.
 * Returns false (and logs) when it can't be queued.
 *
 * $awaitTarget: the transcript arrived BEFORE its call was logged (PB can send
 * api_transcript seconds before call_done: seen 2026-12-05, 8:07:13 vs
 * 8:07:16), so no target exists yet. The item then waits for the target
 * instead of being dropped, and every key/value in $awaitTarget must match the
 * target once it appears (the same checks the webhook would have made).
 */
function transcript_retry_store(string $kind, string $targetKey, $call_id, array $payload, bool $isUpdate, ?array $awaitTarget = null): bool
{
    $tid  = is_scalar($payload['transcript_id'] ?? null) ? (string)$payload['transcript_id'] : '';
    $json = json_encode($payload);
    $path = ($tid === '' || $targetKey === '') ? null : safe_file_path(
        transcripts_dir(),
        'retry_' . substr(hash('sha256', $targetKey . '|' . $tid . '|' . transcript_summary_fp($payload['summary'] ?? null)), 0, 40) . '.json'
    );
    $reason = null;
    if ($path === null) {
        $reason = 'unusable_ids';
    } elseif ($awaitTarget !== null && count(glob(transcripts_dir() . '/retry_*.json') ?: []) >= TRANSCRIPT_RETRY_MAX_QUEUED) {
        // Backstop on top of the webhooks' own admission checks.
        $reason = 'queue_full';
    } elseif (!is_string($json) || strlen($json) > TRANSCRIPT_RETRY_MAX_BYTES) {
        $reason = 'payload_too_large_or_invalid';
    } else {
        try {
            atomic_write_json($path, [
                'kind'       => $kind,
                'target_key' => $targetKey,
                'call_id'    => is_scalar($call_id) ? (string)$call_id : null,
                'is_update'  => $isUpdate,
                'attempts'   => 0,
                // An early transcript waits for its call: check at the next
                // cron tick rather than the first failure backoff.
                'next_at'    => time() + ($awaitTarget !== null ? 60 : TRANSCRIPT_RETRY_BACKOFF[0]),
                'payload'    => $payload,
            ] + ($awaitTarget !== null ? ['await_target' => $awaitTarget] : []));
            return true;
        } catch (\Throwable $e) {
            $reason = 'write_failed';
        }
    }
    _pb_write_api_log('transcript_retry.store_failed', ['kind' => $kind, 'reason' => $reason, 'transcript_id' => $tid]);
    return false;
}

/**
 * Does a target satisfy an early transcript's expectations? Each expected
 * key must equal the target's value. `crm_id` also accepts Forth's legacy
 * `forth_cid`, matching softphone_transcript.php's own contact check.
 */
function transcript_target_matches(array $target, array $expect): bool
{
    foreach ($expect as $k => $v) {
        $have = ($k === 'crm_id') ? ($target['crm_id'] ?? $target['forth_cid'] ?? null) : ($target[$k] ?? null);
        if (!is_scalar($have) || (string)$have === '' || !hash_equals((string)$v, (string)$have)) return false;
    }
    return true;
}

/**
 * Run due transcript retries (scripts/cron/transcript_retry.php). Each due item
 * is re-applied against its still-stored target. An item is DROPPED, not
 * applied, when a newer delivery has since recorded a different summary for
 * the same transcript (superseded) — except a Forth original, whose transcript
 * note an update (summary-only) never contains. Failure reschedules with
 * backoff; after the last attempt the item is dropped with a gave_up log line.
 * Returns ['ok','failed','gave_up','dropped'] counts.
 */
function transcript_retry_run(?int $now = null): array
{
    $now   = $now ?? time();
    $stats = ['ok' => 0, 'failed' => 0, 'gave_up' => 0, 'dropped' => 0];
    foreach (glob(transcripts_dir() . '/retry_*.json') ?: [] as $file) {
        $item = json_decode((string)@file_get_contents($file), true);
        if (!is_array($item) || !is_array($item['payload'] ?? null)) {
            @unlink($file);
            continue;
        }
        if ((int)($item['next_at'] ?? 0) > $now) {
            continue;
        }
        $key     = (string)($item['target_key'] ?? '');
        $payload = $item['payload'];
        $tid     = $payload['transcript_id'] ?? null;
        $update  = (bool)($item['is_update'] ?? false);
        $target  = transcript_target_load($key);
        $ids     = transcript_log_ids(is_array($target) ? $target : [], $item['call_id'] ?? null, $tid)
                 + ['kind' => $item['kind'] ?? null];

        $lock  = transcript_lock($key, $tid);
        $drop  = null;
        $await = is_array($item['await_target'] ?? null) ? $item['await_target'] : null;
        if (!is_array($target) && $await !== null
            && (int)($item['attempts'] ?? 0) + 1 < count(TRANSCRIPT_RETRY_BACKOFF)) {
            // Arrived before its call logged; the call may still be in flight
            // (or in the call-retry queue). Wait, don't drop.
            $item['attempts'] = (int)($item['attempts'] ?? 0) + 1;
            $item['next_at']  = $now + TRANSCRIPT_RETRY_BACKOFF[$item['attempts']];
            try { atomic_write_json($file, $item); } catch (\Throwable $e) {}
            transcript_unlock($lock);
            $stats['failed']++;
            continue;
        }
        if (!is_array($target)) {
            $drop = $await !== null ? 'target_never_appeared' : 'target_gone';
        } elseif ($await !== null && !transcript_target_matches($target, $await)) {
            $drop = 'await_mismatch';
        } else {
            $current = transcript_marker_fp($key, $tid);
            $mine    = transcript_summary_fp($payload['summary'] ?? null);
            // Forth: an update note never contains the transcript. AgencyZoom:
            // each delivery only replaces the half (summary / transcript) it
            // carries, so a late original still adds the transcript text.
            $keepOriginal = in_array($target['provider'] ?? '', ['forth', 'agencyzoom'], true) && !$update;
            if ($current !== null && $current !== $mine && !$keepOriginal) {
                $drop = 'superseded';
            }
        }
        if ($drop !== null) {
            @unlink($file);
            transcript_unlock($lock);
            $stats['dropped']++;
            _pb_write_api_log('transcript_retry.dropped', $ids + ['reason' => $drop]);
            continue;
        }

        $applied = transcript_apply($target, $payload, $update);
        if ($applied) {
            @unlink($file);
        }
        transcript_unlock($lock);
        if ($applied) {
            $stats['ok']++;
            _pb_write_api_log('transcript_retry.ok', $ids + ['attempt' => (int)($item['attempts'] ?? 0) + 1]);
            continue;
        }
        $attempts = (int)($item['attempts'] ?? 0) + 1;
        if ($attempts >= count(TRANSCRIPT_RETRY_BACKOFF)) {
            @unlink($file);
            $stats['gave_up']++;
            _pb_write_api_log('transcript_retry.gave_up', $ids + ['attempts' => $attempts]);
            continue;
        }
        $item['attempts'] = $attempts;
        $item['next_at']  = $now + TRANSCRIPT_RETRY_BACKOFF[$attempts];
        try { atomic_write_json($file, $item); } catch (\Throwable $e) {}
        $stats['failed']++;
    }
    return $stats;
}

/**
 * Verify PhoneBurner's X-PB-Signature on a partner-softphone webhook (call done
 * and transcript): sha256 HMAC of the raw body with our registration secret
 * (config SOFTPHONE_HMAC_SECRET), optional "sha256=" prefix, constant-time.
 * These endpoints carry no session token, so the signature IS the trust
 * boundary.
 */
function pb_softphone_signature_valid(string $rawBody, string $sigHeader, string $secret): bool
{
    if ($secret === '' || $sigHeader === '') {
        return false;
    }
    if (stripos($sigHeader, 'sha256=') === 0) {
        $sigHeader = substr($sigHeader, 7);
    }
    return hash_equals(hash_hmac('sha256', $rawBody, $secret), $sigHeader);
}

/**
 * Is $runtime a PhoneBurner softphone URL we may hand the user's PAT to?
 * softphone.php appends ?token=<PAT> to it, so anything caller-chosen would
 * leak the token. Shape (softphone_config.js): https://<origin>/softphone/<slug>/
 * with a hex slug, no query, fragment, userinfo or port beyond the origin.
 * $extraOrigins (config SOFTPHONE_RUNTIME_ORIGINS) adds origins such as a
 * local PhoneBurner for testing; the default is www.phoneburner.com only.
 */
function softphone_runtime_allowed(string $runtime, $extraOrigins = []): bool
{
    $origins = ['https://www.phoneburner.com'];
    if (is_array($extraOrigins)) {
        foreach ($extraOrigins as $o) {
            if (is_string($o) && $o !== '') $origins[] = strtolower(rtrim($o, '/'));
        }
    }
    $p = parse_url($runtime);
    if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) return false;
    if (isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) return false;
    $origin = strtolower($p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : ''));
    if (!in_array($origin, $origins, true)) return false;
    return preg_match('#^/softphone/[a-f0-9]{8,64}/?$#', (string)($p['path'] ?? '')) === 1;
}

/**
 * Session tokens are bin2hex(random_bytes(16)) at every launch. Webhooks check
 * the shape before touching the filesystem.
 */
function session_token_well_formed($token): bool
{
    return is_string($token) && preg_match('/^[a-f0-9]{32}$/', $token) === 1;
}

/**
 * Path of the per-agent daily stats file call_done.php keeps, or null when the
 * webhook's date or agent id isn't the expected shape (both come from the
 * payload, so they must never reach the path unchecked).
 */
function daily_stats_file_path(string $dir, string $dateKey, string $agentId): ?string
{
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateKey) !== 1) return null;
    if (preg_match('/^\d{1,20}$/', $agentId) !== 1) return null;
    return safe_file_path($dir, $dateKey . '_' . $agentId . '.json');
}



/**
 * form-urlencoded POST → JSON response, preserving curl $info + raw response
 * body so callers can pass the tuple to describe_api_failure() on the failure
 * path. Same URL/timeout/decode behavior as http_post_form; the only
 * difference is the return shape:
 *
 *   [$info, $decoded]   where $info includes ['raw_body' => "..."] and,
 *                       on network failure, ['curl_error' => "..."] + http_code=0
 *
 * Use this for any OAuth token exchange or refresh call — describe_api_failure
 * pulls the provider's own error text out of the body so a bad_client_id vs
 * expired_code vs network_timeout is diagnosable from one Loggly line.
 */
function http_post_form_info($url, array $fields): array
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);

    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $info = curl_getinfo($ch);
    curl_close($ch);

    if ($err) {
        _pb_write_api_log('http_post_form_info.curl_error', ['error' => $err]);
        return [['curl_error' => $err, 'http_code' => 0, 'raw_body' => ''], null];
    }

    $info['raw_body'] = is_string($resp) ? $resp : '';
    $data = json_decode($resp, true);

    return [$info, $data];
}



/**
 * Basic PhoneBurner API call helper using PAT.
 * $method: 'GET', 'POST', 'PUT', etc.
 * $path: e.g. '/dialsession' (we’ll assemble with PB_API_BASE).
 */
/**
 * @param int $timeoutSec Curl request timeout in seconds. Default 20s matches
 *   the pre-2026-08-12 behavior and is appropriate for fast operations
 *   (GETs, small POSTs). Callers making a request PB may legitimately take
 *   longer to service — notably /dialsession with 500-contact payloads on
 *   accounts with large existing contact databases — should pass a larger
 *   value. See pb_call_dialsession() for the /dialsession-specific bump to
 *   60s and LESSONS.md 2026-08-12 (Claire Ferreira / proroofers, 20003ms
 *   curl timeout on a 1354-member HubSpot list). Salt's own sample client
 *   in salt/docs/api/Client/Networx_PHP_Client.php uses 30s.
 */
function pb_api_call($pat, $method, $path, $body = null, int $timeoutSec = 20)
{
    $url = rtrim(cfg()['PB_API_BASE'], '/') . '/' . ltrim($path, '/');

    $headers = [
        'Authorization: Bearer ' . $pat,
        'Content-Type: application/json',
        'Accept: application/json',
    ];

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeoutSec);

    if (!is_null($body)) {
        $payload = json_encode($body);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    }

    $resp = curl_exec($ch);
    $info = curl_getinfo($ch);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err) {
        _pb_write_api_log('pb_api_call.curl_error', ['error' => $err]);
        // Return an $info array (not null) so callers can uniformly read
        // ['curl_error'] / ['http_code'] without null-guarding the tuple.
        return [['curl_error' => $err, 'http_code' => 0], ['error' => $err]];
    }

    // Preserve the raw response body in $info so callers on the failure path
    // can log/surface PB's own error text. Existing callers ignore this key
    // and see no behavior change; new callers (pb_dialsession_or_fail) rely
    // on it for diagnostic breadcrumbs. See LESSONS.md 2026-07-27 for the
    // customer report (Kimberly / Supervest) that motivated the capture.
    $info['raw_body'] = is_string($resp) ? $resp : '';

    $data = json_decode($resp, true);
    return [$info, $data];
}
/**
 * Rate limiting per client_id using file-based rolling window.
 *
 * Tracks request timestamps in a cache file. Returns true if under limit.
 * File format: comma-separated unix timestamps within the last 60 seconds.
 *
 * Each endpoint gets its own counter (scoped by script filename) so that
 * high-frequency endpoints like track_crm_usage or refresh_sse_code don't
 * eat into the budget for user-facing operations like dial session launches.
 */
function rate_limit_check(string $client_id, int $maxPerMinute = 60): bool {
    $cacheDir = __DIR__ . '/cache';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0770, true);
    }

    // Scope rate limit per endpoint so counters don't collide
    $scope = basename($_SERVER['SCRIPT_FILENAME'] ?? 'global', '.php');
    $cacheFile = $cacheDir . '/rl_' . hash('sha256', $client_id . ':' . $scope) . '.txt';
    $now = time();
    $window = $now - 60;  // 60-second rolling window

    // Read-modify-write under ONE exclusive lock. Reading unlocked and writing
    // with LOCK_EX let concurrent requests all read the same short list, all
    // pass, and overwrite each other's timestamps, so a parallel burst sailed
    // past the limit (PR #296 review).
    $fh = @fopen($cacheFile, 'c+');
    if ($fh === false || !@flock($fh, LOCK_EX)) {
        // Can't lock (or can't open for writing): don't touch the file, but
        // still enforce whatever it already says, like the old code did.
        if ($fh !== false) fclose($fh);
        $data  = @file_get_contents($cacheFile);
        $times = $data ? array_filter(array_map('intval', explode(',', trim($data))), fn($t) => $t > $window) : [];
        return count($times) < $maxPerMinute;
    }
    $data  = stream_get_contents($fh);
    $times = $data ? array_map('intval', explode(',', trim($data))) : [];

    // Filter to timestamps within the rolling window
    $times = array_values(array_filter($times, fn($t) => $t > $window));

    $underLimit = count($times) < $maxPerMinute;

    // Only allowed requests use up the budget, so one noisy client behind a
    // shared IP (office NAT) is held at the limit instead of locking everyone
    // out for as long as it keeps retrying.
    if ($underLimit) {
        $times[] = $now;
    }
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, implode(',', $times));
    fflush($fh);
    @flock($fh, LOCK_UN);
    fclose($fh);

    return $underLimit;
}

/**
 * Rate-limit key for the caller's IP, for endpoints where client_id is
 * caller-chosen (credential saves, OAuth starts). IPv6 callers are keyed by
 * their /64: one connection usually owns a whole /64, so keying by the full
 * address would hand an attacker a fresh budget per address.
 */
function rate_limit_ip_key(?string $ip = null): string {
    $ip = $ip ?? (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $bin = @inet_pton($ip);
    if ($bin === false) {
        return 'ip:unknown';
    }
    if (strlen($bin) === 16) {
        // IPv4-mapped (::ffff:a.b.c.d) is really an IPv4 caller: key it as one,
        // or every such caller would share the single all-zero /64.
        if (substr($bin, 0, 12) === hex2bin('00000000000000000000ffff')) {
            return 'ip:' . inet_ntop(substr($bin, 12));
        }
        return 'ip6:' . bin2hex(substr($bin, 0, 8));
    }
    return 'ip:' . $ip;
}

/**
 * Enforce rate limit or fail with 429 Too Many Requests.
 * 
 * Call this at the start of endpoints that need rate limiting.
 */
function rate_limit_or_fail(string $client_id, int $maxPerMinute = 60): void {
    if (!rate_limit_check($client_id, $maxPerMinute)) {
        header('Retry-After: 60');
        api_error('Rate limit exceeded', 'rate_limited', 429);
    }
}

/**
 * Clean up stale rate limit cache files older than 1 hour.
 *
 * Call this periodically (e.g., daily cron) to prevent cache bloat.
 */
function cleanup_rate_limit_cache(): void {
    $cacheDir = __DIR__ . '/cache';
    if (!is_dir($cacheDir)) {
        return;
    }

    $cutoff = time() - 3600;  // 1 hour ago

    foreach (glob($cacheDir . '/rl_*.txt') as $file) {
        if (@filemtime($file) < $cutoff) {
            @unlink($file);
        }
    }
}

// -------------------------------------------------------------------------
// Click-to-Call intent bridge
//
// The problem: on the softphone_call_done webhook, PhoneBurner gives us the
// agent's pb_user_id and the dialed phone number, but NOT the extension's
// client_id (needed to load HubSpot tokens) or the HubSpot task_id (needed
// to complete the task on disposition). PhoneBurner drops arbitrary
// custom_data we try to pass through — confirmed empirically 2026-07-08.
//
// The bridge: at CTC-click time, softphone_auth_code.php writes an "intent"
// record to disk keyed by (pb_user_id, normalized phone). When the webhook
// fires, softphone_call_done.php looks up the record, pulls out client_id
// + task_id, completes the task, and consumes the record.
//
// FIFO queue on the same key:
//   Same (pb_user_id, phone) pair can have multiple pending intents if a
//   customer clicks CTC on two tasks that share a phone number back-to-
//   back. Since PhoneBurner's softphone is single-call-per-agent, calls
//   disposition in the order they were dialed — we consume the OLDEST
//   pending intent on each webhook. Correct by construction.
//
// Cleanup without cron:
//   1. Consume path — the webhook removes the consumed entry and deletes
//      the file when empty.
//   2. Write path — before appending, prune stale entries (> 24h old) from
//      the same file.
//   3. Sweep-on-write — every N writes, do a directory sweep to catch
//      files with only stale entries (customer clicked CTC but never
//      completed the call).
//
// Audit log:
//   Consumed intents append event_type=ctc_task_completed to the existing
//   metrics/crm_usage-YYYY-MM-DD.log — inherits the daily-rotation +
//   logrotate retention that's already in place. No new log surface.
// -------------------------------------------------------------------------

/**
 * Directory for CTC intent files. Co-located with tokens because they
 * share sensitivity (bridge between the customer's PB identity and their
 * extension client_id).
 */
function ctc_intents_dir(): string
{
    $dir = tokens_base_dir() . '/ctc_intents';
    ensure_dir_secure($dir);
    return $dir;
}

/**
 * Normalize a phone number for use as a lookup key. Strips everything
 * except digits — the same input format the softphone sees and the same
 * shape softphone_call_done receives.
 */
function ctc_normalize_phone(string $phone): string
{
    $digits = preg_replace('/\D/', '', (string)$phone);
    // Canonicalize to the 10-digit US number so the intent key matches whether
    // the source had a country code or not. The CTC pill's number is scraped
    // from the CRM DOM (which may omit +1 — e.g. Forth shows "615-265-0077"),
    // while PhoneBurner's call-done webhook returns E.164 ("+16152650077"). Both
    // must produce the same key or the intent orphans and the call never logs.
    if (strlen($digits) === 11 && $digits[0] === '1') {
        $digits = substr($digits, 1);
    }
    return $digits;
}

/**
 * Build the intent file path for a given (pb_user_id, phone) pair.
 * Returns null if the sanitized inputs would produce an invalid path.
 */
function ctc_intent_file_path(string $pb_user_id, string $phone): ?string
{
    $normalizedPhone = ctc_normalize_phone($phone);
    if ($pb_user_id === '' || $normalizedPhone === '') {
        return null;
    }
    $userHash = substr(hash('sha256', (string)$pb_user_id), 0, 12);
    $filename = $userHash . '_' . $normalizedPhone . '.json';
    return ctc_intents_dir() . '/' . $filename;
}

/**
 * Read + decode the JSON array at the intent path. Returns [] if the file
 * doesn't exist or is unparseable (never null — callers append to the result).
 */
function ctc_intent_read_file(string $path): array
{
    if (!is_file($path)) return [];
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') return [];
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * Prune entries older than TTL from an intent list. Called on every write
 * and consume so stale entries don't accumulate on a busy shared phone.
 */
function ctc_intent_prune_stale(array $intents, int $ttlSec = 86400): array
{
    $cutoff = time() - $ttlSec;
    return array_values(array_filter($intents, function ($entry) use ($cutoff) {
        $mintedAt = isset($entry['minted_at']) ? (int)$entry['minted_at'] : 0;
        return $mintedAt >= $cutoff;
    }));
}

/**
 * Write a new CTC intent onto the FIFO queue at (pb_user_id, phone).
 *
 * The intent record carries `crm_name` so the webhook consumer can
 * dispatch to the right provider's task-completer without inferring
 * from context. Currently only "hubspot" is implemented on the consume
 * side, but the storage layer is CRM-agnostic — adding Close / Apollo
 * task completion later means adding a new dispatch case in
 * softphone_call_done.php + a new completer helper, not changing the
 * intent shape or key structure. See CRMS.md for the walkthrough.
 *
 * The (pb_user_id, phone) key is CRM-agnostic by construction — pb_user_id
 * is the PhoneBurner agent identity and stays stable across CRMs, so a
 * single customer with HubSpot + Close both connected would land distinct
 * intents at the same key correctly (FIFO consume, each dispatched to its
 * own provider).
 *
 * @return bool true on write success, false on missing inputs / IO failure.
 */
function ctc_intent_write(
    string $pb_user_id,
    string $phone,
    string $client_id,
    string $task_id,
    string $crm_name,
    string $crm_id = ''
): bool {
    $path = ctc_intent_file_path($pb_user_id, $phone);
    // Need client_id + crm_name, plus at least ONE actionable id: task_id (for
    // task-completion CRMs like HubSpot) or crm_id (for call-logging CRMs like
    // Forth). An intent with neither has nothing for the webhook to act on.
    if ($path === null || $client_id === '' || $crm_name === '' || ($task_id === '' && $crm_id === '')) {
        return false;
    }

    $existing = ctc_intent_read_file($path);
    $existing = ctc_intent_prune_stale($existing);

    $existing[] = [
        'client_id'  => $client_id,
        'task_id'    => $task_id,
        'crm_name'   => $crm_name,
        'crm_id'     => $crm_id,
        'minted_at'  => time(),
    ];

    // atomic_write_json enforces 0600 file perms. Directory is 0700 via
    // ensure_dir_secure in ctc_intents_dir().
    try {
        atomic_write_json($path, $existing);
    } catch (\Throwable $e) {
        _pb_write_api_log('ctc_intent.write_error', ['message' => $e->getMessage()]);
        return false;
    }

    // Rate-limited directory sweep. Every ~20 writes, scan the whole
    // directory for files whose youngest entry is stale and delete them.
    // Catches the "customer clicked CTC then closed the tab" long tail
    // without needing cron. Cheap: bounded by intent-file count, which
    // stays small even at 1000+ CTC clicks/day (files are consumed by
    // webhooks or pruned by same-key writes).
    if (random_int(0, 19) === 0) {
        ctc_intent_sweep_stale_files();
    }

    return true;
}

/**
 * Consume the oldest pending intent at (pb_user_id, phone).
 *
 * Returns the popped intent (with client_id + task_id) on hit, null on miss.
 * Deletes the file when the queue is empty; otherwise rewrites it.
 * Prunes stale entries as a side effect.
 */
function ctc_intent_consume(string $pb_user_id, string $phone): ?array
{
    $path = ctc_intent_file_path($pb_user_id, $phone);
    if ($path === null) return null;

    $intents = ctc_intent_read_file($path);
    $intents = ctc_intent_prune_stale($intents);

    if (empty($intents)) {
        // File exists but all entries stale — clean it up.
        if (is_file($path)) @unlink($path);
        return null;
    }

    $popped = array_shift($intents);

    if (empty($intents)) {
        // Last entry consumed — delete the file rather than write an empty array.
        @unlink($path);
    } else {
        try {
            atomic_write_json($path, $intents);
        } catch (\Throwable $e) {
            // Consume already computed; if the rewrite fails, the file is left
            // with the OLD contents including the just-consumed entry. That
            // would let the same webhook double-fire task completion on a
            // retry. Log loud so we notice.
            _pb_write_api_log('ctc_intent.consume_rewrite_error', ['message' => $e->getMessage()]);
        }
    }

    return $popped;
}

/**
 * Directory-wide sweep. Deletes any intent file whose newest entry is
 * older than the TTL. Called opportunistically from ctc_intent_write to
 * clean up orphaned intents without a cron.
 */
function ctc_intent_sweep_stale_files(int $ttlSec = 86400): void
{
    $dir = ctc_intents_dir();
    $files = @glob($dir . '/*.json') ?: [];
    $cutoff = time() - $ttlSec;

    foreach ($files as $file) {
        $intents = ctc_intent_read_file($file);
        if (empty($intents)) {
            @unlink($file); // empty file — nothing to protect
            continue;
        }
        // Find newest minted_at in the file.
        $newest = 0;
        foreach ($intents as $entry) {
            $ts = isset($entry['minted_at']) ? (int)$entry['minted_at'] : 0;
            if ($ts > $newest) $newest = $ts;
        }
        if ($newest < $cutoff) {
            @unlink($file);
        }
    }
}