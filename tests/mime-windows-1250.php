<?php
/* SPDX-License-Identifier: AGPL-3.0-only
 * Run: php tests/mime-windows-1250.php
 * Requires mbstring and iconv with Windows-1250 support. Without iconv,
 * mb_scrub can produce valid UTF-8 but cannot recover the original letters.
 * Synthetic RFC 2047 headers only. No account or backend required.
 */
require_once __DIR__ . '/../src/include/mimeDecode.php';

$polish = 'Zażółć gęślą jaźń';
$cases = [
    // Fixed wire values keep the test independent of the converter under test.
    'Windows-1250 Base64' => ['=?Windows-1250?B?WmG/87PmIGfqnGy5IGphn/E=?=', $polish],
    'Windows-1250 Q' => ['=?windows-1250?Q?Za=BF=F3=B3=E6_g=EA=9Cl=B9_ja=9F=F1?=', $polish],
    'CP1250 Base64' => ['=?CP1250?B?WmG/87PmIGfqnGy5IGphn/E=?=', $polish],
    'CP1250 Q' => ['=?cp1250?Q?Za=BF=F3=B3=E6_g=EA=9Cl=B9_ja=9F=F1?=', $polish],
    'adjacent charsets' => ['Re: =?UTF-8?Q?caf=C3=A9_?= =?WINDOWS-1250?Q?=A3=F3d=9F?=', 'Re: café Łódź'],
    'ISO-8859-2' => ['=?ISO-8859-2?B?WmG/87PmIGfqtmyxIGphvPE=?=', $polish],
    'UTF-8' => ['=?UTF-8?Q?=C5=81=C3=B3d=C5=BA?=', 'Łódź'],
    'plain ASCII' => ['Meeting at 10', 'Meeting at 10'],
];

// Where //IGNORE is supported, the valid letters must survive an undefined byte.
// Other iconv implementations may substitute characters or reject the encoding.
foreach (['81', '83', '88', '90', '98'] as $hex) {
    $canIgnore = function_exists('iconv') && @iconv('WINDOWS-1250', 'UTF-8//IGNORE', "a" . hex2bin($hex) . "b") === 'ab';
    $cases["undefined byte 0x$hex"] = ["=?windows-1250?Q?=A3=F3d=$hex?=", $canIgnore ? 'Łód' : null];
}

$failed = 0;
foreach ($cases as $name => [$wire, $expected]) {
    $parser = new Mail_mimeDecode("Subject: $wire\r\nThread-Topic: $wire\r\n\r\n");
    $message = $parser->decode(['decode_headers' => 'utf-8', 'charset' => 'utf-8']);
    foreach (['subject', 'thread-topic'] as $field) {
        $actual = $message->headers[$field] ?? null;
        $ok = $expected !== null ? $actual === $expected
            : is_string($actual) && mb_check_encoding($actual, 'UTF-8') && str_contains($actual, 'd');
        if (!$ok) {
            fwrite(STDERR, "FAIL $name ($field)\n");
            ++$failed;
        }
    }
}
if ($failed) {
    exit(1);
}
echo "PASS MIME header decoding\n";
