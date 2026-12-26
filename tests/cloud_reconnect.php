<?php
declare(strict_types=1);

use OcnBackup\{CloudOAuth, CloudSetup};

require __DIR__ . '/../ocn_backup.ocmod/system/library/cloud_setup.php';

function assertReconnect(bool $ok): void {
    if (!$ok) throw new LogicException('Unexpected cloud connection state');
}

function denyReconnect(Closure $action, array $expected = ['oauth','cloud_setup']): void {
    try {
        $action();
    } catch (RuntimeException $error) {
        assertReconnect(in_array($error->getMessage(), $expected, true));
        return;
    }
    throw new LogicException('Unsafe cloud exchange accepted');
}

$directory = realpath(sys_get_temp_dir()) . '/ocn-reconnect-' . bin2hex(random_bytes(12));
assertReconnect(mkdir($directory, 0700));
putenv("OCN_CLOUD_DIR=$directory");
try {
    foreach (['google','yandex','dropbox'] as $provider) {
        $reply = [];
        $challenge = '';
        $post = static function ($url, $headers, $form) use (&$reply, &$challenge) {
            if ($form['grant_type'] === 'authorization_code') {
                $actual = rtrim(strtr(base64_encode(hash('sha256', $form['code_verifier'], true)), '+/', '-_'), '=');
                assertReconnect($actual === $challenge);
            }
            return $reply;
        };
        $setup = new CloudSetup($provider);
        $oauth = new CloudOAuth($provider, $directory, $post);
        (new ReflectionProperty($setup, 'oauth'))->setValue($setup, $oauth);
        $uri = 'http://localhost:4387/callback';
        $config = [
            'client_id' => bin2hex(random_bytes(16)) . ($provider === 'google' ? '.apps.googleusercontent.com' : ''),
            'redirect_uri' => $provider === 'yandex' ? '' : $uri,
            'client_secret' => bin2hex(random_bytes(16))
        ];
        $pending = [];
        $again = ['reconnect' => '1'];
        $authorize = static function (array $post) use ($setup, &$pending, &$challenge, $provider, $uri) {
            $url = $setup->authorize($post, $pending)['url'];
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            assertReconnect($pending[$provider]['reconnect'] === isset($post['reconnect']));
            assertReconnect($query['code_challenge_method'] === 'S256' && strlen($query['state']) === 64);
            $challenge = $query['code_challenge'];
            $code = bin2hex(random_bytes(16));
            return $provider === 'yandex' ? $code : "$uri?code=$code&state=" . $query['state'];
        };
        $grant = static fn() => ['access_token' => bin2hex(random_bytes(16)), 'refresh_token' => bin2hex(random_bytes(16)),
            'expires_in' => 3600];
        denyReconnect(fn() => $authorize($again));
        $reply = $grant();
        $first = $authorize($config);
        assertReconnect($setup->exchange($first, $pending) === ['connected' => true, 'reconnected' => false]);
        $previous = $reply['access_token'];
        $generation = $oauth->generation();
        $worker = new CloudOAuth($provider, $directory, $post);
        assertReconnect($worker->token() === $previous);
        denyReconnect(fn() => $authorize([]));
        denyReconnect(fn() => $authorize($again + $config));

        $stale = $authorize($again);
        $earlier = $pending;
        $code = $authorize($again);
        denyReconnect(fn() => $setup->exchange($stale, $earlier));
        if ($provider !== 'yandex') {
            denyReconnect(fn() => $setup->exchange($code . '&code=other', $pending));
            denyReconnect(fn() => $setup->exchange($code . '&error=denied', $pending));
            denyReconnect(fn() => $setup->exchange($code . 'x', $pending));
        }
        $reply = $grant();
        unset($reply['refresh_token']);
        denyReconnect(fn() => $setup->exchange($code, $pending));
        assertReconnect($worker->token() === $previous && $worker->generation() === $generation);
        denyReconnect(fn() => $setup->exchange($code, $pending));

        $code = $authorize($again);
        $path = "$directory/$provider.oauth.json";
        $state = json_decode(file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        $state['renew_at'] = time() - 1;
        file_put_contents($path, json_encode($state, JSON_THROW_ON_ERROR));
        $reply = $grant();
        assertReconnect($worker->token() === $reply['access_token'] && $worker->generation() === $generation);
        $reply = $grant();
        assertReconnect($setup->exchange($code, $pending) === ['connected' => true, 'reconnected' => true]);
        assertReconnect($oauth->generation() !== $generation && $oauth->token() === $reply['access_token']);
        denyReconnect(fn() => $worker->token());
        denyReconnect(fn() => $worker->revoke());
        assertReconnect($oauth->connected());

        // An existing 1.1.0-beta.1 grant lacks a generation. Reconnect must work
        // even if a refresh of the old grant returns invalid_grant.
        $state = json_decode(file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        unset($state['generation']);
        $state['renew_at'] = time() - 1;
        file_put_contents($path, json_encode($state, JSON_THROW_ON_ERROR));
        $oauth = new CloudOAuth($provider, $directory, $post);
        (new ReflectionProperty($setup, 'oauth'))->setValue($setup, $oauth);
        assertReconnect($oauth->generation() === 'legacy');
        $reply = ['error' => 'invalid_grant'];
        denyReconnect(fn() => $oauth->token(), ['revoked']);
        assertReconnect($oauth->needsReconnect());
        $code = $authorize($again);
        $reply = $grant();
        assertReconnect($setup->exchange($code, $pending)['reconnected'] && $oauth->generation() !== 'legacy'
            && !$oauth->needsReconnect());
        echo "PASS $provider reconnect, PKCE, stale callback, refresh, generation and legacy grant\n";
    }
} finally {
    foreach (scandir($directory) as $entry) {
        if ($entry !== '.' && $entry !== '..') unlink("$directory/$entry");
    }
    rmdir($directory);
}
