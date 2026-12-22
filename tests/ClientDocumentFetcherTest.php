<?php

declare(strict_types=1);

use EvolutionCMS\eOpenAuthServer\ClientDocumentFetcher;

require __DIR__ . '/bootstrap.php';

boot([]);
$url = 'https://chatgpt.com/oauth/client.json';
$loopback = 'cms.settings.eOpenAuthServer.dev.allow_http_loopback';

verify(ClientDocumentFetcher::parse($url) === ['scheme' => 'https', 'host' => 'chatgpt.com', 'port' => 443], 'Document URL');
foreach ([
    'http://chatgpt.com/c', 'https://chatgpt.com', 'https://chatgpt.com/', 'https://chatgpt.com:443/c', 'https://chatgpt.com:8443/c',
    'https://user@chatgpt.com/c', 'https://user:pw@chatgpt.com/c', 'https://chatgpt.com/c?x=1', 'https://chatgpt.com/c?', 'https://chatgpt.com/c#x',
    'https://chatgpt.com/a/../c', 'https://chatgpt.com/%2e%2e/c', 'https://chatgpt.com/a\\c', "https://chatgpt.com/c\n", 'https://chatgpt.com/ c',
    'https://ChatGPT.com/c', 'HTTPS://chatgpt.com/c', 'https://chatgpt.com./c', 'https://127.0.0.1/c', 'https://127.1/c', 'https://2130706433/c',
    'https://[::1]/c', 'https://localhost/c', 'http://localhost/c', 'ftp://chatgpt.com/c', '//chatgpt.com/c', 'chatgpt',
    'https://chatgpt.com/' . str_repeat('a', 172),
] as $bad) {
    verify(ClientDocumentFetcher::parse($bad) === null, "Refused URL: $bad");
}
verify(ClientDocumentFetcher::parse('https://chatgpt.com/' . str_repeat('a', 171)) !== null, 'Longest URL');

config()->set($loopback, true);
verify(ClientDocumentFetcher::parse('http://127.0.0.1:8390/c')['port'] === 8390, 'Development loopback');
foreach (['http://127.0.0.2/c', 'http://10.0.0.1/c', 'http://chatgpt.com/c', 'https://localhost/c', 'http://localhost:65536/c', 'http://localhost.evil.test/c'] as $bad) {
    verify(ClientDocumentFetcher::parse($bad) === null, "The development flag only allows loopback: $bad");
}
config()->set($loopback, false);

foreach (['104.18.32.47', '8.8.8.8', '172.15.255.255', '172.32.0.1', '100.63.255.255', '100.128.0.1', '2606:4700::6812:202f', '2a00:1450::1'] as $ip) {
    verify(ClientDocumentFetcher::isPublic($ip), "Public: $ip");
}
$private = [
    '0.0.0.0', '0.1.2.3', '10.1.2.3', '100.64.0.1', '100.127.255.255', '127.0.0.1', '127.9.9.9', '169.254.169.254', '172.16.0.1', '172.31.255.255',
    '192.0.0.1', '192.0.2.1', '192.168.1.1', '198.18.0.1', '198.19.255.255', '198.51.100.1', '203.0.113.1', '224.0.0.1', '240.0.0.1', '255.255.255.255',
    '::', '::1', '::ffff:8.8.8.8', '::ffff:127.0.0.1', '::ffff:a00:1', '::127.0.0.1', '64:ff9b::a00:1', 'fc00::1', 'fd12::1', 'fe80::1', 'fec0::1',
    'ff02::1', '100::1', '2001::1', '2001:db8::1', '2002:a00:1::1', '3fff::1', '', 'localhost', '127.1',
];
foreach ($private as $ip) {
    verify(!ClientDocumentFetcher::isPublic($ip), "Not public: $ip");
}

$sent = [];
$fetcher = static function (array $addresses, int $status = 200, array $chunks = ['{}']) use (&$sent): ClientDocumentFetcher {
    $sent = [];

    return new ClientDocumentFetcher(static fn(string $host): array => $addresses,
        static function (array $options, Closure $header, Closure $body) use (&$sent, $status, $chunks): int {
            $sent[] = $options;
            $header("HTTP/1.1 200 OK\r\n");
            $header("Cache-Control: public\r\n");
            $header("cache-control: max-age=600\r\n");
            foreach ($chunks as $chunk) {
                if (!$body($chunk)) {
                    break;
                }
            }

            // Reports success even after a refused chunk: the size limit must not depend on the transport.
            return $status;
        });
};

