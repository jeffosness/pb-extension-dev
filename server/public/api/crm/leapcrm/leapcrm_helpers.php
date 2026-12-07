<?php
// server/public/api/crm/leapcrm/leapcrm_helpers.php
//
// Shared Leap CRM API helpers (GH #292). Used by:
//   - save_credentials.php  (validate + store the pasted API key)
//
// Leap API base: https://api.jobprogress.com/api/v3/ (Leap was JobProgress;
// the API and web app still live on jobprogress.com).
// Auth: long-lived bearer token an admin generates in Leap under
//       Settings > Developer, sent as `Authorization: Bearer <token>`.
// Docs: https://docs.api.jobprogress.com/
// Limits: 60 requests/minute by default (plan-dependent, 429 beyond),
//         max 100 items per page.
// Errors: {"message":"Unauthenticated."} on a bad token (401), otherwise
//         {"error":{"status_code":N,"message":"..."}}. describe_api_failure()
//         reads both shapes.
//
// NOTE: loaded by bootstrap-context endpoints (api_log / api_error available).
// A future call logger must not use the *_or_fail helpers here: api_error()
// would exit non-200 and make PhoneBurner retry the webhook (see
// forth_helpers.php for the same rule).

if (!defined('LEAPCRM_API_BASE')) {
  define('LEAPCRM_API_BASE', 'https://api.jobprogress.com/api/v3/');
}

/**
 * GET request to the Leap API with bearer auth.
 * Returns [$httpCode, $jsonArray, $rawBody, $info] where $info is
 * describe_api_failure-ready (http_code, raw_body, curl_error), matching
 * forth_api_get_json's tuple.
 */
function leapcrm_api_get_json(string $apiKey, string $path, int $timeout = 20): array {
  $ch = curl_init(LEAPCRM_API_BASE . ltrim($path, '/'));
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
      'Authorization: Bearer ' . $apiKey,
      'Accept: application/json',
    ],
    CURLOPT_TIMEOUT => $timeout,
  ]);
  $raw  = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $err  = curl_error($ch);
  curl_close($ch);
  $json = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
  $info = ['http_code' => $code, 'raw_body' => is_string($raw) ? $raw : ''];
  if ($err !== '') $info['curl_error'] = $err;
  return [$code, $json, $raw, $info];
}

/**
 * True when a pasted key has the shape of a Leap token: non-empty, no
 * whitespace or control characters (it goes into an HTTP header), and only
 * the characters a bearer token / JWT uses.
 */
function leapcrm_api_key_shape_ok(string $apiKey): bool {
  return $apiKey !== '' && strlen($apiKey) <= 4096
    && (bool)preg_match('#^[A-Za-z0-9._~+/=-]+$#', $apiKey);
}

/**
 * Decide what a key-check response means. The check calls
 * GET /workflow/stages?limit=1 — every key that can launch a session must be
 * able to read stages, so a 2xx with a `data` list proves the key works.
 *
 * Returns null when the key is good, otherwise the error to show the user:
 *   ['http' => int, 'code' => string, 'message' => string, 'transient' => bool]
 */
function leapcrm_key_check_outcome(int $httpCode, $json): ?array {
  if ($httpCode >= 200 && $httpCode < 300) {
    if (is_array($json) && isset($json['data']) && is_array($json['data'])) {
      return null;
    }
    // Leap answered "OK" with a body we don't recognize: don't save a key we
    // can't confirm, and don't tell the user to retry something that won't
    // change. Distinct code so it's findable in the logs.
    return [
      'http' => 502, 'code' => 'unexpected_response', 'transient' => false,
      'message' => 'Leap accepted the key but answered in a way we don\'t recognize. Please contact PhoneBurner support.',
    ];
  }
  if ($httpCode === 401) {
    return [
      'http' => 401, 'code' => 'unauthorized', 'transient' => false,
      'message' => 'Leap rejected this API key. Generate a new one in Leap under Settings > Developer (admin users only) and paste it again.',
    ];
  }
  if ($httpCode === 403) {
    return [
      'http' => 403, 'code' => 'forbidden', 'transient' => false,
      'message' => 'Leap accepted this key but won\'t let it read your pipeline stages. Generate the key from a Leap admin account and paste it again.',
    ];
  }
  if ($httpCode === 429) {
    return [
      'http' => 429, 'code' => 'rate_limited', 'transient' => true,
      'message' => 'Leap is rate-limiting requests right now. Wait a minute and try again.',
    ];
  }
  // 0 (couldn't connect / timeout), 5xx, anything else.
  return [
    'http' => 502, 'code' => 'upstream_error', 'transient' => true,
    'message' => 'Could not reach Leap to verify the key. Please try again in a minute.',
  ];
}

/**
 * Check a pasted API key against Leap. On failure: logs Leap's own error text
 * and api_error()s with a message the popup can show. Bootstrap context only.
 */
function leapcrm_validate_key_or_fail(string $client_id, string $apiKey): void {
  $t0 = microtime(true);
  [$code, $json, , $info] = leapcrm_api_get_json($apiKey, 'workflow/stages?limit=1');
  $ms = (int) round((microtime(true) - $t0) * 1000);

  $outcome = leapcrm_key_check_outcome($code, $json);

  if ($outcome !== null) {
    $fail = describe_api_failure($info, $json);
    api_log('leapcrm_validate_key.error', [
      'client_id_hash' => substr(hash('sha256', $client_id), 0, 12),
      'outcome'        => $outcome['code'],
      'status'         => $fail['status'],
      'ms'             => $ms,
      'provider_msg'   => $fail['message'],
      'response'       => $fail['response'],
      'body_snippet'   => $fail['body_snippet'],
      'curl_error'     => $fail['curl_error'],
    ]);
    api_error($outcome['message'], $outcome['code'], $outcome['http'], ['provider_msg' => $fail['message']]);
  }

  api_log('leapcrm_validate_key.ok', [
    'client_id_hash' => substr(hash('sha256', $client_id), 0, 12),
    'ms'             => $ms,
  ]);
}
