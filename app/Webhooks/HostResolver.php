<?php

declare(strict_types=1);

namespace App\Webhooks;

class HostResolver
{
    /**
     * @return list<string> Every IP address the name points to now, empty when there is none.
     */
    public function addresses(string $host): array
    {
        // Unlike a DNS lookup, gethostbynamel() also reads the server's hosts file.
        $ipv4 = gethostbynamel($host) ?: [];
        $ipv6 = @dns_get_record($host, DNS_AAAA) ?: [];

        return array_values(array_unique([...$ipv4, ...array_column($ipv6, 'ipv6')]));
    }
}
