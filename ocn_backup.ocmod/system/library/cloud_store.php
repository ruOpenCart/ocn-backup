<?php
declare(strict_types=1);

namespace OcnBackup;

use Closure;
use RuntimeException;
use Throwable;

final class CloudStore {
    private const GOOGLE = 'https://www.googleapis.com/drive/v3/files';
    private const YANDEX = 'https://cloud-api.yandex.net/v1/disk/resources';
    private const DROPBOX = 'https://api.dropboxapi.com/2/files/';
    private const CONTENT = 'https://content.dropboxapi.com/2/files/';
    private const LIMIT = 4194304;
    private array $ids = [];
    private bool $listed = false;

    public function __construct(private string $provider, private Closure $token, private Closure $http) {
        self::check(in_array($provider, ['google', 'yandex', 'dropbox'], true));
    }

    private static function check(bool $ok): void {
        if (!$ok) {
            throw new RuntimeException('error');
        }
    }

    private static function valid(string $name): bool {
        return preg_match('/^ocn-[0-9a-f]{32}(?:-[0-9]{8}\.bin|\.end)$/D', $name) === 1;
    }

    private static function json(string $body): array {
        $parsed = json_decode($body, true, 32);
        self::check(is_array($parsed));
        return $parsed;
    }

    private function authorization(): string {
        try {
            $access = ($this->token)();
        } catch (Throwable $e) {
            $reason = $e->getMessage();
            throw new RuntimeException(in_array($reason, ['revoked','paused'], true) ? $reason : 'oauth');
        }
        self::check(is_string($access) && preg_match('/^[!-~]+$/D', $access));
        return 'Authorization: ' . ($this->provider === 'yandex' ? 'OAuth ' : 'Bearer ') . $access;
    }

    // The transport must not follow redirects. A recovery callback can confirm an
    // ambiguous write before another submission, notably for Drive multipart creates.
    private function request(string $method, string $url, array $headers = [], string $body = '',
        bool $authorize = true, ?Closure $recover = null): string {
        for ($attempt = 0; ; $attempt++) {
            $fields = $headers;
            if ($authorize) {
                $fields[] = $this->authorization();
            }
            try {
                $result = ($this->http)($method, $url, $fields, $body);
            } catch (Throwable) {
                $result = [0, ''];
            }
            self::check(is_array($result) && is_int($result[0] ?? null) && is_string($result[1] ?? null));
            [$status, $response] = $result;
            if ($status >= 200 && $status < 300) {
                return $response;
            }
            if ($status === 507 || preg_match('/storageQuotaExceeded|insufficient_space|DiskResourceTooLargeError|DiskStorageQuotaExceededError/i', $response)) {
                throw new RuntimeException('quota');
            }
            $limited = $status === 403 && preg_match('/rateLimitExceeded/i', $response);
            if ($authorize && ($status === 401 || ($status === 403 && !$limited))) {
                throw new RuntimeException('revoked');
            }
            self::check($status === 0 || $status === 429 || $limited || ($status >= 500 && $status < 600));
            $retry = max(0, (int)($result[2] ?? 0));
            if ($retry > 5) {
                throw new RuntimeException('paused');
            }
            usleep(max($retry * 1000000, 100000 << $attempt));
            if ($recover && $recover()) {
                return '';
            }
            if ($attempt >= 2) {
                throw new RuntimeException('paused');
            }
        }
    }

    private function dropbox(string $action, array $params, ?Closure $recover = null): string {
        return $this->request('POST', self::DROPBOX . $action, ['Content-Type: application/json'],
            json_encode($params, JSON_THROW_ON_ERROR), true, $recover);
    }

    public function inventory(): array {
        $this->listed = false;
        $this->ids = [];
        $found = [];
        $cursor = '';
        $offset = 0;
        $seen = [];
        do {
            if ($this->provider === 'google') {
                $url = self::GOOGLE . '?spaces=appDataFolder&pageSize=1000&q=trashed%3Dfalse'
                    . '&fields=nextPageToken,incompleteSearch,files(id,name,mimeType)';
                $page = self::json($this->request('GET', $url . ($cursor === '' ? '' : '&pageToken=' . rawurlencode($cursor))));
                self::check(empty($page['incompleteSearch']));
                $items = $page['files'] ?? null;
                $next = $page['nextPageToken'] ?? '';
            } elseif ($this->provider === 'yandex') {
                $url = self::YANDEX . '?path=app%3A%2F&limit=1000&offset=' . $offset;
                $page = self::json($this->request('GET', $url))['_embedded'] ?? null;
                $items = $page['items'] ?? null;
                self::check(is_array($items) && ($page['offset'] ?? $offset) === $offset && is_int($page['total'] ?? null));
                $offset += count($items);
                self::check($items || $offset >= $page['total']);
                $next = $offset < $page['total'] ? (string)$offset : '';
            } else {
                $page = self::json($cursor === '' ? $this->dropbox('list_folder', ['path' => ''])
                    : $this->dropbox('list_folder/continue', ['cursor' => $cursor]));
                $items = $page['entries'] ?? null;
                self::check(is_bool($page['has_more'] ?? null));
                $next = $page['has_more'] ? ($page['cursor'] ?? null) : '';
                self::check(!$page['has_more'] || $next !== '');
            }
            self::check(is_array($items) && array_is_list($items) && is_string($next) && !isset($seen[$next]));
            $seen[$next] = true;
            $cursor = $next;
            foreach ($items as $item) {
                $name = $item['name'] ?? null;
                if (!is_string($name) || !self::valid($name) || ($item['type'] ?? 'file') !== 'file'
                    || ($item['.tag'] ?? 'file') !== 'file' || ($item['mimeType'] ?? '') === 'application/vnd.google-apps.folder') {
                    continue;
                }
                self::check(!isset($found[$name]));
                $id = $this->provider === 'google' ? ($item['id'] ?? null) : $name;
                self::check(is_string($id) && preg_match('/^[a-zA-Z0-9_-][a-zA-Z0-9_.-]{0,511}$/D', $id));
                $found[$name] = $id;
            }
        } while ($cursor !== '');
        $this->listed = true;
        return $this->ids = $found;
    }

