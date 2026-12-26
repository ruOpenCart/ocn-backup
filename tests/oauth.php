<?php
declare(strict_types=1);

use OcnBackup\CloudOAuth;

require __DIR__ . '/../ocn_backup.ocmod/system/library/cloud_oauth.php';

function expectOAuth(bool $ok): void {
    if (!$ok) {
        throw new LogicException('Unexpected OAuth result');
    }
}

function rejectOAuth(Closure $action): void {
    try {
        $action();
    } catch (RuntimeException $e) {
        expectOAuth($e->getMessage() === 'oauth' && !$e->getPrevious());
        return;
    }
    throw new LogicException('Unsafe OAuth operation accepted');
}

$directory = realpath(sys_get_temp_dir()) . '/ocn-auth-' . bin2hex(random_bytes(8));
expectOAuth(mkdir($directory, 0700));
try {
    $providers = [
        'google' => ['accounts.google.com', 'https://oauth2.googleapis.com/token',
            'https://oauth2.googleapis.com/revoke', 'https://www.googleapis.com/auth/drive.appdata'],
        'dropbox' => ['www.dropbox.com', 'https://api.dropboxapi.com/oauth2/token',
            'https://api.dropboxapi.com/2/auth/token/revoke', 'files.content.read files.content.write files.metadata.read'],
        'yandex' => ['oauth.yandex.ru', 'https://oauth.yandex.ru/token',
            'https://oauth.yandex.ru/revoke_token', 'cloud_api:disk.app_folder']
    ];
    rejectOAuth(fn() => new CloudOAuth('../escape', $directory, fn() => []));
    chmod($directory, 0755);
    clearstatcache();
    rejectOAuth(fn() => new CloudOAuth('google', $directory, fn() => []));
    chmod($directory, 0700);
    clearstatcache();

    foreach ($providers as $provider => [$host, $tokenUrl, $revokeUrl, $scope]) {
        $config = ['client_id' => bin2hex(random_bytes(8)), 'redirect_uri' => 'http://127.0.0.1:8000/callback'];
        if ($provider !== 'dropbox') {
            $config['client_secret'] = bin2hex(random_bytes(16));
        }
        $path = "$directory/$provider.json";
        $session = "$directory/$provider.oauth.json";
        $calls = [];
        $reply = [];
        $post = static function ($url, $headers, $form) use (&$calls, &$reply) {
            $calls[] = [$url, $headers, $form];
            if ($reply === null) {
                throw new RuntimeException('Simulated transport diagnostic');
            }
            return $reply;
        };
        $oauth = new CloudOAuth($provider, $directory, $post);
        expectOAuth(!$oauth->connected());
        rejectOAuth(fn() => $oauth->token());
        file_put_contents($path, json_encode($config));
        chmod($path, 0644);
        rejectOAuth(fn() => $oauth->authorize());
        chmod($path, 0600);
        symlink($path, $session);
        rejectOAuth(fn() => $oauth->authorize());
        unlink($session);

        $url = $oauth->authorize();
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        expectOAuth(parse_url($url, PHP_URL_HOST) === $host && parse_url($url, PHP_URL_SCHEME) === 'https'
            && $params['scope'] === $scope && $params['response_type'] === 'code'
            && $params['client_id'] === $config['client_id'] && $params['redirect_uri'] === $config['redirect_uri']
            && $params['code_challenge_method'] === 'S256' && !isset($params['client_secret']));
        expectOAuth(match ($provider) {
            'google' => $params['access_type'] === 'offline' && $params['prompt'] === 'consent',
            'dropbox' => $params['token_access_type'] === 'offline',
            'yandex' => isset($params['device_name'], $params['device_id'])
        });
        $state = $params['state'];
        $code = bin2hex(random_bytes(16));
        rejectOAuth(fn() => $oauth->exchange($code, $state . 'x'));
        $data = json_decode(file_get_contents($session), true);
        $data['deadline'] = time() - 10;
        file_put_contents($session, json_encode($data));
        rejectOAuth(fn() => $oauth->exchange($code, $state));
        expectOAuth(!$calls);

        $challenge = $oauth->authorize();
        parse_str(parse_url($challenge, PHP_URL_QUERY), $params);
        expectOAuth($state !== $params['state']);
        $reply = ['access_token' => bin2hex(random_bytes(16)), 'refresh_token' => bin2hex(random_bytes(16)),
            'expires_in' => 3600, 'scope' => $scope];
        $oauth->exchange($code, $params['state']);
        rejectOAuth(fn() => $oauth->exchange($code, $params['state']));
        expectOAuth(count($calls) === 1 && $oauth->connected() && (fileperms($session) & 0777) === 0600);
        [$url, $headers, $form] = $calls[0];
        expectOAuth($url === $tokenUrl && $form['grant_type'] === 'authorization_code' && $form['code'] === $code
            && $form['client_id'] === $config['client_id']
            && ($form['client_secret'] ?? null) === ($config['client_secret'] ?? null)
            && rtrim(strtr(base64_encode(hash('sha256', $form['code_verifier'], true)), '+/', '-_'), '=') === $params['code_challenge']);
        expectOAuth($provider === 'yandex' ? $form['device_id'] === $params['device_id'] : $form['redirect_uri'] === $params['redirect_uri']);
        $oauth = new CloudOAuth($provider, $directory, $post);
        expectOAuth($oauth->token() === $reply['access_token'] && count($calls) === 1);
        $data = json_decode(file_get_contents($session), true);
        $data['renew_at'] = time() - 1;
        file_put_contents($session, json_encode($data));
        $old = $reply['refresh_token'];
        $reply = ['access_token' => bin2hex(random_bytes(16)), 'expires_in' => 7200];
        if ($provider === 'yandex') {
            $reply['refresh_token'] = bin2hex(random_bytes(16));
        }
        $fresh = $oauth->token();
        expectOAuth($fresh === $reply['access_token'] && $calls[1][0] === $tokenUrl
            && $calls[1][2]['grant_type'] === 'refresh_token' && $calls[1][2]['refresh_token'] === $old);
        $data = json_decode(file_get_contents($session), true);
        expectOAuth($data['refresh_token'] === ($reply['refresh_token'] ?? $old));
        $reply = null;
        rejectOAuth(fn() => $oauth->revoke());
        expectOAuth($oauth->connected());
        $reply = $provider === 'yandex' ? ['status' => 'ok'] : [];
        $oauth->revoke();
        [$url, $headers, $form] = $calls[3];
        expectOAuth($url === $revokeUrl && !$oauth->connected() && !file_exists($session));
        expectOAuth(match ($provider) {
            'google' => $form['token'] === $old,
            'dropbox' => $headers === ["Authorization: Bearer $fresh"] && !$form,
            'yandex' => $form['access_token'] === $fresh && $form['client_secret'] === $config['client_secret']
        });
        parse_str(parse_url($oauth->authorize(), PHP_URL_QUERY), $params);
        $reply = ['scope' => $scope . ' excessive', 'access_token' => bin2hex(random_bytes(16)),
            'refresh_token' => bin2hex(random_bytes(16)), 'expires_in' => 3600];
        rejectOAuth(fn() => $oauth->exchange($code, $params['state']));
        expectOAuth(!$oauth->connected());
        $oauth->revoke();
        echo "PASS $provider OAuth mock: scopes, state, PKCE, offline refresh, revoke, private files\n";
    }
} finally {
    foreach (scandir($directory) as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            unlink("$directory/$entry");
        }
    }
    rmdir($directory);
}
