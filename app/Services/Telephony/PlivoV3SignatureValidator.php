<?php

namespace App\Services\Telephony;

use Illuminate\Http\Request;

/**
 * Validates Plivo V3 webhook signatures using HMAC-SHA256 and timing-safe comparison.
 *
 * Implements Plivo's documented V3 specification (matching Plivo\Util\v3SignatureValidation
 * while remaining compatible with PHP 8.3 without deprecated utf8_encode() calls or
 * unsafe array-parameter mutations).
 */
class PlivoV3SignatureValidator
{
    public function verifyRequest(Request $request, ?string $authToken = null): bool
    {
        $token = $authToken ?? (string) config('services.plivo.auth_token', '');
        if ($token === '') {
            return false;
        }

        $signature = (string) $request->header('X-Plivo-Signature-V3', '');
        $nonce = (string) $request->header('X-Plivo-Signature-V3-Nonce', '');

        if ($signature === '' || $nonce === '') {
            return false;
        }

        $method = strtoupper($request->getMethod());
        if (! in_array($method, ['GET', 'POST'], true)) {
            return false;
        }

        $canonicalUri = $this->resolveCanonicalUrl($request);
        $postParams = $method === 'POST' ? $request->request->all() : [];

        return $this->verify($method, $canonicalUri, $nonce, $token, $signature, $postParams);
    }

    /**
     * Resolve the canonical externally visible URL for V3 signature verification.
     *
     * When PLIVO_WEBHOOK_BASE_URL is configured (recommended behind TLS-terminating tunnels
     * or load balancers), its scheme/host/port replace any HTTP Host/proto headers.
     * Otherwise Laravel's Request::getSchemeAndHttpHost() is used, honoring forwarded
     * headers only when the client IP matches config('myconnect.trusted_proxies').
     */
    public function resolveCanonicalUrl(Request $request): string
    {
        $configuredBase = trim((string) config('services.plivo.webhook_base_url', ''));

        if ($configuredBase !== '') {
            return rtrim($configuredBase, '/').$request->getRequestUri();
        }

        return $request->getSchemeAndHttpHost().$request->getRequestUri();
    }

    /**
     * Validate a Plivo V3 signature for arbitrary method/URI/params (used by tests & middleware).
     *
     * @param  array<string, mixed>  $params
     */
    public function verify(
        string $method,
        string $uri,
        string $nonce,
        string $authToken,
        string $v3SignatureHeader,
        array $params = [],
    ): bool {
        if ($authToken === '' || $nonce === '' || $v3SignatureHeader === '') {
            return false;
        }

        $method = strtoupper($method);
        if (! in_array($method, ['GET', 'POST'], true)) {
            return false;
        }

        $expected = $this->computeSignature($method, $uri, $nonce, $authToken, $params);
        if ($expected === null) {
            return false;
        }

        foreach (explode(',', $v3SignatureHeader) as $candidate) {
            if (hash_equals($expected, trim($candidate))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compute the base64-encoded HMAC-SHA256 Plivo V3 signature.
     *
     * @param  array<string, mixed>  $params
     */
    public function computeSignature(
        string $method,
        string $uri,
        string $nonce,
        string $authToken,
        array $params = [],
    ): ?string {
        $parsed = parse_url($uri);
        if (! is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host'])) {
            return null;
        }

        $stringified = [];
        foreach ($params as $key => $value) {
            if (is_array($value)) {
                $stringified[(string) $key] = array_map(fn ($item) => (string) $item, $value);
            } else {
                $stringified[(string) $key] = (string) $value;
            }
        }

        $baseUrl = match (strtoupper($method)) {
            'GET' => $this->constructGetUrl($parsed, $stringified, true),
            'POST' => $this->constructPostUrl($parsed, $stringified),
            default => null,
        };

        if ($baseUrl === null) {
            return null;
        }

        $raw = hash_hmac('sha256', $baseUrl.'.'.$nonce, $authToken, true);

        return base64_encode($raw);
    }

    /**
     * @param  array<string, mixed>  $parsedUri
     * @param  array<string, mixed>  $params
     */
    private function constructGetUrl(array $parsedUri, array $params, bool $emptyPostParams = true): string
    {
        $baseUrl = $parsedUri['scheme'].'://'.$parsedUri['host'];
        if (isset($parsedUri['port'])) {
            $baseUrl .= ':'.$parsedUri['port'];
        }
        if (isset($parsedUri['path'])) {
            $baseUrl .= $parsedUri['path'];
        }

        if (isset($parsedUri['query']) && $parsedUri['query'] !== '') {
            $params = array_merge_recursive($params, $this->getMapFromQuery((string) $parsedUri['query']));
        }

        $queryString = $this->getSortedQueryString($params);
        if (strlen($queryString) > 0 || ! $emptyPostParams) {
            $baseUrl .= '?'.$queryString;
        }
        if (strlen($queryString) > 0 && ! $emptyPostParams) {
            $baseUrl .= '.';
        }

        return $baseUrl;
    }

    /**
     * @param  array<string, mixed>  $parsedUri
     * @param  array<string, mixed>  $params
     */
    private function constructPostUrl(array $parsedUri, array $params): string
    {
        $baseUrl = $this->constructGetUrl($parsedUri, [], count($params) === 0);

        return $baseUrl.$this->getSortedParamsString($params);
    }

    /**
     * @return array<string, list<string>>
     */
    private function getMapFromQuery(string $queryString): array
    {
        $queryMap = [];
        foreach (explode('&', $queryString) as $param) {
            if ($param === '') {
                continue;
            }
            $parts = explode('=', $param, 2);
            $key = $parts[0];
            $value = $parts[1] ?? '';
            $queryMap[$key][] = $value;
        }

        return $queryMap;
    }

    /**
     * @param  array<string, mixed>  $queryMap
     */
    private function getSortedQueryString(array $queryMap): string
    {
        $pairs = [];
        ksort($queryMap, SORT_NATURAL);

        foreach ($queryMap as $key => $value) {
            if (is_array($value)) {
                $sorted = $value;
                sort($sorted, SORT_NATURAL);
                foreach ($sorted as $val) {
                    $pairs[] = ((string) $key).'='.((string) $val);
                }
            } else {
                $pairs[] = ((string) $key).'='.((string) $value);
            }
        }

        return implode('&', $pairs);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function getSortedParamsString(array $params): string
    {
        $keys = array_keys($params);
        sort($keys, SORT_NATURAL);
        $chunks = [];

        foreach ($keys as $key) {
            $value = $params[$key];
            if (is_array($value)) {
                $sorted = $value;
                sort($sorted, SORT_NATURAL);
                foreach ($sorted as $val) {
                    $chunks[] = ((string) $key).((string) $val);
                }
            } else {
                $chunks[] = ((string) $key).((string) $value);
            }
        }

        return implode('', $chunks);
    }
}
