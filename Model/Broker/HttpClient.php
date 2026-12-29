<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Broker;

// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged -- Use native HTTPS streaming with a byte cap.

/**
 * Bounded HTTPS transport for the broker adapters.
 */
class HttpClient
{
    private const MAX_BYTES = 262144;

    /**
     * Request one bounded management response. A payload is used only for a Jolokia attribute read.
     *
     * @param Target $target
     * @param string $path
     * @param int $timeoutMs
     * @param array|null $read
     * @return array
     */
    public function request(
        #[\SensitiveParameter] Target $target,
        string $path,
        int $timeoutMs,
        ?array $read = null
    ): array {
        $handle = curl_init($target->endpoint . $path);
        if ($handle === false) {
            throw new ReadFailure('unreachable');
        }

        $body = '';
        $exceeded = false;
        $options = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => min($timeoutMs, 750),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERNAME => $target->username,
            CURLOPT_PASSWORD => $target->password,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_WRITEFUNCTION => static function (
                \CurlHandle $handle,
                string $chunk
            ) use (
                &$body,
                &$exceeded
            ): int {
                $length = strlen($chunk);
                if (strlen($body) + $length > self::MAX_BYTES) {
                    $exceeded = true;
                    return 0;
                }
                $body .= $chunk;
                return $length;
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[constant('CURLOPT_PROTOCOLS_STR')] = 'HTTPS';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        if ($target->caFile !== null) {
            $options[CURLOPT_CAINFO] = $target->caFile;
        }
        if ($read !== null) {
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
            $options[CURLOPT_HTTPHEADER][] = 'Origin: ' . $this->origin($target->endpoint);
            $options[CURLOPT_POSTFIELDS] = json_encode(['type' => 'read'] + $read, JSON_THROW_ON_ERROR);
        }

        try {
            if (!curl_setopt_array($handle, $options)) {
                throw new ReadFailure('invalid_configuration');
            }
            $success = curl_exec($handle);
            $error = curl_errno($handle);
            $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        } finally {
            unset($handle);
        }

        if (!$success) {
            throw new ReadFailure($exceeded ? 'response_too_large' : match ($error) {
                CURLE_OPERATION_TIMEDOUT => 'timeout',
                CURLE_SSL_CACERT, CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CACERT_BADFILE => 'tls_failure',
                default => 'unreachable',
            });
        }
        if ($status !== 200) {
            throw ReadFailure::fromStatus($status);
        }

        try {
            $result = json_decode($body, true, 24, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ReadFailure('invalid_response');
        }
        if (!is_array($result) || array_is_list($result)) {
            throw new ReadFailure('invalid_response');
        }

        return $result;
    }

    /**
     * Give Jolokia an Origin on the same HTTPS host.
     *
     * @param string $endpoint
     * @return string
     */
    private function origin(string $endpoint): string
    {
        $parts = parse_url($endpoint);
        return 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
