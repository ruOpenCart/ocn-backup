<?php
declare(strict_types=1);

/** File-backed HTTP transport for synthetic provider tests. No outbound requests. */
final class CloudMock {
    public function __construct(private string $directory) {
        foreach (['google', 'yandex', 'dropbox'] as $provider) {
            $path = "$directory/$provider";
            if (is_link($directory) || is_link($path) || (!is_dir($path) && !mkdir($path, 0700, true))) {
                throw new RuntimeException('Invalid synthetic storage');
            }
        }
    }

    private static function valid(string $name): bool {
        return preg_match('/^ocn-[0-9a-f]{32}(?:-[0-9]{8}\.bin|\.end)$/D', $name) === 1;
    }

    private static function json(array $payload, int $status = 200): array {
        return [$status, json_encode($payload, JSON_THROW_ON_ERROR), 0];
    }

    private function metadata(string $provider, string $name): array {
        $size = filesize("$this->directory/$provider/$name");
        return match ($provider) {
            'google' => ['id' => $name, 'name' => $name, 'size' => (string)$size, 'trashed' => false],
            'yandex' => ['name' => $name, 'type' => 'file', 'path' => 'app:/' . $name, 'size' => $size],
            'dropbox' => ['.tag' => 'file', 'name' => $name, 'id' => 'id:' . $name,
                'path_lower' => "/$name", 'path_display' => "/$name", 'size' => $size]
        };
    }

    private function listing(string $provider): array {
        $items = [];
        $dir = "$this->directory/$provider";
        foreach (scandir($dir) as $name) {
            if (self::valid($name) && !is_link("$dir/$name") && is_file("$dir/$name")) {
                $items[] = $this->metadata($provider, $name);
            }
        }
        return self::json(match ($provider) {
            'google' => ['files' => $items],
            'yandex' => ['_embedded' => ['items' => $items, 'total' => count($items), 'offset' => 0, 'limit' => 1000]],
            'dropbox' => ['entries' => $items, 'has_more' => false, 'cursor' => 'mock']
        });
    }

    private function object(string $provider, string $name, string $operation, string $data = ''): array {
        $path = "$this->directory/$provider/$name";
        if (!self::valid($name) || is_link(dirname($path)) || is_link($path)) {
            return [400, '', 0];
        }
        if ($operation === 'upload') {
            if (file_put_contents($path, $data, LOCK_EX) !== strlen($data)) {
                throw new RuntimeException('Synthetic write failed');
            }
            clearstatcache(true, $path);
            return $provider === 'yandex' ? [201, '', 0] : self::json($this->metadata($provider, $name));
        }
        if (!is_file($path)) {
            return [$provider === 'dropbox' ? 409 : 404, '', 0];
        }
        if ($operation === 'download') {
            return [200, file_get_contents($path), 0];
        }
        $meta = $this->metadata($provider, $name);
        if ($operation !== 'delete' || !unlink($path)) {
            throw new RuntimeException('Synthetic delete failed');
        }
        return $provider === 'dropbox' ? self::json(['metadata' => $meta]) : [204, '', 0];
    }

    private function multipart(string $type, string $body): array {
        if (!preg_match('~^multipart/related\s*;\s*boundary="?([^";\s]+)"?~i', $type, $match)) {
            return [400, '', 0];
        }
        $delimiter = '--' . $match[1];
        $parts = explode($delimiter, $body);
        if (count($parts) !== 4 || $parts[0] !== '' || rtrim($parts[3], "\r\n") !== '--') {
            return [400, '', 0];
        }
        $records = [];
        foreach ([1 => 'application/json', 2 => 'application/octet-stream'] as $i => $mime) {
            $pair = explode("\r\n\r\n", $parts[$i], 2);
            if (count($pair) !== 2 || stripos($pair[0], $mime) === false || !str_ends_with($pair[1], "\r\n")) {
                return [400, '', 0];
            }
            // Strip the MIME separator only. Binary chunks can end with any bytes.
            $records[$i] = substr($pair[1], 0, -2);
        }
        $meta = json_decode($records[1], true);
        if (($meta['parents'] ?? null) !== ['appDataFolder'] || !is_string($meta['name'] ?? null)) {
            return [400, '', 0];
        }
        return $this->object('google', $meta['name'], 'upload', $records[2]);
    }

