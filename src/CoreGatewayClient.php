<?php

declare(strict_types=1);

/**
 * CORE Gateway (CPP) API Client – Payload Specification 2.0
 *
 * Connects via HTTP POST to the CORE Gateway (coregw/request).
 * Payload: key-value lines (key: value), UTF-8.
 *
 * @see CORE Gateway Payload Specification (Version 2.0)
 */
class CoreGatewayClient
{
    private const PAYLOAD_VERSION = '2.0';
    private const MEMBER_ID_PATTERN = '/^CORE-\d{2,25}$/i';

    /** CORE member ID (e.g. CORE-703) */
    private string $memberId;

    /** ATP (Authentication Token / Password) */
    private string $atp;

    /** Client name for transaction.id prefix */
    private string $clientName;

    private bool $production;
    private string $url;
    private int $timeout;
    private int $verbose;
    private bool $verifySsl;

    /** Eval: cpp-eval.corenic.net, Production: cpp.corenic.net */
    private const URL_EVAL = 'https://cpp-eval.corenic.net/coregw/request';
    private const URL_PROD = 'https://cpp.corenic.net/coregw/request';

    public function __construct(
        string $memberId,
        string $atp,
        string $clientName = '',
        bool $production = false
    ) {
        if (!preg_match(self::MEMBER_ID_PATTERN, $memberId)) {
            throw new InvalidArgumentException('Invalid CORE Member ID; expected pattern CORE-<2-25 digits>');
        }
        $this->memberId = $memberId;
        $this->atp = $atp;
        $this->clientName = $clientName ?: 'client';
        $this->production = $production;
        $this->url = $production ? self::URL_PROD : self::URL_EVAL;
        $this->timeout = 120;
        $this->verbose = 0;
        $this->verifySsl = true;
    }

    /** Set to false to match legacy sample behavior (CURLOPT_SSL_VERIFYPEER = false). */
    public function setVerifySsl(bool $verify): self
    {
        $this->verifySsl = $verify;
        return $this;
    }

    public function setUrl(string $url): self
    {
        $this->url = $url;
        return $this;
    }

    public function setTimeout(int $seconds): self
    {
        $this->timeout = $seconds;
        return $this;
    }

    public function setVerbose(int $level): self
    {
        $this->verbose = $level;
        return $this;
    }

    /**
     * Build payload string from key-value array or raw string.
     * Ensures core.member.id, payload.version, and transaction.id are set.
     */
    public function buildPayload(array|string $payload): string
    {
        $lines = is_array($payload)
            ? self::payloadArrayToLines($payload)
            : self::trimLines((string) $payload);

        $keys = self::parsePayloadKeys($lines);

        if (!isset($keys['core.member.id'])) {
            $lines .= "\r\ncore.member.id: " . $this->memberId;
        }
        if (!isset($keys['payload.version'])) {
            $lines .= "\r\npayload.version: " . self::PAYLOAD_VERSION;
        }
        if (!isset($keys['transaction.id'])) {
            $lines .= "\r\ntransaction.id: " . $this->clientName . '-' . $this->memberId . '-' . uniqid('', true);
        }
        if (!isset($keys['machine.user.id'])) {
            $lines .= "\r\nmachine.user.id: " . $this->clientName;
        }

        return self::trimLines($lines);
    }

