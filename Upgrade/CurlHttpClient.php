<?php

namespace Modules\McpServer\Upgrade;

/**
 * HTTPS-only client for GitHub. Redirects are followed by hand so that every
 * hop is checked against the host allowlist; TLS verification is never relaxed.
 */
final class CurlHttpClient implements HttpClient
{
    private const MAX_REDIRECTS = 5;
    private const QUICK_TIMEOUT_SECONDS = 30;
    private const DOWNLOAD_TIMEOUT_SECONDS = 180;

    public static function isAllowedUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
        ) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        return $host === 'api.github.com'
            || $host === 'github.com'
            || (strlen($host) > strlen('.githubusercontent.com') && substr($host, -strlen('.githubusercontent.com')) === '.githubusercontent.com');
    }

    public function get(string $url, int $maxBytes): string
    {
        $handle = fopen('php://temp', 'w+b');
        $this->fetch($url, $handle, $maxBytes, ['Accept: application/vnd.github+json'], self::QUICK_TIMEOUT_SECONDS);
        rewind($handle);
        $body = (string) stream_get_contents($handle);
        fclose($handle);

        return $body;
    }

    public function download(string $url, string $destination, int $maxBytes): void
    {
        $handle = @fopen($destination, 'wb');
        if ($handle === false) {
            throw new UpgradeException('Cannot write the download to the work directory.');
        }

        try {
            $this->fetch($url, $handle, $maxBytes, [], self::DOWNLOAD_TIMEOUT_SECONDS);
        } catch (\Throwable $e) {
            fclose($handle);
            @unlink($destination);
            throw $e;
        }

        fclose($handle);
    }

    /** @param resource $handle @param list<string> $headers */
    private function fetch(string $url, $handle, int $maxBytes, array $headers, int $timeout): void
    {
        if (!function_exists('curl_init')) {
            throw new UpgradeException('The PHP curl extension is not available.');
        }

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if (!self::isAllowedUrl($url)) {
                throw new UpgradeException('Refusing to fetch from an unexpected location ('.$this->hostOf($url).').');
            }

            ftruncate($handle, 0);
            rewind($handle);

            $location = null;
            $tooBig = false;
            $ch = curl_init($url);
            if ($ch === false) {
                throw new UpgradeException('Cannot initialise curl.');
            }

            curl_setopt_array($ch, [
                CURLOPT_FILE => $handle,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'freescout-mcp-upgrade',
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$location) {
                    if (stripos($line, 'location:') === 0) {
                        $location = trim(substr($line, 9));
                    }

                    return strlen($line);
                },
                CURLOPT_NOPROGRESS => false,
                CURLOPT_PROGRESSFUNCTION => static function ($ch, $dlTotal, $dlNow) use ($maxBytes, &$tooBig) {
                    if ($dlNow > $maxBytes) {
                        $tooBig = true;

                        return 1;
                    }

                    return 0;
                },
            ]);

            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = curl_error($ch);

            if ($tooBig) {
                throw new UpgradeException('The download is larger than the allowed '.$maxBytes.' bytes.');
            }
            if ($ok === false) {
                throw new UpgradeException('Download from '.$this->hostOf($url).' failed: '.$error);
            }
            if ($status === 200) {
                return;
            }
            if (in_array($status, [301, 302, 303, 307, 308], true) && is_string($location) && $location !== '') {
                $url = $location;

                continue;
            }

            throw self::statusFailure($this->hostOf($url), $status);
        }

        throw new UpgradeException('Too many redirects.');
    }

    /** The HTTP status is kept as the exception code so callers can tell, say, a 404 from a 503. */
    public static function statusFailure(string $host, int $status): UpgradeException
    {
        return new UpgradeException('Download from '.$host.' failed with HTTP '.$status.'.', $status);
    }

    private function hostOf(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : 'unknown host';
    }
}
