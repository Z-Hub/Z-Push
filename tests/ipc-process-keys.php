<?php
/* SPDX-License-Identifier: AGPL-3.0-only
 * Run: php tests/ipc-process-keys.php [explicit|hostname|disabled|legacy]
 */

require __DIR__ . '/../src/vendor/autoload.php';

class Request {
    public static function GetDeviceID() { return 'device'; }
    public static function GetAuthUserString() { return 'user'; }
    public static function GetRemoteAddr() { return '192.0.2.1'; }
    public static function GetDeviceType() { return 'test'; }
    public static function GetUserAgent() { return 'test'; }
    public static function GetCommandCode() { return 0; }
}

class ZLog {
    public static function Write($level, $message) {}
}

class InMemoryIpcProvider implements IIpcProvider {
    public static $data = [];
    private $type;

    public function __construct($type, $allocate, $class, $serverKey) { $this->type = $type; }
    public function ReInitIPC() { return false; }
    public function Clean() { return false; }
    public function IsActive() { return true; }
    public function BlockMutex() { return true; }
    public function ReleaseMutex() { return true; }
    public function HasData($id = 2) { return isset(self::$data[$this->type][$id]); }
    public function GetData($id = 2) { return self::$data[$this->type][$id] ?? false; }
    public function SetData($data, $id = 2) {
        self::$data[$this->type][$id] = $data;
        return true;
    }
}

function check($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

define('IPC_PROVIDER', InMemoryIpcProvider::class);
$mode = $argv[1] ?? 'explicit';
$settings = ['explicit' => 'node-a', 'hostname' => true, 'disabled' => false, 'legacy' => false];
check(array_key_exists($mode, $settings), 'Unknown test mode');
if ($mode !== 'legacy') {
    define('IPC_SERVER_ID', $settings[$mode]);
}
$server = $mode === 'hostname' ? gethostname() : $settings[$mode];
$pid = getmypid();
$key = $server ? $pid . ':' . $server : $pid;
$peerKey = $server ? $pid . ':' . $server . '-peer' : $pid + 1;
$pings = &InMemoryIpcProvider::$data['device-2'][2]['device']['user'];
$pings = [$peerKey => time() - 10];

$ping = new PingTracking();
check(count($pings) === 2 && isset($pings[$key]), 'The new Ping must have its own entry');
check(!$ping->DoForcePingTimeout(), 'An older Ping must not end the current Ping');
$pings[$peerKey] = $pings[$key] + 1;
check($ping->DoForcePingTimeout(), 'A newer Ping must end the current Ping');
$pings[$peerKey] = $pings[$key];
check($ping->DoForcePingTimeout(), 'A tie must have a consistent winner');
if ($server) {
    unset($pings[$peerKey]);
    $olderKey = ($pid - 1) . ':' . $server . '-peer';
    $pings[$olderKey] = $pings[$key];
    check(!$ping->DoForcePingTimeout(), 'A lower numeric PID must still lose a tie');
    unset($pings[$olderKey]);
    $pings[$pid] = $pings[$key];
    check(!$ping->DoForcePingTimeout(), 'A legacy entry with the same PID must lose a tie');
    unset($pings[$pid]);
    $pings[$peerKey] = $pings[$key];
}
unset($ping);
check(array_keys($pings) === [$peerKey], 'Ending a Ping must leave the other entry intact');

InMemoryIpcProvider::$data[20][TopCollector::ENABLEDAT] = time();
$topdata = &InMemoryIpcProvider::$data[20][TopCollector::TOPDATA]['device']['user'];
$topdata = [$peerKey => ['pid' => $pid, 'addinfo' => 'peer']];
$collector = new TopCollector();
check(count($topdata) === 2 && isset($topdata[$key]), 'TopCollector must keep both entries');
check($topdata[$key]['pid'] === $pid, 'The reported PID must remain numeric and unchanged');
check(($topdata[$key]['server'] ?? false) === $server, 'The server should be reported only when enabled');
unset($collector);
check($topdata[$peerKey]['addinfo'] === 'peer', 'Ending a request must not overwrite the peer data');

echo "IPC process key checks passed ($mode)\n";
