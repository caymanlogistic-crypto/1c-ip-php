<?php
declare(strict_types=1);

namespace Modules\Integrations;

final class PublishedSiteLinks
{
    public const DEFAULT_ORIGIN = 'https://ui.89.208.213.14.sslip.io';

    public static function configuredOrigin(): ?string
    {
        $origin = getenv('IPPHP_PUBLIC_ORIGIN', true);
        if ($origin === false || $origin === '') return null;

        $label = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';
        if (strlen($origin) > 264 || !preg_match('~\Ahttps://('.$label.'(?:\.'.$label.')*)(?::([0-9]{1,5}))?/?\z~D', $origin, $parts)
            || strlen($parts[1]) > 253) {
            throw new \RuntimeException('IPPHP_PUBLIC_ORIGIN_INVALID');
        }
        $host = strtolower($parts[1]);
        if (preg_match('/\A[0-9.]+\z/D', $host) && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new \RuntimeException('IPPHP_PUBLIC_ORIGIN_INVALID');
        }
        $port = (int)($parts[2] ?? 443);
        if ($port < 1 || $port > 65535) throw new \RuntimeException('IPPHP_PUBLIC_ORIGIN_INVALID');
        return 'https://'.$host.($port === 443 ? '' : ':'.$port);
    }

    public static function origin(): string
    {
        return self::configuredOrigin() ?? self::DEFAULT_ORIGIN;
    }

    public static function contract(int $id): string
    {
        return self::origin().'/rental/contract?id='.$id;
    }
}