    /**
     * Send a request and return raw response body (key-value text).
     */
    public function sendRaw(array|string $payload): string
    {
        $body = $this->buildPayload($payload);

        if ($this->verbose > 1) {
            echo "--- Request payload ---\n" . $body . "\n--- End payload ---\n";
        }

        $params = 'action=execute'
            . '&id=' . rawurlencode($this->memberId)
            . '&atp=' . rawurlencode($this->atp)
            . '&_charset_=utf-8'
            . '&request=' . rawurlencode($body);

        $ch = curl_init($this->url);
        $headers = [
            'Accept: text/plain;charset=utf-8',
            'Connection: close',
        ];
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $params,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_USERAGENT => 'Mozilla/4.0 (compatible; CORE-CPP-Client/1.0)',
            CURLOPT_VERBOSE => $this->verbose > 0,
        ]);

        $result = curl_exec($ch);
        $errNo = curl_errno($ch);
        curl_close($ch);

        if ($errNo !== 0) {
            throw new RuntimeException('CORE Gateway request failed: ' . curl_strerror($errNo), $errNo);
        }

        return (string) $result;
    }

    /**
     * Send request and return parsed response as associative array.
     * Multi-value keys (e.g. domain.1.name, domain.2.name) are collected as arrays under the base key.
     *
     * @return array<string, mixed>  e.g. ['result.code' => '10000', 'result.msg' => '...', 'domain.1' => ['name' => '...', 'avail' => '1']]
     */
    public function send(array|string $payload): array
    {
        $raw = $this->sendRaw($payload);
        return self::parseResponse($raw);
    }

    /**
     * Parse key-value response text into array. Preserves repeated keys as arrays.
     */
    public static function parseResponse(string $raw): array
    {
        $out = [];
        $lines = preg_split('/\r\n|\r|\n/', trim($raw), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($lines as $line) {
            if (strpos($line, ':') === false) {
                continue;
            }
            $firstColon = strpos($line, ':');
            $key = trim(substr($line, 0, $firstColon));
            $value = trim(substr($line, $firstColon + 1));
            if (!isset($out[$key])) {
                $out[$key] = $value;
            } else {
                if (!is_array($out[$key])) {
                    $out[$key] = [$out[$key]];
                }
                $out[$key][] = $value;
            }
        }
        return $out;
    }

    /**
     * Check if parsed response indicates success (result.code 10000).
     */
    public static function isSuccess(array $response): bool
    {
        $code = $response['result.code'] ?? $response['result']['code'] ?? null;
        return (string) $code === '10000';
    }

    /**
     * Get result code from parsed response.
     */
    public static function getResultCode(array $response): ?string
    {
        return isset($response['result.code']) ? (string) $response['result.code'] : null;
    }

    /**
     * Get result message from parsed response.
     */
    public static function getResultMessage(array $response): ?string
    {
        return isset($response['result.msg']) ? (string) $response['result.msg'] : null;
    }

    // ---------- Domain commands ----------

    /**
     * domain.check – Check availability of one or more domains.
     *
     * @param string[] $domainNames  List of domain names (e.g. ['example.com', 'test.com'])
     * @param array<string, string> $extra  Optional keys (e.g. registry.id, period.value, period.unit)
     */
    public function domainCheck(array $domainNames, string $registryId, array $extra = []): array
    {
        $payload = [
            'request.type' => 'domain.check',
            'registry.id' => $registryId,
        ];
        foreach ($domainNames as $i => $name) {
            $n = $i + 1;
            $payload["domain.{$n}.name"] = $name;
        }
        return $this->send(array_merge($payload, $extra));
    }

    /**
     * domain.inquire – Get domain details (requires registry.id and domain.name or domain.id).
     */
    public function domainInquire(string $registryId, ?string $domainName = null, ?string $domainId = null, array $extra = []): array
    {
        $payload = [
            'request.type' => 'domain.inquire',
            'registry.id' => $registryId,
        ];
        if ($domainName !== null && $domainName !== '') {
            $payload['domain.name'] = $domainName;
        }
        if ($domainId !== null && $domainId !== '') {
            $payload['domain.id'] = $domainId;
        }
        return $this->send(array_merge($payload, $extra));
    }

    /**
     * domain.renew – Renew a domain.
     */
    public function domainRenew(string $registryId, string $domainName, string $periodUnit = 'y', int $periodValue = 1, array $extra = []): array
    {
        $payload = [
            'request.type' => 'domain.renew',
            'registry.id' => $registryId,
            'domain.name' => $domainName,
            'period.unit' => $periodUnit,
            'period.value' => (string) $periodValue,
        ];
        return $this->send(array_merge($payload, $extra));
    }

    /**
     * domain.delete – Delete (cancel) a domain.
     */
    public function domainDelete(string $registryId, string $domainName, array $extra = []): array
    {
        $payload = [
            'request.type' => 'domain.delete',
            'registry.id' => $registryId,
            'domain.name' => $domainName,
        ];
        return $this->send(array_merge($payload, $extra));
    }

    /**
     * domain.create – Register a new domain.
     * Pass full payload keys via $extra or use minimal args; caller must ensure contacts/hosts exist if required.
     *
     * @param array<string, string> $extra  Additional keys (e.g. contact.1.id, contact.1.type, ns.1.name, period.unit, period.value)
     */
    public function domainCreate(string $registryId, string $domainName, array $extra = []): array
    {
        $payload = [
            'request.type' => 'domain.create',
            'registry.id' => $registryId,
            'domain.name' => $domainName,
        ];
        return $this->send(array_merge($payload, $extra));
    }

    /**
     * domain.modify – Update domain (e.g. nameservers).
     *
     * @param array<string, string> $extra  e.g. update: nameservers, ns.1.name, ns.2.name, domain.id
     */
    public function domainModify(string $registryId, string $domainName, array $extra = []): array
    {
        $payload = [
            'request.type' => 'domain.modify',
            'registry.id' => $registryId,
            'domain.name' => $domainName,
        ];
        return $this->send(array_merge($payload, $extra));
    }

    // ---------- Contact commands ----------

    /**
     * contact.create – Create a contact (registrant/admin/tech).
     *
     * @param array<string, string> $extra  contact.id, contact.name, contact.organization, contact.address.*, contact.voice.number, contact.email, etc.
     */
    public function contactCreate(string $registryId, array $extra): array
    {
        $payload = [
            'request.type' => 'contact.create',
            'registry.id' => $registryId,
        ];
        return $this->send(array_merge($payload, $extra));
    }

    /**
     * contact.inquire – Get contact details.
     */
    public function contactInquire(string $registryId, string $contactId, array $extra = []): array
    {
        $payload = [
            'request.type' => 'contact.inquire',
            'registry.id' => $registryId,
            'contact.id' => $contactId,
        ];
        return $this->send(array_merge($payload, $extra));
    }

    // ---------- Host commands ----------

    /**
     * host.inquire – Get host (nameserver) details.
     */
    public function hostInquire(string $registryId, string $hostName, array $extra = []): array
    {
        $payload = [
            'request.type' => 'host.inquire',
            'registry.id' => $registryId,
            'host.name' => $hostName,
        ];
        return $this->send(array_merge($payload, $extra));
    }

    /**
     * host.create – Create a host (nameserver) object.
     *
     * @param array<string, string> $extra  host.name, host.addr.1.value, host.addr.1.type (ipv4/ipv6), etc.
     */
    public function hostCreate(string $registryId, array $extra): array
    {
        $payload = [
            'request.type' => 'host.create',
            'registry.id' => $registryId,
        ];
        return $this->send(array_merge($payload, $extra));
    }

    // ---------- Zone (DNS) commands ----------

    /**
     * zone.create – Create a DNS zone (optional initial records).
     *
     * @param array<string, string> $extra  zone.id, domain.name, ns.1.name, ns.2.name, optional rr.1, rr.2 (e.g. "www IN A 1.2.3.4")
     */
    public function zoneCreate(array $extra): array
    {
        $payload = ['request.type' => 'zone.create'];
        return $this->send(array_merge($payload, $extra));
    }

    /**
     * zone.inquire – Get zone details and DNS records.
     */
    public function zoneInquire(string $zoneId, array $extra = []): array
    {
        $payload = [
            'request.type' => 'zone.inquire',
            'zone.id' => $zoneId,
        ];
        return $this->send(array_merge($payload, $extra));
    }

    /**
     * zone.modify – Update zone (e.g. DNS records).
     *
     * @param array<int, string> $records  Record lines in CORE format (e.g. "www IN A 1.2.3.4", " @ IN MX 10 mail.example.com")
     * @param array<string, string> $extra  zone.id and any other zone.modify keys
     */
    public function zoneModify(string $zoneId, array $records = [], array $extra = []): array
    {
        $payload = [
            'request.type' => 'zone.modify',
            'zone.id' => $zoneId,
        ];
        foreach ($records as $i => $rr) {
            $payload['rr.' . ($i + 1)] = $rr;
        }
        return $this->send(array_merge($payload, $extra));
    }

    /**
     * zone.delete – Delete a zone.
     */
    public function zoneDelete(string $zoneId, array $extra = []): array
    {
        $payload = [
            'request.type' => 'zone.delete',
            'zone.id' => $zoneId,
        ];
        return $this->send(array_merge($payload, $extra));
    }

    // ---------- TLD / member ----------

    /**
     * tld.inquire – Top-level domain information.
     */
    public function tldInquire(string $registryId, array $extra = []): array
    {
        $payload = [
            'request.type' => 'tld.inquire',
            'registry.id' => $registryId,
        ];
        return $this->send(array_merge($payload, $extra));
    }

    /**
     * core.member.inquire – Inquire member info.
     */
    public function memberInquire(array $extra = []): array
    {
        $payload = ['request.type' => 'core.member.inquire'];
        return $this->send(array_merge($payload, $extra));
    }

    // ---------- Helpers ----------

    /**
     * Sanitize a payload value per CORE spec: no CR/LF (would break key: value lines),
     * no control chars, no trailing/leading whitespace (20103 Illegal whitespace).
     */
    private static function sanitizePayloadValue(string $v): string
    {
        $v = str_replace(["\r\n", "\r", "\n"], ' ', $v);
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $v) ?? $v;
        return trim($v);
    }

    private static function payloadArrayToLines(array $payload): string
    {
        $lines = [];
        foreach ($payload as $k => $v) {
            if (is_array($v)) {
                foreach ($v as $vv) {
                    $sanitized = self::sanitizePayloadValue((string) $vv);
                    if ($sanitized !== '') {
                        $lines[] = $k . ': ' . $sanitized;
                    }
                }
            } else {
                $sanitized = self::sanitizePayloadValue((string) $v);
                if ($sanitized !== '') {
                    $lines[] = $k . ': ' . $sanitized;
                }
            }
        }
        return implode("\r\n", $lines);
    }

    private static function trimLines(string $s): string
    {
        return trim(preg_replace('/^\s+|\s+$/m', '', $s) ?? $s);
    }

    private static function parsePayloadKeys(string $lines): array
    {
        $keys = [];
        foreach (preg_split('/\r\n|\r|\n/', $lines, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            if (preg_match('/^([^:]+):/', $line, $m)) {
                $keys[trim($m[1])] = true;
            }
        }
        return $keys;
    }
}
