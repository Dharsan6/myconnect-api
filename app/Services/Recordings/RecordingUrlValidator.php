<?php

namespace App\Services\Recordings;

use InvalidArgumentException;

/**
 * Validates provider recording download URLs against strict HTTPS, allowlisted hosts,
 * and non-private DNS resolution targets to prevent SSRF and unsafe redirects.
 */
class RecordingUrlValidator
{
    /** @var callable|null */
    private $dnsResolver;

    public function __construct(?callable $dnsResolver = null)
    {
        $this->dnsResolver = $dnsResolver;
    }

    public function validate(string $url): string
    {
        return $this->validateWithResolution($url)['url'];
    }

    /**
     * Resolve an approved source once so the caller can pin its HTTP connection
     * to the inspected public address and avoid a DNS-rebinding second lookup.
     *
     * @return array{url: string, host: string, ips: list<string>}
     */
    public function validateWithResolution(string $url): array
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Recording URL is empty.');
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            throw new InvalidArgumentException('Recording URL is malformed.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            throw new InvalidArgumentException('Recording URL must use HTTPS.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Recording URL must not embed credentials.');
        }

        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            throw new InvalidArgumentException('Recording URL port is not permitted.');
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '.'));
        if ($host === '') {
            throw new InvalidArgumentException('Recording URL host is missing.');
        }

        if (! $this->isHostAllowed($host)) {
            throw new InvalidArgumentException('Recording URL host is not allowlisted.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (! $this->isPublicIp($host)) {
                throw new InvalidArgumentException('Recording URL IP address is private or reserved.');
            }

            return ['url' => $trimmed, 'host' => $host, 'ips' => [$host]];
        }

        $ips = $this->resolveHostIps($host);
        if ($ips === []) {
            throw new InvalidArgumentException('Recording URL host failed DNS resolution.');
        }

        foreach ($ips as $ip) {
            if (! $this->isPublicIp($ip)) {
                throw new InvalidArgumentException('Recording URL resolved to a non-public IP address.');
            }
        }

        return ['url' => $trimmed, 'host' => $host, 'ips' => $ips];
    }

    public function redactUrlForLog(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)) {
            return '[invalid-url]';
        }

        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? 'unknown';
        $path = $parts['path'] ?? '';

        return sprintf('%s://%s%s', $scheme, $host, $path);
    }

    private function isHostAllowed(string $host): bool
    {
        /** @var list<string> $allowedHosts */
        $allowedHosts = config('myconnect.recordings.allowed_hosts', []);

        foreach ($allowedHosts as $allowed) {
            $normalized = strtolower(trim((string) $allowed, '. '));
            if ($normalized === '') {
                continue;
            }

            if ($host === $normalized || str_ends_with($host, '.'.$normalized)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function resolveHostIps(string $host): array
    {
        if ($this->dnsResolver !== null) {
            /** @var list<string> $resolved */
            $resolved = ($this->dnsResolver)($host);

            return array_values(array_filter(array_map('strval', $resolved)));
        }

        $ips = [];

        $records = @dns_get_record($host, DNS_A + DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ip']) && is_string($record['ip'])) {
                    $ips[] = $record['ip'];
                }
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        if ($ips === []) {
            $ipv4s = @gethostbynamel($host);
            if (is_array($ipv4s)) {
                $ips = array_values(array_filter($ipv4s, 'is_string'));
            }
        }

        return array_values(array_unique($ips));
    }

    private function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // Explicitly reject CGNAT 100.64.0.0/10 and IPv4-mapped IPv6 addresses
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);
            if ($long === false) {
                return false;
            }

            $cgnatStart = ip2long('100.64.0.0');
            $cgnatEnd = ip2long('100.127.255.255');
            if ($cgnatStart !== false && $cgnatEnd !== false && $long >= $cgnatStart && $long <= $cgnatEnd) {
                return false;
            }
        }

        $lower = strtolower($ip);
        if (str_starts_with($lower, '::ffff:')) {
            $mapped = substr($lower, 7);
            if (filter_var($mapped, FILTER_VALIDATE_IP) !== false) {
                return $this->isPublicIp($mapped);
            }

            return false;
        }

        return true;
    }
}
