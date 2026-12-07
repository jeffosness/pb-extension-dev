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
// Errors: {"error":{"status_code":N,"message":"..."}} — describe_api_failure()
//         picks up error.message.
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
 * Pull the Leap company id out of a GET /company/users response.
 * Every user record carries company_id; the token's own user is a hidden API
 * user that isn't listed, so we read it from whichever user comes back first.
 * Returns 0 when the shape isn't what we expect.
 */
function leapcrm_company_id_from_users($json): int {
  if (!is_array($json) || !isset($json['data']) || !is_array($json['data'])) return 0;
  foreach ($json['data'] as $user) {
    if (is_array($user) && !empty($user['company_id'])) {
      return (int)$user['company_id'];
    }
  }
  return 0;
}

/**
 * Check a pasted API key against Leap and return the company id it belongs to.
 * On a rejected key or transport failure: logs Leap's own error text and
 * api_error()s with it, so the popup shows the user why. Bootstrap context only.
 */
function leapcrm_validate_key_or_fail(string $client_id, string $apiKey): int {
  $t0 = microtime(true);
  [$code, $json, , $info] = leapcrm_api_get_json($apiKey, 'company/users?limit=1');
  $ms = (int) round((microtime(true) - $t0) * 1000);

  $companyId = ($code >= 200 && $code < 300) ? leapcrm_company_id_from_users($json) : 0;

  if ($companyId <= 0) {
    $fail = describe_api_failure($info, $json);
    api_log('leapcrm_validate_key.error', [
      'client_id_hash' => substr(hash('sha256', $client_id), 0, 12),
      'status'         => $fail['status'],
      'ms'             => $ms,
      'provider_msg'   => $fail['message'],
      'response'       => $fail['response'],
      'body_snippet'   => $fail['body_snippet'],
      'curl_error'     => $fail['curl_error'],
    ]);

    if ($code === 401 || $code === 403) {
      api_error('Leap rejected this API key. Generate a new one in Leap under Settings > Developer (admin users only) and paste it again.', 'unauthorized', 401, ['provider_msg' => $fail['message']]);
    }
    if ($code === 429) {
      api_error('Leap is rate-limiting requests right now. Wait a minute and try again.', 'rate_limited', 429);
    }
    api_error('Could not verify the API key with Leap. Please try again.', 'upstream_error', 502, ['provider_msg' => $fail['message']]);
  }

  api_log('leapcrm_validate_key.ok', [
    'client_id_hash' => substr(hash('sha256', $client_id), 0, 12),
    'ms'             => $ms,
  ]);
  return $companyId;
}
