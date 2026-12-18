<?php
/* SPDX-License-Identifier: AGPL-3.0-only
 * Run: php tests/z-push-top-server.php
 */

class StopBeforeTop extends RuntimeException {}
class ZPush {
    public static function CheckConfig() { throw new StopBeforeTop(); }
}
class Utils {
    public static function GetCommandFromCode($code) { return 'Ping'; }
}

function check($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// PHP 8.5 reports deprecated syntax in the existing terminal code.
set_error_handler(static function ($severity) { return $severity === E_DEPRECATED; });
$source = __DIR__ . '/../src';
chdir($source);
require_once 'vendor/autoload.php';
define('ZPUSH_CONFIG', $source . '/version.php');
try {
    require 'z-push-top.php';
} catch (StopBeforeTop) {
    // Load the real display class without starting the terminal or IPC.
}

$class = new ReflectionClass('ZPushTop');
$top = $class->newInstanceWithoutConstructor();
$now = time();
$top->currenttime = $now;
foreach (['showPush' => true, 'showTermSec' => 15, 'filter' => false, 'wide' => false,
    'pingInterval' => 20, 'scrSize' => ['width' => 181, 'height' => 24]] as $property => $value) {
    $class->getProperty($property)->setValue($top, $value);
}
$processData = $class->getMethod('processData');
$getLine = $class->getMethod('getLine');
$row = [
    'pid' => 77, 'ip' => '192.0.2.1', 'user' => 'user', 'command' => 0,
    'start' => $now - 20, 'update' => $now, 'devid' => 'device',
    'devagent' => 'agent', 'ended' => 0, 'push' => false, 'addinfo' => 'hello',
];
$header = ['pid' => 'PID', 'server' => 'SERVER', 'ip' => 'IP', 'user' => 'USER',
    'command' => 'COMMAND', 'time' => 'TIME', 'devagent' => 'AGENT',
    'devid' => 'DEVID', 'addinfo' => 'Additional Information'];

foreach (['linesActive' => [0, 0], 'linesOpen' => [3, 0], 'linesUnknown' => [5, 0], 'linesTerm' => [0, $now]] as $bucket => [$age, $ended]) {
    $entry = array_replace($row, ['update' => $now - $age, 'ended' => $ended]);
    $processData->invoke($top, ['device' => ['user' => [
        '77:node-a' => $entry + ['server' => 'api-prod-east-01-blue'],
        '77:node-b' => $entry + ['server' => 'api-prod-west-01-blue'],
        77 => $entry,
    ]]]);
    $rows = $class->getProperty($bucket)->getValue($top);
    check(count($rows) === 3, "Lost equal-PID row in $bucket");
    $visibleHeader = substr($getLine->invoke($top, $header, true), 0, 80);
    $headerColumn = strpos($visibleHeader, 'SERVER');
    $ipColumn = strpos($visibleHeader, 'IP');
    $serverLabels = [];
    check($headerColumn !== false, "Missing server column in the 80-column $bucket header");
    foreach ($rows as $record) {
        $visible = substr($getLine->invoke($top, $record), 0, 80);
        check(strpos($visible, $record['ip']) === $ipColumn, "IP must align in $bucket");
        check(str_contains($visible, 'device'), "Device ID not visible in $bucket");
        $label = trim(substr($visible, $headerColumn, $ipColumn - $headerColumn));
        if (isset($record['server'])) {
            check($label !== '', "Server not visible in $bucket");
            $serverLabels[] = $label;
        } else {
            check($label === '', "Legacy server must be blank in $bucket");
        }
    }
    check(count(array_unique($serverLabels)) === 2, "Equal shortened server labels in $bucket");
    $class->getProperty('wide')->setValue($top, true);
    foreach ($rows as $record) {
        if (isset($record['server'])) {
            $wideLine = substr($getLine->invoke($top, $record), 0, 180);
            check(str_contains($wideLine, $record['server']), "Full server ID not visible in wide $bucket");
        }
    }
    $class->getProperty('wide')->setValue($top, false);
}

$east = $row + ['server' => 'api-prod-east-01-blue'];
$west = $row + ['server' => 'api-prod-west-01-blue'];
$processData->invoke($top, ['device' => ['user' => ['77:east' => $east, '77:west' => $west]]]);
$westLine = $getLine->invoke($top, $west + ['time' => 20]);
$processData->invoke($top, ['device' => ['user' => ['77:west' => $west]]]);
check($getLine->invoke($top, $west + ['time' => 20]) === $westLine, 'A remaining server must retain its visible label');

$old = array_replace($row, ['pid' => 9999, 'update' => $now - 1]);
$new = array_replace($row, ['pid' => 9]);
$processData->invoke($top, ['device' => ['user' => [9999 => $old, '9:node' => $new + ['server' => 'node'], 9 => $new]]]);
$updates = array_column($class->getProperty('linesActive')->getValue($top), 'update');
check($updates === [$now, $now, $now - 1], 'A mixed view must order rows by update time instead of process key length');

$long = $row + ['server' => 'api-prod-west-region-one-backend-01-blue'];
$processData->invoke($top, ['device' => ['user' => ['77:long' => $long]]]);
$class->getProperty('wide')->setValue($top, true);
$visible = substr($getLine->invoke($top, $long + ['time' => 20]), 0, 181);
check(str_contains($visible, $long['server']), 'A long server ID must use available wide columns');
check(str_contains($visible, 'device'), 'Wide mode must also show the device ID');
$class->getProperty('wide')->setValue($top, false);

$overlong = $row + ['server' => 'api-prod-west-region-one-backend-01-blue-pod-east-123456789xyz'];
$short = $row + ['server' => 'api-pro..789xyz'];
$processData->invoke($top, ['device' => ['user' => ['77:overlong' => $overlong]]]);
$processData->invoke($top, ['device' => ['user' => ['77:overlong' => $overlong, '77:short' => $short]]]);
$collisionRows = $class->getProperty('linesActive')->getValue($top);
check(count($collisionRows) === 2, 'The long and short server must both have their own row');
$class->getProperty('wide')->setValue($top, true);
$visibleRows = array_map(fn ($entry) => substr($getLine->invoke($top, $entry), 0, 181), $collisionRows);
check(count(array_unique($visibleRows)) === 2, 'An overlong server and a matching short ID must remain distinct in wide mode');
$class->getProperty('scrSize')->setValue($top, ['width' => 220, 'height' => 24]);
foreach ($collisionRows as $entry) {
    $visible = substr($getLine->invoke($top, $entry), 0, 220);
    check(str_contains($visible, $entry['server']), 'All server IDs must be visible once the screen is wide enough');
}
$class->getProperty('scrSize')->setValue($top, ['width' => 181, 'height' => 24]);
$class->getProperty('wide')->setValue($top, false);
foreach ($collisionRows as $entry) {
    $visible = substr($getLine->invoke($top, $entry), 0, 80);
    check(str_contains($visible, ' 192.0.2.1'), 'A server label must leave a separator before the IP address');
}

$processData->invoke($top, ['device' => ['user' => [77 => $row]]]);
$legacyRow = $class->getProperty('linesActive')->getValue($top)[$now . '77'];
$legacyLine = $getLine->invoke($top, $legacyRow);
check(!str_contains($getLine->invoke($top, $header, true), 'SERVER'), 'Legacy rows do not need a server column');
check(str_starts_with($legacyLine, '77      192.0.2.1'), 'The legacy IP column must stay next to the PID');
check(strpos($legacyLine, 'hello') === 78, 'The legacy information column must stay in the same position');
echo "z-push-top server column checks passed\n";