    public function __invoke(string $method, string $url, array $headers, string $body): array {
        $uri = parse_url($url);
        if (($uri['scheme'] ?? '') !== 'https' || !isset($uri['host'], $uri['path'])) {
            return [400, '', 0];
        }
        $host = $uri['host'];
        $path = rawurldecode($uri['path']);
        parse_str($uri['query'] ?? '', $query);
        $fields = [];
        foreach ($headers as $header) {
            [$key, $value] = array_pad(explode(':', $header, 2), 2, '');
            $key = strtolower(trim($key));
            if ($key === 'authorization' && isset($fields[$key])) {
                return [401, '', 0];
            }
            $fields[$key] = trim($value);
        }
        if (in_array($host, ['uploader325mock.disk.yandex.net', 'downloader.disk.yandex.ru'], true)) {
            if (isset($fields['authorization'])) {
                return [403, '', 0];
            }
            $upload = $host === 'uploader325mock.disk.yandex.net';
            return $method === ($upload ? 'PUT' : 'GET')
                ? $this->object('yandex', substr($path, 1), $upload ? 'upload' : 'download', $body)
                : [405, '', 0];
        }
        $expected = $host === 'cloud-api.yandex.net' ? 'OAuth synthetic' : 'Bearer synthetic';
        if (($fields['authorization'] ?? '') !== $expected) {
            return [401, '', 0];
        }
        if ($host === 'www.googleapis.com') {
            $base = '/drive/v3/files';
            if ($path === $base && $method === 'GET' && ($query['spaces'] ?? '') === 'appDataFolder') {
                return $this->listing('google');
            }
            if ($path === '/upload' . $base && $method === 'POST' && ($query['uploadType'] ?? '') === 'multipart') {
                return $this->multipart($fields['content-type'] ?? '', $body);
            }
            if (str_starts_with($path, "$base/")) {
                $name = substr($path, strlen($base) + 1);
                if ($method === 'DELETE') {
                    return $this->object('google', $name, 'delete');
                }
                if ($method === 'GET' && ($query['alt'] ?? '') === 'media') {
                    return $this->object('google', $name, 'download');
                }
            }
        }
        if ($host === 'cloud-api.yandex.net') {
            $base = '/v1/disk/resources';
            $resource = $query['path'] ?? '';
            if (!is_string($resource) || !str_starts_with($resource, 'app:/')) {
                return [400, '', 0];
            }
            $name = substr($resource, 5);
            if ($path === $base && $method === 'GET' && $name === '') {
                return $this->listing('yandex');
            }
            if ($path === $base && $method === 'DELETE') {
                return $this->object('yandex', $name, 'delete');
            }
            if ($method === 'GET' && self::valid($name) && in_array($path, ["$base/upload", "$base/download"], true)) {
                $upload = $path === "$base/upload";
                $link = $upload ? 'uploader325mock.disk.yandex.net' : 'downloader.disk.yandex.ru';
                return self::json(['href' => "https://$link/$name", 'method' => $upload ? 'PUT' : 'GET', 'templated' => false]);
            }
        }
        if ($method === 'POST' && in_array($host, ['api.dropboxapi.com', 'content.dropboxapi.com'], true)) {
            $content = $host === 'content.dropboxapi.com';
            $args = json_decode($content ? ($fields['dropbox-api-arg'] ?? '') : $body, true);
            $target = $args['path'] ?? null;
            if (!$content && $path === '/2/files/list_folder' && $target === '') {
                return $this->listing('dropbox');
            }
            if (!is_string($target) || !str_starts_with($target, '/')) {
                return [400, '', 0];
            }
            $name = substr($target, 1);
            if (!$content && $path === '/2/files/delete_v2') {
                return $this->object('dropbox', $name, 'delete');
            }
            if ($content && in_array($path, ['/2/files/upload', '/2/files/download'], true)) {
                return $this->object('dropbox', $name, basename($path), $body);
            }
        }
        return [404, '', 0];
    }
}
