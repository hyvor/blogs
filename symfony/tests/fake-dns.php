<?php

/**
 * Fake DNS for NoPrivateNetworkHttpClient (used by UntrustedHttpClient).
 * Hosts in FakeDns::$hosts resolve to the given IPv4; others use real DNS.
 * Use it for mocked responses on hosts that don't resolve, or to test hosts resolving to private IPs.
 * Must be loaded before Symfony\Component\HttpClient first calls gethostbynamel().
 */

namespace App\Tests {

    final class FakeDns
    {
        public const string PUBLIC_IP = '93.184.215.14';

        /** @var array<string, string> host => IPv4 */
        public static array $hosts = [];

        /**
         * @param array<string, string>|list<string> $hosts host => IP, or a list of hosts resolving to PUBLIC_IP
         */
        public static function set(array $hosts): void
        {
            self::$hosts = [];
            foreach ($hosts as $key => $value) {
                if (is_int($key)) {
                    self::$hosts[$value] = self::PUBLIC_IP;
                } else {
                    self::$hosts[$key] = $value;
                }
            }
        }
    }
}

namespace Symfony\Component\HttpClient {

    use App\Tests\FakeDns;

    /**
     * @return string[]|false
     */
    function gethostbynamel(string $hostname): array|false
    {
        if (isset(FakeDns::$hosts[$hostname])) {
            return [FakeDns::$hosts[$hostname]];
        }
        return \gethostbynamel($hostname);
    }
}