verify($fetcher(['104.18.32.47', '2606:4700::1'])->fetch($url) === ['body' => '{}', 'headers' => ['cache-control' => 'public,max-age=600']], 'Document');
$options = $sent[0];
verify($options[CURLOPT_URL] === $url && $options[CURLOPT_RESOLVE] === ['chatgpt.com:443:104.18.32.47,[2606:4700::1]'], 'Checked addresses are pinned');
verify($options[CURLOPT_PROXY] === '' && $options[CURLOPT_FOLLOWLOCATION] === false && $options[CURLOPT_PROTOCOLS] === CURLPROTO_HTTPS
    && $options[CURLOPT_TIMEOUT] === 5 && $options[CURLOPT_SSL_VERIFYPEER] === true && $options[CURLOPT_SSL_VERIFYHOST] === 2, 'Connection options');
foreach ($private as $ip) {
    verify($fetcher([$ip])->fetch($url) === null && $sent === [], "No request to $ip");
    verify($fetcher(['104.18.32.47', $ip])->fetch($url) === null && $sent === [], "No request when one address is $ip");
}
verify($fetcher([])->fetch($url) === null && $sent === [], 'Unresolved host');
verify($fetcher(['104.18.32.47'])->fetch('https://chatgpt.com/c?x') === null && $sent === [], 'Refused URL is not requested');
foreach ([0, 201, 204, 301, 302, 304, 404, 500] as $status) {
    verify($fetcher(['104.18.32.47'], $status)->fetch($url) === null && count($sent) === 1, "Status $status");
}
$half = str_repeat('a', 32768);
verify(strlen($fetcher(['104.18.32.47'], 200, [$half, $half])->fetch($url)['body']) === 65536, 'Largest document');
verify($fetcher(['104.18.32.47'], 200, [$half, $half, 'a'])->fetch($url) === null, 'Oversized document');

// The real transport, against a server on this machine only.
$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
$null = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/document-server.php'], [1 => $null, 2 => $null], $pipes);
register_shutdown_function(static fn() => proc_terminate($server));
for ($attempt = 0; $attempt < 50 && !($socket = @fsockopen('127.0.0.1', $port)); $attempt++) {
    usleep(100000);
}
verify($socket !== false, 'Local server is running');
fclose($socket);

config()->set($loopback, true);
// Neither may be used: the port is closed.
putenv('http_proxy=http://127.0.0.1:1');
putenv('ALL_PROXY=http://127.0.0.1:1');
$real = new ClientDocumentFetcher();
$document = $real->fetch("http://127.0.0.1:$port/ok");
verify($document === ['body' => '{}', 'headers' => ['cache-control' => 'max-age=600', 'expires' => '0']], 'Real download');
verify($real->fetch("http://localhost:$port/ok") !== null, 'Several pinned addresses');
verify($real->fetch("http://127.0.0.1:$port/redirect") === null, 'Redirect is not followed');
verify(strlen($real->fetch("http://127.0.0.1:$port/limit")['body']) === 65536, 'Largest real document');
verify($real->fetch("http://127.0.0.1:$port/large") === null, 'Oversized real document');
verify($real->fetch("http://127.0.0.1:$port/error") === null, 'Server error');

// The host name does not exist, so only pinning can make this request succeed.
$pinned = null;
(new ClientDocumentFetcher(send: static function (array $options) use (&$pinned): int {
    $pinned = $options;

    return 0;
}))->fetch("http://127.0.0.1:$port/ok");
$curl = curl_init();
curl_setopt_array($curl, [
    CURLOPT_URL => "http://pinned.invalid:$port/pinned",
    CURLOPT_RESOLVE => [str_replace('127.0.0.1:' . $port . ':', "pinned.invalid:$port:", $pinned[CURLOPT_RESOLVE][0])],
    CURLOPT_RETURNTRANSFER => true,
] + $pinned);
verify(json_decode((string)curl_exec($curl), true) === ['host' => "pinned.invalid:$port", 'path' => '/pinned'], 'Pinned address is used instead of DNS');

echo "Client document fetcher tests passed\n";
