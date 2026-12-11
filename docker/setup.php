<?php

/*
 * Runs at every start of the container (entrypoint.sh), as root, before the web server: prepares /data
 * and writes the parser's config files from the environment (docs/docker.md). The container's file
 * system is new after every deploy, so the files are always written again; nothing here is kept.
 *
 * FFK_DATA_DIR and FFK_CONFIG_DIR exist for the tests; in the image they are /data and /app/config.
 */

declare(strict_types=1);

$env = static function (string $name, string $default = ''): string {
    $value = getenv($name);

    return $value === false || $value === '' ? $default : $value;
};

$fail = static function (string $message): never {
    fwrite(STDERR, 'ffk-setup: ' . $message . PHP_EOL);
    exit(1);
};

$dataDir = rtrim($env('FFK_DATA_DIR', '/data'), '/');
$configDir = rtrim($env('FFK_CONFIG_DIR', dirname(__DIR__) . '/config'), '/');

foreach ([$dataDir . '/cache', $dataDir . '/var'] as $directory) {
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        $fail('cannot create ' . $directory);
    }
}

/** @param array<string, mixed> $data */
$writeJson = static function (string $file, array $data) use ($fail): void {
    if (file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL) === false) {
        $fail('cannot write ' . $file);
    }
};

// where the parser delivers: straight into the map's cache directory, with the checks of upload.php
$local = ['type' => 'local', 'directory' => $dataDir . '/cache', 'required' => true];

foreach (['FFK_MIN_COMMUNITIES' => 'minCommunities', 'FFK_MIN_ROUTERS' => 'minRouters'] as $variable => $key) {
    if ($env($variable) !== '') {
        if (preg_match('/^\d+$/', $env($variable)) !== 1) {
            $fail($variable . ' must be a whole number');
        }

        $local[$key] = (int) $env($variable);
    }
}

if ($env('FFK_MAX_SHRINK') !== '') {
    if (!is_numeric($env('FFK_MAX_SHRINK'))) {
        $fail('FFK_MAX_SHRINK must be a number between 0 and 1');
    }

    $local['maxShrink'] = (float) $env('FFK_MAX_SHRINK');
}

$upload = ['publishers' => [$local]];

// statistics: after a successful run the parser asks log_to_db.php of its own web server to count the nodes
if ($env('FFK_STATS', '1') !== '0') {
    $token = $env('FFK_STATS_TOKEN');
    $tokenFile = $dataDir . '/var/stats-token';

    if ($token === '') {
        $token = is_file($tokenFile) ? trim((string) file_get_contents($tokenFile)) : '';

        if ($token === '') {
            $token = bin2hex(random_bytes(32));
            file_put_contents($tokenFile, $token . PHP_EOL);
        }

        chmod($tokenFile, 0640);
    }

    $upload['statsPingUrl'] = 'http://127.0.0.1/log_to_db.php?token=' . rawurlencode($token);
}

$writeJson($configDir . '/upload.local.json', $upload);

// admin UI: without a password hash it lets nobody in from outside
$admin = ['db' => $dataDir . '/var/parser.sqlite', 'user' => 'admin'];

foreach (['FFK_ADMIN_USER' => 'user', 'FFK_ADMIN_PASSWORD_HASH' => 'passwordHash', 'FFK_ADMIN_TITLE' => 'title', 'FFK_TIMEZONE' => 'timezone'] as $variable => $key) {
    if ($env($variable) !== '') {
        $admin[$key] = $env($variable);
    }
}

if (isset($admin['passwordHash']) && password_get_info($admin['passwordHash'])['algo'] === null) {
    $fail('FFK_ADMIN_PASSWORD_HASH is no password hash (make one with: bin/parser admin:password; in Coolify mark the variable as literal, the hash contains "$")');
}

$writeJson($configDir . '/admin.local.json', $admin);

// healthchecks.io / InfluxDB: the whole JSON of config/integrations.local.json in one variable
$integrationsFile = $configDir . '/integrations.local.json';

if ($env('FFK_INTEGRATIONS_JSON') !== '') {
    $integrations = json_decode($env('FFK_INTEGRATIONS_JSON'), true);

    if (!is_array($integrations)) {
        $fail('FFK_INTEGRATIONS_JSON is not a JSON object');
    }

    $writeJson($integrationsFile, $integrations);
} elseif (is_file($integrationsFile)) {
    unlink($integrationsFile);
}

echo 'ffk-setup: configuration written' . ($env('FFK_ADMIN_PASSWORD_HASH') === '' ? ' (admin UI locked: no FFK_ADMIN_PASSWORD_HASH)' : '') . PHP_EOL;
