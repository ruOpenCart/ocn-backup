<?php
declare(strict_types=1);

namespace OcnBackup;

use RuntimeException;

final class CloudHttp {
    public static function send(string $method, string $url, array $headers, string $body): array {
        if (getenv('OCN_CLOUD_MODE') !== 'live' || PHP_SAPI !== 'cli' || !str_starts_with($url, 'https://')
            || preg_match('/[\r\n]/', implode('', $headers))) {
            throw new RuntimeException('offline');
        }
        $curl = curl_init($url);
        $response = '';
        $delay = 0;
        curl_setopt_array($curl, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$delay): int {
                if (stripos($line, 'Retry-After:') === 0) {
                    $value = trim(substr($line, 12));
                    $delay = ctype_digit($value) ? (int)$value : max(0, strtotime($value) - time());
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$response): int {
                if (strlen($response) + strlen($chunk) > 5242880) {
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            }
        ]);
        if ($body !== '') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $ok = curl_exec($curl);
        $status = $ok ? curl_getinfo($curl, CURLINFO_RESPONSE_CODE) : 0;
        // Disk returns a signed storage URL. Never forward OAuth headers or allow arbitrary redirects.
        if ($status === 302 && $method === 'GET' && !$headers && $body === ''
            && preg_match('~^https://downloader\.(?:disk|dst)\.yandex\.ru(?::443)?/~D', $url)) {
            $location = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
            if (is_string($location) && preg_match('~^https://mds\.storage\.yandex\.net(?::443)?/[^\x00-\x20\x7f\\\\#]+$~D', $location)) {
                return self::send('GET', $location, [], '');
            }
        }
        return [$status, $response, $delay];
    }

    public static function oauth(string $url, array $headers, array $form): array {
        if ($form) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        [$code, $body] = self::send('POST', $url, $headers, http_build_query($form));
        return self::oauthResult($code, $body);
    }

    private static function oauthResult(int $code, string $body): array {
        // Never expose provider diagnostics, even when they contain credentials.
        if ($code === 0 || $code === 408 || $code === 429 || ($code >= 500 && $code < 600)) {
            throw new RuntimeException('paused');
        }
        $result = trim($body) === '' ? [] : json_decode($body, true, 16);
        if ($code < 200 || $code >= 300) {
            if (in_array($code, [400,401], true) && ($result['error'] ?? null) === 'invalid_grant') {
                return ['error'=>'invalid_grant'];
            }
            if (in_array($result['error'] ?? null, ['temporarily_unavailable','server_error'], true)) {
                throw new RuntimeException('paused');
            }
            throw new RuntimeException('oauth');
        }
        if (!is_array($result)) throw new RuntimeException('paused');
        return $result;
    }
}
