<?php
declare(strict_types=1);

namespace OcnBackup;

use Closure;
use RuntimeException;

// Only the local operator can configure a destination. Neither object names
// nor DAV hrefs nor pagination tokens are ever treated as transport URLs.
final class VaultStore {
    public const PROVIDERS = ['s3','minio','webdav','sftp'];
    public const PART = 4194304;
    private string $base;
    private string $dir;
    private bool $s3;
    private int $rate;
    private ?int $used = null;
    private int $quota = 0;

    // Current objects under the OCN prefix, not historical versions or a provider billing quota.
    public function budget(int $additional = 0): array {
        if (!$this->s3) return [];
        if ($this->quota && $additional > 0) {
            self::check($this->used !== null, 'verify');
            self::check($additional <= $this->quota - $this->used, 'quota');
        }
        return ['used'=>$this->used, 'quota'=>$this->quota];
    }
    private array $retention = [];
    private array $responseHeaders = [];
    private ?array $written = null;

    private static function check(bool $ok, string $reason = 'config'): void {
        if (!$ok) throw new RuntimeException($reason);
    }

    public function __construct(public readonly string $provider, private array $config,
        private string $keys, private ?Closure $transport = null) {
        $c = $config;
        $rate = $c['rate_kib'] ?? 0;
        self::check(is_int($rate) && ($rate === 0 || ($rate >= 16 && $rate <= 1048576)));
        $this->rate = $rate * 1024;
        self::check(in_array($provider, self::PROVIDERS, true)
            && is_string($c['host']) && filter_var($c['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && preg_match('~^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*$~D', $c['directory'])
            && preg_match('/^[A-Za-z0-9_@.+-]+$/D', $c['user']));
        $ssh = $provider === 'sftp';
        $port = $c['port'] ?? ($ssh ? 22 : 443);
        self::check(is_int($port) && $port > 0 && $port <= 65535);
        $this->base = ($ssh ? 'sftp://' : 'https://') . $c['host'] . ':' . $port;
        $this->dir = '/' . $c['directory'] . '/';
        if (array_key_exists('nextcloud_user',$c)) {
            $account=$c['nextcloud_user'];
            self::check($provider==='webdav' && is_string($account)
                && preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.@-]{0,127}$/D',$account));
            $this->dir='/remote.php/dav/files/'.rawurlencode($account).$this->dir;
        }
        $this->s3 = in_array($provider, ['s3','minio'], true);
        if (array_key_exists('prefix_bytes', $c)) {
            self::check($this->s3 && is_int($c['prefix_bytes']) && $c['prefix_bytes'] > 0);
            $this->quota = $c['prefix_bytes'];
        }
        if (array_key_exists('object_lock', $c)) {
            $rule = $c['object_lock'];
            self::check($this->s3 && is_array($rule) && count($rule) === 3 && ($rule['acknowledged'] ?? null) === true
                && in_array($rule['mode'] ?? '', ['GOVERNANCE','COMPLIANCE'], true)
                && is_string($rule['until'] ?? null) && strtotime($rule['until']) !== false
                && gmdate('Y-m-d\TH:i:s\Z', strtotime($rule['until'])) === $rule['until']);
            $this->retention = ['mode'=>$rule['mode'], 'until'=>$rule['until']];
        }
        if ($ssh) {
            $pin = $c['host_sha256'] ?? null;
            self::check(is_string($pin));
            if (preg_match('~^SHA256:([a-zA-Z0-9+/]{43})$~D', $pin, $match)) $pin = $match[1] . '=';
            $raw = base64_decode($pin, true);
            self::check($raw !== false && strlen($raw) === 32 && base64_encode($raw) === $pin);
            // Both OpenSSH and libcurl representations must bind the same queue and checkpoint.
            $this->config['host_sha256'] = $pin;
            Vault::privateFile("$keys/sftp.key");
        } else {
            self::check(is_string($c['password']) && $c['password'] !== '' && !str_contains($c['password'], "\0"));
        }
        if ($this->s3) {
            self::check(preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D', $c['bucket'])
                && preg_match('/^[a-z0-9-]+$/D', $c['region']));
            $this->base .= '/' . $c['bucket'];
        }
    }

    private static function valid(string $name): bool {
        return preg_match('/^ocn-[a-f0-9]{32}(?:-[0-9]{8}\.bin|\.end)$/D', $name) === 1;
    }

    // Credentials may rotate without changing the storage location. A change
    // of endpoint, SSH trust anchor, principal or namespace requires a new trial.
    public function target(): string {
        $target = [$this->provider, $this->base, $this->dir, $this->config['user'],
            $this->config['region'] ?? '', $this->config['host_sha256'] ?? ''];
        if ($this->retention) $target[] = $this->retention;
        return hash('sha256', json_encode($target, JSON_THROW_ON_ERROR));
    }

    // Use libcurl's maintained AWS signing and SSH implementation. A build
    // lacking the required authentication option must never fall back to Basic.
    private function transfer(string $method, string $url, array $headers, string $body): array {
        $c = $this->config;
        $ssh = $this->provider === 'sftp';
        self::check(function_exists('curl_init') && (!$this->s3 || defined('CURLOPT_AWS_SIGV4'))
            && (!$ssh || (defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256') && in_array('sftp', curl_version()['protocols'], true))),
            'unsupported');
        $curl = curl_init($url);
        $response = '';
        $received = [];
        $options = [
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROXY=>'', CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>90,
            CURLOPT_USERNAME=>$c['user'],
            CURLOPT_WRITEFUNCTION=>static function ($curl, string $data) use (&$response): int {
                if (strlen($response) + strlen($data) > self::PART) return 0;
                $response .= $data;
                return strlen($data);
            }
        ];
        if ($this->rate) {
            $options[CURLOPT_MAX_RECV_SPEED_LARGE] = $this->rate;
            $options[CURLOPT_MAX_SEND_SPEED_LARGE] = $this->rate;
            $options[CURLOPT_TIMEOUT] += (int)ceil(2 * self::PART / $this->rate);
        }
        if ($ssh) {
            $options += [
                CURLOPT_SSH_AUTH_TYPES=>CURLSSH_AUTH_PUBLICKEY, CURLOPT_SSH_PRIVATE_KEYFILE=>$this->keys . '/sftp.key',
                CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256=>$c['host_sha256']
            ];
            if ($method === 'PUT') {
                // Only publish a complete SFTP file. The next attempt truncates
                // this same private staging file if the connection was lost.
                $path = parse_url($url, PHP_URL_PATH);
                $tmp = $this->dir . '.' . basename($path) . '.part';
                $options[CURLOPT_URL] = $this->base . $tmp;
                $options[CURLOPT_POSTQUOTE] = ["rename $tmp $path"];
                $offset = 0;
                $options += [CURLOPT_NEW_FILE_PERMS=>0600, CURLOPT_UPLOAD=>true, CURLOPT_INFILESIZE=>strlen($body),
                    CURLOPT_READFUNCTION=>static function ($curl, $file, int $size) use (&$offset, $body): string {
                        $data = substr($body, $offset, $size);
                        $offset += strlen($data);
                        return $data;
                    }];
            } elseif ($method === 'DELETE') {
                $options[CURLOPT_QUOTE] = ['rm ' . parse_url($url, PHP_URL_PATH)];
                $options[CURLOPT_URL] = $this->base . $this->dir;
                $options[CURLOPT_NOBODY] = true;
            } elseif ($method === 'LIST') {
                $options[CURLOPT_DIRLISTONLY] = true;
            }
        } else {
            $options += [CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_PASSWORD=>$c['password']];
            if ($this->s3) {
                if ($this->retention) {
                    $options[CURLOPT_HEADERFUNCTION] = static function ($curl, string $line) use (&$received): int {
                        if (str_starts_with($line, 'HTTP/')) $received = [];
                        if (preg_match('/^(x-amz-version-id|x-amz-object-lock-mode|x-amz-object-lock-retain-until-date):/i', $line, $m)) {
                            $key = strtolower($m[1]);
                            if (isset($received[$key]) || strlen($line) > 2048) return 0;
                            $received[$key] = trim(substr($line, strlen($m[0])));
                        }
                        return strlen($line);
                    };
                }
                $options[CURLOPT_AWS_SIGV4] = 'aws:amz:' . $c['region'] . ':s3';
                $headers[] = 'x-amz-content-sha256: ' . hash('sha256', $body);
            } else {
                $options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
            }
            if ($method === 'PUT' || $method === 'PROPFIND') $options[CURLOPT_POSTFIELDS] = $body;
            $options[CURLOPT_HTTPHEADER] = $headers;
        }
        self::check(curl_setopt_array($curl, $options), 'unsupported');
        if (curl_exec($curl) === false) {
            $error = curl_errno($curl);
            if (in_array($error, [51,60,67,90], true)) throw new RuntimeException('revoked');
            return [0,''];
        }
        return [$ssh ? 200 : curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $response, $received];
    }

    private function request(string $method, string $suffix, array $headers = [], string $body = ''): string {
        for ($i = 0; ; $i++) {
            $call = $this->transport ?? $this->transfer(...);
            $result = $call($method, $this->base . $suffix, $headers, $body);
            [$status, $response] = $result;
            $this->responseHeaders = $result[2] ?? [];
            self::check(is_int($status) && is_string($response) && strlen($response) <= self::PART, 'verify');
            if ($status === 507 || ($this->s3 && in_array($status, [400,403], true)
                && preg_match('~<Code>(?:QuotaExceeded|XMinioAdminBucketQuotaExceeded|BucketQuotaExceeded)</Code>~', $response))
                || ($status === 403 && str_contains($response, 'QuotaExceeded'))) throw new RuntimeException('quota');
            if (in_array($status, [401,403], true)) throw new RuntimeException('revoked');
            if ($status >= 200 && $status < 300 && $status !== 206 && ($status !== 207 || $method === 'PROPFIND')) {
                // S3 PUT/GET must be complete. A proxy's 202 is not proof of a locked version.
                self::check(!$this->retention || $status === 200, 'verify');
                return $response;
            }
            if (!in_array($status, [0,408,429,500,502,503,504], true)) throw new RuntimeException('remote');
            // Writes may have succeeded. Resolve ambiguous replies on the next
            // upload by listing and reading parts, never by blind retries.
            if ($i >= 2 || in_array($method, ['PUT','DELETE'], true)) throw new RuntimeException('paused');
            usleep(200000 << $i);
        }
    }

    private static function xml(string $response, string $root): \DOMXPath {
        self::check(!str_contains($response, "\0") && stripos($response, '<!DOCTYPE') === false, 'remote');
        $doc = new \DOMDocument();
        self::check($doc->loadXML($response, LIBXML_NONET) && !$doc->doctype
            && $doc->documentElement->localName === $root, 'remote');
        return new \DOMXPath($doc);
    }

    public function inventory(): array {
        $objects = [];
        if ($this->s3) {
            $this->used = null;
            $sum = 0;
            $prefix = substr($this->dir, 1) . 'ocn-';
            $token = '';
            for ($page = 0; ; $page++) {
                self::check($page < 256, 'limit');
                $query = ($token === '' ? '' : 'continuation-token=' . rawurlencode($token) . '&')
                    . 'list-type=2&prefix=' . rawurlencode($prefix);
                $xml = self::xml($this->request('GET', '/?' . $query), 'ListBucketResult');
                foreach ($xml->query('/*/*[local-name()="Contents"]') as $node) {
                    $keys = $xml->query('./*[local-name()="Key"]', $node);
                    self::check($keys->length === 1, 'remote');
                    $key = $keys->item(0)->textContent;
                    $sizes = $xml->query('./*[local-name()="Size"]', $node);
                    $size = $sizes->length === 1 ? filter_var($sizes->item(0)->textContent, FILTER_VALIDATE_INT) : false;
                    if ($sum !== null) {
                        $sum = $size !== false && $size >= 0 && $size <= PHP_INT_MAX - $sum ? $sum + $size : null;
                    }
                    self::check(str_starts_with($key, $prefix), 'remote');
                    $name = substr($key, strlen($this->dir)-1);
                    if (self::valid($name)) $objects[$name] = true;
                }
                $truncated = $xml->evaluate('string(/*/*[local-name()="IsTruncated"])');
                if ($truncated === 'false') break;
                $next = $xml->evaluate('string(/*/*[local-name()="NextContinuationToken"])');
                self::check($truncated === 'true' && $next !== '' && $next !== $token && strlen($next) < 8192, 'remote');
                $token = $next;
            }
            $this->used = $sum;
        } elseif ($this->provider === 'webdav') {
            $xml = self::xml($this->request('PROPFIND', $this->dir, ['Depth: 1','Content-Type: application/xml'],
                '<propfind xmlns="DAV:"><prop><resourcetype/></prop></propfind>'), 'multistatus');
            foreach ($xml->query('/*/*[local-name()="response"]/*[local-name()="href"]') as $node) {
                $path = $node->textContent;
                if (str_starts_with($path, $this->base . '/')) $path = substr($path, strlen($this->base));
                $default = preg_replace('/:443$/', '', $this->base);
                if (str_starts_with($path, $default . '/')) $path = substr($path, strlen($default));
                if (isset($this->config['nextcloud_user'])) {
                    self::check(!preg_match('/%(?:2f|5c|00)/i',$path),'remote');
                    $path=str_replace('@','%40',$path);
                }
                self::check(str_starts_with($path, $this->dir), 'remote');
                $name = substr($path, strlen($this->dir));
                if (self::valid($name)) $objects[$name] = true;
            }
        } else {
            foreach (explode("\n", $this->request('LIST', $this->dir)) as $name) {
                $name = rtrim($name, "\r");
                if (self::valid($name)) $objects[$name] = true;
            }
        }
        return $objects;
    }

    public function put(string $name, string $body): void {
        self::check(self::valid($name) && strlen($body) <= self::PART);
        $headers = ['If-None-Match: *','Content-Type: application/octet-stream'];
        if ($this->retention) {
            self::check(strtotime($this->retention['until']) > time(), 'protected');
            $headers[] = 'x-amz-object-lock-mode: ' . $this->retention['mode'];
            $headers[] = 'x-amz-object-lock-retain-until-date: ' . $this->retention['until'];
            $headers[] = 'x-amz-sdk-checksum-algorithm: SHA256';
            $headers[] = 'x-amz-checksum-sha256: ' . base64_encode(hash('sha256', $body, true));
        }
        $this->request('PUT', $this->dir . $name, $headers, $body);
        if ($this->used !== null) {
            $this->used = strlen($body) <= PHP_INT_MAX - $this->used ? $this->used + strlen($body) : null;
        }
        if ($this->retention) $this->written = [$name, $this->version()];
    }

    private function version(): string {
        $value = $this->responseHeaders['x-amz-version-id'] ?? '';
        self::check(is_string($value) && preg_match('/^[!-~]{1,1024}$/D', $value)
            && strtolower($value) !== 'null', 'verify');
        return $value;
    }

    public function retention(): array {
        return $this->retention;
    }

    // Check the current version on every read-back, including resumed uploads.
    // Recovery must remain possible after expiry and for pre-Object Lock points.
    public function readback(string $name): string {
        $bytes = $this->get($name);
        if ($this->retention) {
            $version = $this->version();
            $date = $this->responseHeaders['x-amz-object-lock-retain-until-date'] ?? '';
            self::check(($this->written === null || $this->written === [$name, $version])
                && ($this->responseHeaders['x-amz-object-lock-mode'] ?? '') === $this->retention['mode']
                && is_string($date) && preg_replace('/\.0+Z$/D', 'Z', $date) === $this->retention['until']
                && strtotime($this->retention['until']) > time(), 'verify');
            $this->written = null;
        }
        return $bytes;
    }

    public function get(string $name): string {
        self::check(self::valid($name));
        return $this->request('GET', $this->dir . $name);
    }

    public function delete(string $name): void {
        self::check(self::valid($name));
        // Even an unversioned DELETE could hide a protected object behind a delete marker.
        self::check(!$this->retention, 'protected');
        $this->request('DELETE', $this->dir . $name);
    }
}
