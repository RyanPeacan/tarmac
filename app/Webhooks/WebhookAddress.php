<?php

declare(strict_types=1);

namespace App\Webhooks;

use App\Exceptions\InvalidWebhookAddressException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\IpUtils;

class WebhookAddress
{
    private const int MAX_LENGTH = 2048;

    public function __construct(private HostResolver $resolver) {}

    /**
     * Looks the name up now, and refuses it when any of its IP addresses is private.
     *
     * @return array{host: string, port: int, ips: list<string>} Where to connect. Looking the name up again could give another answer.
     *
     * @throws InvalidWebhookAddressException
     */
    public function check(#[SensitiveParameter] string $address): array
    {
        // Stricter than the standard, so that cURL can't read another host into it than this does.
        $isValid = strlen($address) <= self::MAX_LENGTH && preg_match(
            '~^https://(?<host>(?:[a-z0-9_-]+\.)*[a-z0-9_-]+|\[[0-9a-f:.]+\])(?::(?<port>\d{1,5}))?(?:[/?][\x21-\x7e]*)?$~iD',
            $address,
            $parts,
        ) === 1;

        if (! $isValid || str_contains($address, '\\')) {
            throw InvalidWebhookAddressException::malformed();
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $port = ($parts['port'] ?? '') === '' ? 443 : (int) $parts['port'];
        $isIpv6 = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $isIp = $isIpv6 || filter_var($host, FILTER_VALIDATE_IP) !== false;

        if ($port < 1 || $port > 65535 || $isIpv6 !== str_starts_with($parts['host'], '[')) {
            throw InvalidWebhookAddressException::malformed();
        }

        // cURL reads names like 2130706433, 127.1 and 0x7f.1 as IP addresses, without looking them up.
        if (! $isIp && preg_match('~(^|\.)(\d+|0x[0-9a-f]*)$~D', $host) === 1) {
            throw InvalidWebhookAddressException::malformed();
        }

        $ips = $isIp ? [$host] : $this->resolver->addresses($host);

        if ($ips === []) {
            throw InvalidWebhookAddressException::notFound();
        }

        if (! config()->boolean('tarmac.allow_private_webhooks') && array_any($ips, IpUtils::isPrivateIp(...))) {
            throw InvalidWebhookAddressException::private();
        }

        return ['host' => $host, 'port' => $port, 'ips' => $ips];
    }
}
