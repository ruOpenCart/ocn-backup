<?php
declare(strict_types=1);
namespace OcnBackup;

final class NotifyDelivery {
    /** No user-provided endpoints, headers or URLs. Mail uses the local MTA. */
    public static function send(string $channel, string $to, string $title, string $body, string $web, string $vault): string {
        if (PHP_SAPI !== 'cli' || getenv('OCN_NOTIFY_LIVE') !== '1') return 'failed';
        if ($channel === 'email') {
            if (!function_exists('mail') || !filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) return 'failed';
            $headers = [
                'MIME-Version'=>'1.0', 'Content-Type'=>'text/plain; charset=UTF-8',
                'Content-Transfer-Encoding'=>'base64'
            ];
            return @mail($to, 'OCN Backup', chunk_split(base64_encode("$title\n\n$body")), $headers) ? 'sent' : 'retry';
        }
        if ($channel !== 'telegram' || !function_exists('curl_init')) return 'failed';
        $path = (string)getenv('OCN_NOTIFY_TELEGRAM_TOKEN_FILE');
        if (!$path || !is_file($path) || realpath($path) !== $path
            || str_starts_with($path, "$web/") || str_starts_with($path, "$vault/")
            || (fileperms(dirname($path)) & 0077)) return 'failed';
        $stream = ControlFile::open($path, 'rb', 'notify');
        try {
            $stat = fstat($stream);
            if (($stat['mode'] & 0077) || $stat['size'] > 150) return 'failed';
            $token = trim(stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
        if (!preg_match('/^[0-9]{5,20}:[A-Za-z0-9_-]{30,100}$/D', $token)) return 'failed';
        $curl = curl_init("https://api.telegram.org/bot$token/sendMessage");
        $response = '';
        try {
            if (!curl_setopt_array($curl, [
                CURLOPT_POST=>true,
                CURLOPT_POSTFIELDS=>http_build_query(['chat_id'=>$to,'text'=>"$title\n$body"]),
                CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>12, CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_WRITEFUNCTION=>static function ($curl, string $bytes) use (&$response): int {
                    if (strlen($response)+strlen($bytes)>65536) return 0;
                    $response .= $bytes;
                    return strlen($bytes);
                }
            ])) return 'failed';
            $success = curl_exec($curl);
            $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
            if (!$success) return 'retry';
            return self::telegramResult($status, $response);
        } finally {
            unset($curl);
        }
    }

    public static function telegramResult(int $status, string $response): string {
        if ($status === 408 || $status === 429 || $status >= 500) return 'retry';
        return $status === 200 && (json_decode($response, true, 12)['ok'] ?? null) === true ? 'sent' : 'failed';
    }
}
