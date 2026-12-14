<?php
/**
 * Smart Donation - Python Semantic Matching API HTTP Client
 *
 * Communicates with the isolated FastAPI semantic matching service using cURL
 * (with stream fallback) and strict short timeouts.
 * Any connection, timeout, or JSON error is handled gracefully so the
 * existing PHP application never crashes or loses user data.
 */

/**
 * Resolve the base URL of the Python semantic matching service.
 */
function getMatchingApiBaseUrl(): string
{
    $envUrl = getenv('SMART_DONATION_MATCHING_API_URL');
    if (is_string($envUrl) && trim($envUrl) !== '') {
        return rtrim(trim($envUrl), '/');
    }
    return 'http://127.0.0.1:8000';
}

/**
 * Perform a safe GET request to the Python semantic matching service.
 *
 * @param string $path Endpoint path (e.g. '/matches/donation/18')
 * @param int $connectTimeoutSeconds Connection timeout in seconds
 * @param int $responseTimeoutSeconds Total request timeout in seconds
 * @return array{available: bool, status_code: int, data: ?array, error: ?string}
 */
function callMatchingApi(string $path, int $connectTimeoutSeconds = 2, int $responseTimeoutSeconds = 10): array
{
    $url = getMatchingApiBaseUrl() . '/' . ltrim($path, '/');
    $statusCode = 0;
    $rawBody = false;
    $errorMsg = null;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            error_log("Matching API client: curl_init failed for {$url}");
            return ['available' => false, 'status_code' => 0, 'data' => null, 'error' => 'Service client unavailable'];
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $connectTimeoutSeconds,
            CURLOPT_TIMEOUT        => $responseTimeoutSeconds,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);

        $rawBody = curl_exec($ch);
        $curlErrno = curl_errno($ch);
        $curlError = curl_error($ch);
        $statusCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rawBody === false || $curlErrno !== 0) {
            error_log("Matching API client error ({$curlErrno}) on {$url}: {$curlError}");
            return ['available' => false, 'status_code' => $statusCode, 'data' => null, 'error' => 'Semantic matching service unreachable'];
        }
    } else {
        $context = stream_context_create([
            'http' => [
                'method'          => 'GET',
                'timeout'         => $responseTimeoutSeconds,
                'ignore_errors'   => true,
                'header'          => "Accept: application/json\r\n",
            ],
        ]);
        $rawBody = @file_get_contents($url, false, $context);
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $hdr) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $hdr, $m)) {
                    $statusCode = (int)$m[1];
                }
            }
        }
        if ($rawBody === false) {
            error_log("Matching API stream error on {$url}");
            return ['available' => false, 'status_code' => $statusCode, 'data' => null, 'error' => 'Semantic matching service unreachable'];
        }
    }

    if ($statusCode !== 200) {
        error_log("Matching API non-200 status ({$statusCode}) from {$url}");
        return ['available' => false, 'status_code' => $statusCode, 'data' => null, 'error' => 'Semantic matching service returned an error'];
    }

    $decoded = json_decode($rawBody, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded) || !isset($decoded['matches']) || !is_array($decoded['matches'])) {
        error_log("Matching API invalid JSON payload from {$url}");
        return ['available' => false, 'status_code' => $statusCode, 'data' => null, 'error' => 'Invalid matching response format'];
    }

    return [
        'available'   => true,
        'status_code' => $statusCode,
        'data'        => $decoded,
        'error'       => null,
    ];
}

/**
 * Fetch ranked matching organizational needs for a given donation ID.
 */
function fetchDonationMatches(int $donationId, int $limit = 6): array
{
    if ($donationId <= 0) {
        return ['available' => false, 'status_code' => 400, 'data' => null, 'error' => 'Invalid donation ID'];
    }
    $limit = max(1, min(20, $limit));
    return callMatchingApi("/matches/donation/{$donationId}?limit={$limit}");
}

/**
 * Fetch ranked matching available donations for a given organizational need ID.
 */
function fetchNeedMatches(int $needId, int $limit = 6): array
{
    if ($needId <= 0) {
        return ['available' => false, 'status_code' => 400, 'data' => null, 'error' => 'Invalid need ID'];
    }
    $limit = max(1, min(20, $limit));
    return callMatchingApi("/matches/need/{$needId}?limit={$limit}");
}
