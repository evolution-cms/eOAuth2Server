<?php

declare(strict_types=1);

namespace EvolutionCMS\eOpenAuthServer;

/** Downloads a client ID metadata document without letting its URL reach internal addresses. */
final class ClientDocumentFetcher
{
    public const MAX_BYTES = 65536;

    private const TIMEOUT = 5;

    private const LOOPBACK = ['127.0.0.1' => ['127.0.0.1'], 'localhost' => ['127.0.0.1', '::1']];

    // IANA special-purpose ranges. Only IPv6 global unicast (2000::/3) is considered at all.
    private const BLOCKED_IPV4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24',
        '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
        '224.0.0.0/4', '240.0.0.0/4',
    ];
    private const BLOCKED_IPV6 = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    private readonly \Closure $resolve;
    private readonly \Closure $send;

    /**
     * $resolve: fn(string $host): string[] addresses.
     * $send: fn(array $options, Closure $header, Closure $body): int status, or 0 on failure. A callback returning false stops it.
     */
    public function __construct(?\Closure $resolve = null, ?\Closure $send = null)
    {
        $this->resolve = $resolve ?? self::resolve(...);
        $this->send = $send ?? self::send(...);
    }

    /** Returns the scheme, host and port, or null if the URL can never identify a client. */
    public static function parse(string $url): ?array
    {
        // The last label needs a letter: "127.1" and similar spellings are addresses to some resolvers.
        if (strlen($url) > ClientStore::MAX_ID_LENGTH || !preg_match(
            '~^(https?)://([a-z0-9.-]+)(?::([1-9][0-9]{0,4}))?(/[A-Za-z0-9._\~!$&\'()*+,;=:@%/-]+)$~D', $url, $parts,
        ) || !CallbackPattern::isHost($parts[2]) || !CallbackPattern::cleanPath($parts[4])) {
            return null;
        }
        [, $scheme, $host, $port] = $parts;
        if ($scheme === 'https') {
            return $port === '' && preg_match('~(?:^|\.)[a-z0-9-]*[a-z][a-z0-9-]*$~D', $host)
                && !isset(self::LOOPBACK[$host]) ? ['scheme' => $scheme, 'host' => $host, 'port' => 443] : null;
        }

        return isset(self::LOOPBACK[$host]) && (int)$port <= 65535
            && config('cms.settings.eOpenAuthServer.dev.allow_http_loopback', false) === true
            ? ['scheme' => $scheme, 'host' => $host, 'port' => $port === '' ? 80 : (int)$port] : null;
    }

    /** Returns the body and its caching headers, or null on any failure. */
    public function fetch(string $url): ?array
    {
        $target = self::parse($url);
        // No fallback without curl: PHP streams cannot pin the checked addresses.
        if ($target === null || !extension_loaded('curl')) {
            return null;
        }
        $addresses = $target['scheme'] === 'http' ? self::LOOPBACK[$target['host']] : ($this->resolve)($target['host']);
        if ($addresses === [] || ($target['scheme'] === 'https'
            && array_filter($addresses, static fn(string $ip): bool => !self::isPublic($ip)) !== [])) {
            return null;
        }

        $body = '';
        $headers = [];
        $complete = true;
        $status = ($this->send)(self::options($url, $target, $addresses),
            static function (string $line) use (&$headers): bool {
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = [];
                } elseif (preg_match('~^(cache-control|expires):(.*)$~is', $line, $header)) {
                    $name = strtolower($header[1]);
                    $headers[$name] = ltrim(($headers[$name] ?? '') . ',' . trim($header[2]), ',');
                }

                return true;
            },
            static function (string $chunk) use (&$body, &$complete): bool {
                $complete = $complete && strlen($body) + strlen($chunk) <= self::MAX_BYTES;
                if ($complete) {
                    $body .= $chunk;
                }

                return $complete;
            });

        return $status === 200 && $complete ? ['body' => $body, 'headers' => $headers] : null;
    }

    public static function isPublic(string $ip): bool
    {
        $address = @inet_pton($ip);
        if ($address === false) {
            return false;
        }
        if (strlen($address) === 4) {
            return !self::inRanges($address, self::BLOCKED_IPV4);
        }

        // Excludes loopback, private, link-local, multicast, NAT64 and IPv4-mapped addresses.
        return self::inRanges($address, ['2000::/3']) && !self::inRanges($address, self::BLOCKED_IPV6);
    }

    private static function inRanges(string $address, array $ranges): bool
    {
        foreach ($ranges as $range) {
            [$network, $bits] = explode('/', $range);
            $mask = str_repeat("\xff", intdiv((int)$bits, 8)) . ((int)$bits % 8 ? chr(0xff << (8 - (int)$bits % 8) & 0xff) : '');
            if (($address & str_pad($mask, strlen($address), "\0")) === inet_pton($network)) {
                return true;
            }
        }

        return false;
    }

    private static function options(string $url, array $target, array $addresses): array
    {
        $pinned = array_map(static fn(string $ip): string => str_contains($ip, ':') ? "[$ip]" : $ip, $addresses);

        return [
            CURLOPT_URL => $url,
            // The connection can only go to the addresses checked above, whatever DNS answers next.
            CURLOPT_RESOLVE => [$target['host'] . ':' . $target['port'] . ':' . implode(',', $pinned)],
            CURLOPT_PROTOCOLS => $target['scheme'] === 'https' ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
            CURLOPT_FOLLOWLOCATION => false,
            // An empty string also turns off proxies from the environment.
            CURLOPT_PROXY => '',
            CURLOPT_PATH_AS_IS => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'eOpenAuthServer',
        ];
    }

    private static function resolve(string $host): array
    {
        $addresses = [];
        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $field) {
            // The trailing dot keeps the resolver from appending local search domains.
            foreach (@dns_get_record($host . '.', $type) ?: [] as $record) {
                if (isset($record[$field])) {
                    $addresses[] = $record[$field];
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    private static function send(array $options, \Closure $header, \Closure $body): int
    {
        $curl = curl_init();
        $ready = curl_setopt_array($curl, $options + [
            CURLOPT_HEADERFUNCTION => static fn($curl, string $line): int => $header($line) ? strlen($line) : -1,
            CURLOPT_WRITEFUNCTION => static fn($curl, string $chunk): int => $body($chunk) ? strlen($chunk) : -1,
        ]);

        return $ready && curl_exec($curl) === true ? curl_getinfo($curl, CURLINFO_RESPONSE_CODE) : 0;
    }
}
