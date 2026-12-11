<?php
/**
 * Log the number of nodes to the statistics database (MySQL or SQLite, see lib/log.php).
 * Those logs are used in the frontend to show a chart with historic data.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/log.php';

// strings only and compared as such: "10" must not equal "1e1", and the time of the check tells nothing
if (!is_string($setDataLogPointToken) || $setDataLogPointToken === ''
    || !isset($_REQUEST['token']) || !is_string($_REQUEST['token'])
    || !hash_equals($setDataLogPointToken, $_REQUEST['token'])) {
    return;
}

if (!log::isConfigured($dbAccess)) {
    echo 'no db config found';
    return;
}

// the details (host, user name, path) go to the server's error log, not into the response
$log = log::connect($dbAccess);

if ($log === null) {
    http_response_code(500);
    echo 'database not available';
    return;
}

$nodesJson = file_get_contents(__DIR__ . '/cache/result_routers.json');
$nodes = json_decode($nodesJson);

if (is_array($nodes) && sizeof($nodes) > 0) {
    $log->add(sizeof($nodes));
}
