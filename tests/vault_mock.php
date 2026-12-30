<?php
declare(strict_types=1);

final class VaultMock {
    public string $fault = '';
    public int $puts = 0;
    public int $calls = 0;
    private string $dir;

    public function __construct(private string $provider, string $base = '/remote') {
        $this->dir = "$base/$provider";
        if (!is_dir($this->dir)) mkdir($this->dir);
    }

    public function __invoke(string $method, string $url, array $headers, string $body): array {
        $this->calls++;
        $s3 = in_array($this->provider, ['s3','minio'], true);
        $ssh = $this->provider === 'sftp';
        $base = ($ssh ? 'sftp://test.invalid:22' : 'https://test.invalid:443') . ($s3 ? '/test-bucket' : '');
        checkVault(str_starts_with($url, "$base/"), 'Unexpected host');
        $path = substr($url, strlen($base));
        if ($this->fault === 'offline') return [503,''];
        if ($this->fault === 'auth') return [401,''];
        if ($this->fault === 'redirect') return [307,'https://other.invalid/'];
        if ($this->fault === 'host') throw new RuntimeException('revoked');
        $list = array_values(array_diff(scandir($this->dir), ['.','..']));
        if ($s3 && str_starts_with($path, '/?')) {
            checkVault($method === 'GET' && str_ends_with($path, 'list-type=2&prefix=store%2Focn-'), 'Bad S3 query');
            $next = str_contains($path, 'continuation-token=next%2B%2F%3D');
            $more = count($list) > 1 && !$next;
            $xml = '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';
            foreach (array_slice($list, $next ? 1 : 0, $more ? 1 : null) as $name) {
                $xml .= "<Contents><Key>store/$name</Key><Size>" . filesize("$this->dir/$name") . "</Size></Contents>";
            }
            $xml .= $more ? '<IsTruncated>true</IsTruncated><NextContinuationToken>next+/=</NextContinuationToken>'
                : '<IsTruncated>false</IsTruncated>';
            return [200, $xml . '</ListBucketResult>'];
        }
        if ($method === 'PROPFIND') {
            checkVault($path === '/store/' && in_array('Depth: 1', $headers, true), 'Bad DAV query');
            $xml = '<d:multistatus xmlns:d="DAV:">';
            if ($this->fault === 'href') $xml .= '<d:response><d:href>/outside/data</d:href></d:response>';
            foreach ($list as $name) $xml .= "<d:response><d:href>https://test.invalid/store/$name</d:href></d:response>";
            return [207,$xml . '</d:multistatus>'];
        }
        if ($method === 'LIST') {
            checkVault($path === '/store/' && $ssh, 'Bad SFTP query');
            return [200, implode("\n", $list)];
        }
        checkVault(preg_match('~^/store/ocn-[a-f0-9]{32}(-[0-9]{8}\.bin|\.end)$~D', $path) === 1, 'Path outside prefix');
        $file = $this->dir . '/' . basename($path);
        if ($method === 'PUT') {
            checkVault(!file_exists($file) && !str_contains($body, getenv('TEST_PASSWORD'))
                && !str_contains($body, 'stage3-document'), 'Duplicate or plaintext');
            if ($this->fault === 'quota') return [507,''];
            file_put_contents($file,$body);
            $this->puts++;
            return [$this->fault === 'interrupt' ? 0 : 201,''];
        }
        if (!is_file($file)) return [404,''];
        if ($method === 'DELETE') {
            if ($this->fault === 'ignored-delete') return [204,''];
            unlink($file);
            if ($this->fault === 'lost-delete') return [0,''];
            return [204,''];
        }
        checkVault($method === 'GET', 'Unexpected method');
        $bytes = file_get_contents($file);
        if ($this->fault === 'corrupt' && str_ends_with($file,'.bin')) $bytes[5] = $bytes[5] ^ "\x01";
        return [200,$bytes];
    }
}
