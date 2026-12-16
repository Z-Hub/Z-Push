<?php
/* SPDX-License-Identifier: AGPL-3.0-only
 * Run: php tests/dav-username.php
 * Exercise both backends with the sample configs and no network requests.
 */
define('ZPUSH_VERSION', 'regression-test');
set_error_handler(function ($severity, $message, $file, $line) {
    // Ignore existing Serializable interface deprecations.
    if ($severity === E_DEPRECATED) return true;
    throw new ErrorException($message, 0, $severity, $file, $line);
});
set_include_path(__DIR__ . '/../src' . PATH_SEPARATOR . get_include_path());
require __DIR__ . '/../src/vendor/autoload.php';

class ZLog {
    public static function Write($level, $message) {}
}

class CalDAVClient {
    public static $login;

    public function __construct($url, $username, $password) {
        self::$login = [parse_url($url, PHP_URL_PATH), $username, $password];
    }

    public function CheckConnection() { return true; }
}

class carddav_backend {
    public static $login;
    private $path;

    public function __construct($url, $extension) {
        $this->path = parse_url($url, PHP_URL_PATH);
    }

    public function set_auth($username, $password) {
        self::$login = [$this->path, $username, $password];
    }

    public function check_connection() { return true; }
    public function get() { return false; }
}

function checkLogin($username, $domain, $path, $caldavUser, $carddavUser) {
    $caldav = new BackendCalDAV();
    $carddav = new BackendCardDAV();
    $caldav->Logon($username, $domain, 'test-password');
    $carddav->Logon($username, $domain, 'test-password');
    if (CalDAVClient::$login !== [$path, $caldavUser, 'test-password']) {
        throw new RuntimeException("Unexpected CalDAV login for $username");
    }
    if (carddav_backend::$login !== [$path, $carddavUser, 'test-password']) {
        throw new RuntimeException("Unexpected CardDAV login for $username");
    }
    if ($carddav->GetFolder('contacts')->displayname !== "$username Addressbook") {
        throw new RuntimeException('CardDAV folder name changed');
    }
}

checkLogin('alice+work@example.org', '', '/caldav.php/alice%2Bwork@example.org/',
    'alice+work@example.org', 'alice+work@example.org');

define('CALDAV_USERNAME', '%l@example.com');
checkLogin('alice', '', '/caldav.php/alice/', 'alice@example.com', 'alice');

define('CARDDAV_USERNAME', '%l@%d');
checkLogin('alice', 'team.org', '/caldav.php/alice/', 'alice@example.com', 'alice@team.org');
checkLogin('alice+work@example.org', 'team.org', '/caldav.php/alice%2Bwork@example.org/',
    'alice+work@example.com', 'alice+work@team.org');
// Treat placeholders in the username as literal text.
checkLogin('alice%u@example.org', 'team.org', '/caldav.php/alice%25u@example.org/',
    'alice%u@example.com', 'alice%u@team.org');
restore_error_handler();
echo "DAV username tests passed\n";
