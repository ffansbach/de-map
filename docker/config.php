<?php

/*
 * web/config.php of the Docker image: every setting comes from an environment variable (docs/docker.md).
 * Without any variable the map works with OpenStreetMap tiles, a view of Germany and statistics in SQLite.
 */

$ffkEnv = function ($name, $default = '') {
    $value = getenv($name);

    return $value === false || $value === '' ? $default : $value;
};

$tileServerUrl = $ffkEnv('FFK_TILE_URL', 'https://tile.openstreetmap.de/{z}/{x}/{y}.png');
$tileServerAttribution = $ffkEnv('FFK_TILE_ATTRIBUTION', '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>');

$mapInitalView = [
    'latitude' => (float) $ffkEnv('FFK_MAP_LATITUDE', '51.16'),
    'longitude' => (float) $ffkEnv('FFK_MAP_LONGITUDE', '10.45'),
    'zoom' => (int) $ffkEnv('FFK_MAP_ZOOM', '6'),
];

$trackingCode = $ffkEnv('FFK_TRACKING_CODE');

// statistics tab: SQLite in the volume, MySQL/MariaDB with FFK_DB_HOST, off with FFK_STATS=0
if ($ffkEnv('FFK_STATS', '1') === '0') {
    $dbAccess = [];
} elseif ($ffkEnv('FFK_DB_HOST') !== '') {
    $dbAccess = [
        'host' => $ffkEnv('FFK_DB_HOST'),
        'db' => $ffkEnv('FFK_DB_NAME', 'freifunk_karte'),
        'user' => $ffkEnv('FFK_DB_USER', 'freifunk_karte'),
        'pass' => $ffkEnv('FFK_DB_PASSWORD'),
    ];
} else {
    $dbAccess = ['sqlite' => $ffkEnv('FFK_DATA_DIR', '/data') . '/var/stats.sqlite'];
}

// the token log_to_db.php checks: FFK_STATS_TOKEN, or the one setup.php made at the start of the container
$setDataLogPointToken = $ffkEnv('FFK_STATS_TOKEN');

if ($setDataLogPointToken === '' && is_file($ffkEnv('FFK_DATA_DIR', '/data') . '/var/stats-token')) {
    $setDataLogPointToken = trim((string) file_get_contents($ffkEnv('FFK_DATA_DIR', '/data') . '/var/stats-token'));
}

unset($ffkEnv);