    private function link(string $name, bool $upload): string {
        $action = $upload ? 'upload' : 'download';
        $query = '?path=' . rawurlencode("app:/$name");
        $result = self::json($this->request('GET', self::YANDEX . "/$action" . $query));
        $url = $result['href'] ?? '';
        $method = $upload ? 'PUT' : 'GET';
        self::check(is_string($url) && ($result['method'] ?? $method) === $method && empty($result['templated'])
            && !preg_match('/[\x00-\x20\x7f\\\\#]/', $url));
        $allowed = $upload ? 'uploader(?:\.disk\.yandex\.ru|[a-z0-9]{0,12}\.(?:disk|dst)\.yandex\.net)'
            : 'downloader\.(?:disk|dst)\.yandex\.ru';
        self::check((bool)preg_match("~^https://$allowed(?::443)?/~D", $url));
        return $url;
    }

    public function put(string $name, string $bytes): void {
        self::check(self::valid($name) && strlen($bytes) <= self::LIMIT);
        if (!$this->listed) {
            $this->inventory();
        }
        if (isset($this->ids[$name])) {
            self::check(hash_equals($bytes, $this->get($name)));
            return;
        }
        $recover = function () use ($name, $bytes): bool {
            if (!isset($this->inventory()[$name])) {
                return false;
            }
            self::check(hash_equals($bytes, $this->get($name)));
            return true;
        };
        $id = $name;
        if ($this->provider === 'google') {
            $boundary = 'ocn-' . bin2hex(random_bytes(24));
            $meta = json_encode(['name' => $name, 'parents' => ['appDataFolder']], JSON_THROW_ON_ERROR);
            $body = "--$boundary\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n$meta\r\n"
                . "--$boundary\r\nContent-Type: application/octet-stream\r\n\r\n$bytes\r\n--$boundary--\r\n";
            $response = $this->request('POST', 'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart',
                ["Content-Type: multipart/related; boundary=$boundary"], $body, true, $recover);
            if ($response === '') {
                self::check(isset($this->ids[$name]) || $recover());
                return;
            }
            $id = self::json($response)['id'] ?? null;
            self::check(is_string($id) && preg_match('/^[a-zA-Z0-9_-][a-zA-Z0-9_.-]{0,511}$/D', $id));
        } elseif ($this->provider === 'yandex') {
            $this->request('PUT', $this->link($name, true), ['Content-Type: application/octet-stream'], $bytes, false, $recover);
        } else {
            $args = json_encode(['path' => "/$name", 'mode' => 'add', 'autorename' => false, 'mute' => true], JSON_THROW_ON_ERROR);
            $this->request('POST', self::CONTENT . 'upload', ['Content-Type: application/octet-stream',
                'Dropbox-API-Arg: ' . $args], $bytes, true, $recover);
        }
        $this->ids[$name] = $id;
    }

    public function get(string $name): string {
        self::check(self::valid($name) && isset($this->ids[$name]));
        $bytes = match ($this->provider) {
            'google' => $this->request('GET', self::GOOGLE . '/' . $this->ids[$name] . '?alt=media'),
            'yandex' => $this->request('GET', $this->link($name, false), [], '', false),
            'dropbox' => $this->request('POST', self::CONTENT . 'download',
                ['Dropbox-API-Arg: ' . json_encode(['path' => "/$name"], JSON_THROW_ON_ERROR), 'Content-Type:'])
        };
        self::check(strlen($bytes) <= self::LIMIT);
        return $bytes;
    }

    public function delete(string $name): void {
        self::check(self::valid($name) && isset($this->ids[$name]));
        $recover = fn (): bool => !isset($this->inventory()[$name]);
        match ($this->provider) {
            'google' => $this->request('DELETE', self::GOOGLE . '/' . $this->ids[$name], [], '', true, $recover),
            'yandex' => $this->request('DELETE', self::YANDEX . '?path=' . rawurlencode("app:/$name"), [], '', true, $recover),
            'dropbox' => $this->dropbox('delete_v2', ['path' => "/$name"], $recover)
        };
        unset($this->ids[$name]);
    }
}
