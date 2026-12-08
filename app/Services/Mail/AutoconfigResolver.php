<?php

namespace App\Services\Mail;

use Illuminate\Support\Facades\Http;
use Throwable;

class AutoconfigResolver
{
    private const USER_AGENT = 'Roundcube Desktop/0.1 (+https://github.com/drlight17/roundcube-desktop)';

    /**
     * @return array{found: bool, source: string|null, display_name: string|null, imap: array|null, smtp: array|null}
     */
    public function resolve(string $email): array
    {
        $email = strtolower(trim($email));

        if (!str_contains($email, '@')) {
            return $this->empty();
        }

        [$local, $domain] = explode('@', $email, 2);
        $domain = $this->normalizeDomain($domain);

        if ($domain === null || $local === '') {
            return $this->empty();
        }

        foreach ($this->xmlCandidates($domain, $email) as $source => $url) {
            $parsed = $this->parseXmlUrl($url, $email, $local, $domain, $source);

            if ($parsed !== null) {
                return $parsed;
            }
        }

        $srv = $this->fromSrv($domain, $email);

        if ($srv !== null) {
            return $srv;
        }

        return $this->guess($domain, $email, $local);
    }

    private function empty(): array
    {
        return [
            'found' => false,
            'source' => null,
            'display_name' => null,
            'imap' => null,
            'smtp' => null,
        ];
    }

    private function normalizeDomain(string $domain): ?string
    {
        $domain = trim(strtolower($domain));

        if ($domain === '' || filter_var($domain, FILTER_VALIDATE_IP)) {
            return null;
        }

        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

            if (is_string($ascii) && $ascii !== '') {
                $domain = strtolower($ascii);
            }
        }

        if (!preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $domain)) {
            return null;
        }

        return $domain;
    }

    /**
     * @return array<string, string>
     */
    private function xmlCandidates(string $domain, string $email): array
    {
        $query = '?emailaddress=' . rawurlencode($email);

        return [
            'ispdb' => 'https://autoconfig.thunderbird.net/v1.1/' . $domain,
            'domain' => 'https://autoconfig.' . $domain . '/mail/config-v1.1.xml' . $query,
            'well-known' => 'https://' . $domain . '/.well-known/autoconfig/mail/config-v1.1.xml' . $query,
            'domain-http' => 'http://autoconfig.' . $domain . '/mail/config-v1.1.xml' . $query,
            'well-known-http' => 'http://' . $domain . '/.well-known/autoconfig/mail/config-v1.1.xml' . $query,
        ];
    }

    private function parseXmlUrl(string $url, string $email, string $local, string $domain, string $source): ?array
    {
        try {
            $response = Http::withHeaders(['User-Agent' => self::USER_AGENT])
                ->accept('application/xml, text/xml, */*')
                ->connectTimeout(3)
                ->timeout(6)
                ->get($url);
        } catch (Throwable) {
            return null;
        }

        if (!$response->successful() || !str_contains($response->body(), '<clientConfig')) {
            return null;
        }

        $xml = @simplexml_load_string($response->body(), 'SimpleXMLElement', LIBXML_NONET);

        if ($xml === false || !isset($xml->emailProvider)) {
            return null;
        }

        $provider = $xml->emailProvider;
        $imap = $this->pickServer($provider->incomingServer, 'imap', $email, $local, $domain);

        if ($imap === null) {
            return null;
        }

        $smtp = $this->pickServer($provider->outgoingServer, 'smtp', $email, $local, $domain);
        $displayName = trim((string) ($provider->displayName ?? ''));

        return [
            'found' => true,
            'source' => $source,
            'display_name' => $displayName !== '' ? $displayName : null,
            'imap' => $imap,
            'smtp' => $smtp,
        ];
    }

    private function pickServer(mixed $servers, string $type, string $email, string $local, string $domain): ?array
    {
        $candidates = [];

        foreach ($servers as $server) {
            if ((string) $server['type'] !== $type) {
                continue;
            }

            $host = trim((string) $server->hostname);

            if ($host === '') {
                continue;
            }

            $candidates[] = [
                'host' => $host,
                'port' => (int) ($server->port ?: ($type === 'imap' ? 993 : 465)),
                'encryption' => $this->encryption((string) ($server->socketType ?? 'SSL')),
                'username' => $this->substitute((string) ($server->username ?? '%EMAILADDRESS%'), $email, $local, $domain),
                'verify_tls' => true,
            ];
        }

        return $candidates[0] ?? null;
    }

    private function encryption(string $socketType): string
    {
        return match (strtoupper(trim($socketType))) {
            'STARTTLS' => 'starttls',
            'PLAIN', 'NONE' => 'none',
            default => 'ssl',
        };
    }

    private function substitute(string $value, string $email, string $local, string $domain): string
    {
        return strtr($value, [
            '%EMAILADDRESS%' => $email,
            '%EMAILLOCALPART%' => $local,
            '%EMAILDOMAIN%' => $domain,
        ]);
    }

    private function fromSrv(string $domain, string $email): ?array
    {
        $imap = $this->srvLookup([
            ['_imaps._tcp.' . $domain, 'ssl', 993],
            ['_imap._tcp.' . $domain, 'starttls', 143],
        ]);

        $smtp = $this->srvLookup([
            ['_submissions._tcp.' . $domain, 'ssl', 465],
            ['_submission._tcp.' . $domain, 'starttls', 587],
        ]);

        if ($imap === null && $smtp === null) {
            return null;
        }

        return [
            'found' => true,
            'source' => 'srv',
            'display_name' => null,
            'imap' => $imap,
            'smtp' => $smtp,
        ];
    }

    /**
     * @param  array<int, array{0:string,1:string,2:int}>  $records
     */
    private function srvLookup(array $records): ?array
    {
        if (!function_exists('dns_get_record')) {
            return null;
        }

        foreach ($records as [$name, $encryption, $defaultPort]) {
            $answers = @dns_get_record($name, DNS_SRV);

            if (!is_array($answers) || $answers === []) {
                continue;
            }

            usort($answers, fn ($a, $b) => ($a['pri'] ?? 0) <=> ($b['pri'] ?? 0));
            $answer = $answers[0];
            $target = rtrim((string) ($answer['target'] ?? ''), '.');
            $port = (int) ($answer['port'] ?? $defaultPort);

            if ($target === '') {
                continue;
            }

            return [
                'host' => $target,
                'port' => $port > 0 ? $port : $defaultPort,
                'encryption' => $encryption,
                'username' => $email,
                'verify_tls' => true,
            ];
        }

        return null;
    }

    private function guess(string $domain, string $email, string $local): array
    {
        return [
            'found' => true,
            'source' => 'guess',
            'display_name' => null,
            'imap' => [
                'host' => 'imap.' . $domain,
                'port' => 993,
                'encryption' => 'ssl',
                'username' => $email,
                'verify_tls' => true,
            ],
            'smtp' => [
                'host' => 'smtp.' . $domain,
                'port' => 465,
                'encryption' => 'ssl',
                'username' => $email,
                'verify_tls' => true,
            ],
        ];
    }
}
