<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Incident;

class Webhook
{
    /**
     * Accept an HTTPS URL on port 443 with a fully qualified DNS host.
     *
     * @param string $url
     * @return string|null
     */
    public function host(string $url): ?string
    {
        if (strlen($url) > 2048 || preg_match('~[^\x21-\x7e]|\\\\~', $url)
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            return null;
        }

        // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged -- Parse a validated absolute HTTPS URL.
        $parts = parse_url($url);
        $host = $parts['host'] ?? null;
        if (!is_string($host) || ($parts['scheme'] ?? null) !== 'https' || ($parts['port'] ?? 443) !== 443
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || isset($parts['query'])
            || strlen($host) > 253 || !preg_match('/\.[a-z][a-z0-9-]*\z/i', $host)
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || preg_match('/\.(?:localhost|local|internal|test|invalid|home|onion)\z/i', $host)
        ) {
            return null;
        }
        return strtolower($host);
    }

    /**
     * Sign and send a minimal event. Response bodies and exception text are discarded.
     *
     * @param array $route
     * @param array $payload
     * @param int $now
     * @return string
     */
    public function send(array $route, array $payload, int $now): string
    {
        $url = $route['url'];
        $host = $this->host($url);
        if ($host === null || !extension_loaded('curl')) {
            return 'invalid_endpoint';
        }

        $addresses = $this->resolve($host);
        if (!$addresses) {
            return 'network';
        }
        foreach ($addresses as $address) {
            // phpcs:ignore PHPCompatibility.Constants.NewConstants -- The package requires PHP 8.3 or later.
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) === false) {
                return 'invalid_endpoint';
            }
        }
        $address = $addresses[random_int(0, count($addresses) - 1)];
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $now . '.' . $body, $route['secret']);
        $headers = [
            'Content-Type: application/json',
            'X-KramKit-Event-Id: ' . $payload['event_id'],
            'X-KramKit-Timestamp: ' . $now,
            'X-KramKit-Signature: sha256=' . $signature,
        ];
        $status = $this->post($url, $host, $address, $body, $headers);
        if ($status >= 200 && $status < 300) {
            return 'sent';
        }
        if ($status >= 300 && $status < 500 && !in_array($status, [408, 425, 429], true)) {
            return 'rejected';
        }
        return $status === 0 ? 'network' : 'deferred';
    }

    /**
     * Resolve the absolute DNS name once before pinning a verified address.
     *
     * @param string $host
     * @return array
     */
    protected function resolve(string $host): array
    {
        return gethostbynamel($host . '.') ?: [];
    }

    /**
     * Verify TLS and pin the connection without redirects, proxies or retained response data.
     *
     * @param string $url
     * @param string $host
     * @param string $address
     * @param string $body
     * @param array $headers
     * @return int
     */
    protected function post(string $url, string $host, string $address, string $body, array $headers): int
    {
        // phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged
        $curl = curl_init($url);
        if ($curl === false) {
            return 0;
        }
        $bodyBytes = 0;
        $headerBytes = 0;
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_RESOLVE => [sprintf('%s:443:%s', $host, $address)],
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 2000,
            CURLOPT_TIMEOUT_MS => 4000,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $chunk) use (&$headerBytes): int {
                $size = strlen($chunk);
                $headerBytes += $size;
                return $headerBytes <= 16384 ? $size : 0;
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$bodyBytes): int {
                $size = strlen($chunk);
                $bodyBytes += $size;
                return $bodyBytes <= 16384 ? $size : 0;
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[constant('CURLOPT_PROTOCOLS_STR')] = 'https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }

        if (!curl_setopt_array($curl, $options) || curl_exec($curl) === false) {
            return 0;
        }
        return (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        // phpcs:enable Magento2.Functions.DiscouragedFunction.Discouraged
    }
}
