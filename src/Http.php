<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * Minimal HTTP GET with timeout and retries. Replaceable in tests.
 */
class Http
{
    /** Largest response read; the stats, version-check and feed are all well under this. */
    private const MAX_BYTES = 5 * 1024 * 1024;

    /** @param non-empty-string $userAgent */
    public function __construct(
        private readonly string $userAgent,
        private readonly int $timeout = 10,
        private readonly int $retries = 1,
        private readonly int $backoffSeconds = 2,
    ) {}

    /**
     * @return array{status: int, body: string, error: ?string}
     */
    public function get(string $url): array
    {
        $attempt = 0;
        $last = ['status' => 0, 'body' => '', 'error' => 'not attempted'];
        while ($attempt <= $this->retries) {
            if ($attempt > 0) {
                sleep($this->backoffSeconds * (2 ** ($attempt - 1)));
            }
            $last = $this->once($url);
            if ($last['error'] === null && $last['status'] >= 200 && $last['status'] < 300) {
                return $last;
            }
            // 4xx other than 429 won't get better with a retry.
            if ($last['status'] >= 400 && $last['status'] < 500 && $last['status'] !== 429) {
                return $last;
            }
            $attempt++;
        }
        return $last;
    }

    /** @return array{status: int, body: string, error: ?string} */
    protected function once(string $url): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => 'could not start the request'];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_USERAGENT => $this->userAgent,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => fn($ch, int $downTotal, int $down): int => $down > self::MAX_BYTES ? 1 : 0,
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $body === false ? (curl_error($ch) ?: 'request failed') : null;
        curl_close($ch);
        if ($error === null && ($status < 200 || $status >= 300)) {
            $error = "HTTP {$status}";
        }
        return ['status' => $status, 'body' => is_string($body) ? $body : '', 'error' => $error];
    }
}
