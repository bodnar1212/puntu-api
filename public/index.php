<?php

declare(strict_types=1);

/**
 * CORE Gateway REST API – domain and zone (DNS) endpoints.
 * Load credentials from env: CORE_MEMBER_ID, CORE_ATP, CORE_CLIENT_NAME, CORE_PRODUCTION.
 */

require_once dirname(__DIR__) . '/src/CoreGatewayClient.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$memberId = getenv('CORE_MEMBER_ID') ?: 'CORE-703';
$atp = getenv('CORE_ATP') ?: '';
$clientName = getenv('CORE_CLIENT_NAME') ?: 'puntu-api';
$production = (bool) filter_var(getenv('CORE_PRODUCTION'), FILTER_VALIDATE_BOOLEAN);
$providerChainSpec = getenv('CORE_PROVIDER_CHAIN_SPEC') ?: '';
$providerChainType = getenv('CORE_PROVIDER_CHAIN_TYPE') ?: 'billing';
$defaultNs1 = getenv('CORE_DEFAULT_NS1') ?: '';
$defaultNs2 = getenv('CORE_DEFAULT_NS2') ?: '';

function addProviderChain(array $payload, string $spec, string $type): array
{
    if (filter_var(getenv('CORE_SKIP_PROVIDER_CHAIN'), FILTER_VALIDATE_BOOLEAN)) {
        return $payload;
    }
    if ($spec !== '') {
        $payload['provider.chain.1.spec'] = $spec;
        $payload['provider.chain.1.type'] = $type;
    }
    return $payload;
}

/** CORE contact.id must be 3–16 ASCII characters (payload spec). */
function normalizeContactId(string $id): string
{
    $id = preg_replace('/[^\x20-\x7E]/', '', $id);
    $id = trim($id);
    if ($id === '' || strlen($id) > 16) {
        return 'c' . substr(bin2hex(random_bytes(5)), 0, 10);
    }
    if (strlen($id) < 3) {
        return $id . substr(bin2hex(random_bytes(2)), 0, 3 - strlen($id));
    }
    return $id;
}

/** Normalize domain check response so domain.N.name and domain.N.available exist from any CORE key variant. */
function normalizeDomainCheckResponse(array $r): array
{
    $code = $r['result.code'] ?? null;
    foreach (array_keys($r) as $k) {
        if (strtolower((string) $k) === 'result.code' && $r[$k] !== null && $r[$k] !== '') {
            $code = is_array($r[$k]) ? ($r[$k][0] ?? null) : $r[$k];
            break;
        }
    }
    $code = trim((string) $code);
    $success = $code === '10000';
    $r['result.code'] = $code;

    foreach ($r as $key => $value) {
        if (preg_match('/^domain\.(\d+)\.name$/i', $key, $m)) {
            $n = $m[1];
            $canonical = "domain.{$n}.name";
            if (!isset($r[$canonical])) {
                $r[$canonical] = is_array($value) ? ($value[0] ?? '') : $value;
            }
        }
    }
    if (isset($r['domain.name']) && empty($r['domain.1.name'])) {
        $v = $r['domain.name'];
        $r['domain.1.name'] = is_array($v) ? ($v[0] ?? '') : $v;
        $avail = $r['domain.avail'] ?? $r['domain.available'] ?? null;
        if ($avail !== null && (string) $avail !== '') {
            $r['domain.1.available'] = is_array($avail) ? ($avail[0] ?? '') : $avail;
        }
    }
    foreach ($r as $key => $value) {
        if (preg_match('/^domain\.(\d+)\.(avail|available)$/i', $key, $m) && (string) $value !== '') {
            $n = $m[1];
            $canonical = "domain.{$n}.available";
            $val = is_array($value) ? ($value[0] ?? '') : $value;
            if (!isset($r[$canonical]) || (string) $r[$canonical] === '') {
                $r[$canonical] = $val;
            }
        }
    }
    $n = 1;
    while (!empty($r["domain.{$n}.name"])) {
        $nameVal = $r["domain.{$n}.name"];
        if (is_array($nameVal)) {
            $r["domain.{$n}.name"] = $nameVal[0] ?? '';
        }
        $canonical = "domain.{$n}.available";
        if ((string) ($r[$canonical] ?? '') === '' && $success) {
            $r[$canonical] = '1';
        }
        $n++;
    }
    return $r;
}

/** Keep only non-empty string values (CORE often treats empty as "parameter missing"). */
function filterEmpty(array $payload): array
{
    $out = [];
    foreach ($payload as $k => $v) {
        if (is_string($v) && $v !== '') {
            $out[$k] = $v;
        }
    }
    return $out;
}

try {
    $client = new CoreGatewayClient($memberId, $atp, $clientName, $production);
    $client->setVerifySsl(false);
} catch (Throwable $e) {
    jsonResponse(['success' => false, 'code' => 'config', 'message' => $e->getMessage()], 500);
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '';
$path = '/' . trim(rawurldecode($path), '/');
$method = $_SERVER['REQUEST_METHOD'];

$input = [];
if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
    $raw = file_get_contents('php://input') ?: '{}';
    $input = json_decode($raw, true) ?? [];
}
if (!is_array($input)) {
    $input = [];
}

try {
    switch (true) {
        case $method === 'POST' && preg_match('#^/api/contact/create$#', $path):
            $registryId = (string) ($input['registryId'] ?? '.com');
            if ($registryId !== '' && $registryId[0] !== '.') {
                $registryId = '.' . $registryId;
            }
            $contact = $input['contact'] ?? [];
            $contactId = normalizeContactId(trim((string) ($input['contactId'] ?? $contact['id'] ?? '')));
            if (empty($contact)) {
                jsonResponse(['success' => false, 'code' => 'invalid', 'message' => 'contact object required']);
                exit;
            }
            $name = trim((string) ($contact['name'] ?? ''));
            $email = trim((string) ($contact['email'] ?? ''));
            $countrycode = strtoupper(trim((string) ($contact['countrycode'] ?? $contact['countryCode'] ?? '')));
            if ($name === '') {
                jsonResponse(['success' => false, 'code' => 'invalid', 'message' => 'contact.name is required']);
                exit;
            }
            if ($email === '') {
                jsonResponse(['success' => false, 'code' => 'invalid', 'message' => 'contact.email is required']);
                exit;
            }
            if ($countrycode === '') {
                $countrycode = 'US';
            }
            $street = trim((string) ($contact['address'] ?? $contact['street'] ?? ''));
            $city = trim((string) ($contact['city'] ?? ''));
            $postalcode = trim((string) ($contact['postalcode'] ?? $contact['postalCode'] ?? ''));
            $state = trim((string) ($contact['state'] ?? ''));
            $phone = trim((string) ($contact['phone'] ?? $contact['voice'] ?? ''));
            $organization = trim((string) ($contact['organization'] ?? ''));
            if ($street === '') {
                $street = 'N/A';
            }
            if ($city === '') {
                $city = 'N/A';
            }
            if ($postalcode === '') {
                $postalcode = 'N/A';
            }
            $payload = [
                'contact.id' => $contactId,
                'contact.name' => $name,
                'contact.organization' => $organization !== '' ? $organization : 'N/A',
                'contact.address.street.1' => $street,
                'contact.address.city' => $city,
                'contact.address.state' => $state !== '' ? $state : 'N/A',
                'contact.address.postalcode' => $postalcode,
                'contact.address.countrycode' => $countrycode,
                'contact.voice.number' => $phone !== '' ? $phone : '+1.0000000000',
                'contact.email' => $email,
            ];
            $payload = filterEmpty($payload);
            $payload['contact.id'] = $contactId;
            $payload['contact.name'] = $name;
            $payload['contact.address.street.1'] = $street;
            $payload['contact.address.city'] = $city;
            $payload['contact.address.postalcode'] = $postalcode;
            $payload['contact.address.countrycode'] = $countrycode;
            $payload['contact.email'] = $email;
            if (!isset($payload['contact.voice.number']) || $payload['contact.voice.number'] === '') {
                $payload['contact.voice.number'] = '+1.0000000000';
            }
            $payload = addProviderChain($payload, $providerChainSpec, $providerChainType);
            $r = $client->contactCreate($registryId, $payload);
            $out = coreToJson($r);
            if ($out['success']) {
                $out['contactId'] = $contactId;
            }
            jsonResponse($out);
            break;

        case $method === 'POST' && preg_match('#^/api/domain/check$#', $path):
            $domains = $input['domains'] ?? [];
            $registryId = (string) ($input['registryId'] ?? '.com');
            if (empty($domains) || !is_array($domains)) {
                jsonResponse(['success' => false, 'code' => 'invalid', 'message' => 'domains array required']);
                exit;
            }
            $r = $client->domainCheck($domains, $registryId);
            $r = normalizeDomainCheckResponse($r);
            jsonResponse(coreToJson($r));
            break;

        case $method === 'POST' && preg_match('#^/api/domain/create$#', $path):
            $domainName = strtolower(trim((string) ($input['domainName'] ?? '')));
            $registryId = (string) ($input['registryId'] ?? '.com');
            if ($registryId !== '' && $registryId[0] !== '.') {
                $registryId = '.' . $registryId;
            }
            $periodValue = (int) ($input['periodValue'] ?? 1);
            $periodUnit = (string) ($input['periodUnit'] ?? 'y');
            $contact = $input['contact'] ?? [];
            $ns1 = trim((string) ($input['ns1'] ?? ''));
            $ns2 = trim((string) ($input['ns2'] ?? ''));
            if ($ns1 === '' && $defaultNs1 !== '') {
                $ns1 = $defaultNs1;
            }
            if ($ns2 === '' && $defaultNs2 !== '') {
                $ns2 = $defaultNs2;
            }
            if ($domainName === '') {
                jsonResponse(['success' => false, 'code' => 'invalid', 'message' => 'domainName required']);
                exit;
            }
            if ($ns1 === '' && $ns2 === '') {
                jsonResponse([
                    'success' => false,
                    'code' => 'invalid',
                    'message' => 'Two nameservers are required. Enter them in the form or set CORE_DEFAULT_NS1 and CORE_DEFAULT_NS2 in the server environment.',
                ], 400);
                exit;
            }
            $periodUnit = strtolower((string) $periodUnit) === 'm' ? 'm' : 'y';
            $payload = [
                'period.unit' => $periodUnit,
                'period.value' => (string) max(1, min(99, $periodValue)),
            ];
            if (!empty($contact)) {
                $contactId = trim((string) ($contact['id'] ?? ''));
                if ($contactId === '' || strlen($contactId) < 3 || strlen($contactId) > 16) {
                    jsonResponse([
                        'success' => false,
                        'code' => 'invalid',
                        'message' => 'contact.id is required and must be 3–16 characters (use the contactId from contact create response).',
                    ], 400);
                    exit;
                }
                $payload['contact.1.id'] = $contactId;
                $payload['contact.1.type'] = 'registrant';
                $payload['contact.2.id'] = $contactId;
                $payload['contact.2.type'] = 'admin';
            }
            if ($ns1 !== '') {
                $payload['ns.1.name'] = strtolower(trim($ns1, " \t\n\r\0\x0B."));
            }
            if ($ns2 !== '') {
                $payload['ns.2.name'] = strtolower(trim($ns2, " \t\n\r\0\x0B."));
            }
            $payload = addProviderChain($payload, $providerChainSpec, $providerChainType);
            $fullPayloadForDebug = array_merge(
                ['request.type' => 'domain.create', 'registry.id' => $registryId, 'domain.name' => $domainName],
                $payload
            );
            $r = $client->domainCreate($registryId, $domainName, $payload);
            $out = coreToJson($r);
            if (($out['code'] === '20101' || $out['code'] === 20101) && filter_var(getenv('CORE_DEBUG_REQUEST'), FILTER_VALIDATE_BOOLEAN)) {
                $out['debugRequestPayload'] = $fullPayloadForDebug;
            }
            jsonResponse($out);
            break;

        case $method === 'GET' && preg_match('#^/api/domain/inquire$#', $path):
            $name = $_GET['name'] ?? '';
            $registryId = (string) ($_GET['registryId'] ?? '.com');
            if ($name === '') {
                jsonResponse(['success' => false, 'code' => 'invalid', 'message' => 'name required']);
                exit;
            }
            $r = $client->domainInquire($registryId, $name);
            jsonResponse(coreToJson($r));
            break;

        case $method === 'POST' && preg_match('#^/api/domain/renew$#', $path):
            $domainName = trim((string) ($input['domainName'] ?? ''));
            $registryId = (string) ($input['registryId'] ?? '.com');
            $periodValue = (int) ($input['periodValue'] ?? 1);
            $periodUnit = (string) ($input['periodUnit'] ?? 'y');
            if ($domainName === '') {
                jsonResponse(['success' => false, 'code' => 'invalid', 'message' => 'domainName required']);
                exit;
            }
            $r = $client->domainRenew($registryId, $domainName, $periodUnit, $periodValue);
            jsonResponse(coreToJson($r));
            break;

        case $method === 'POST' && preg_match('#^/api/domain/delete$#', $path):
            $domainName = trim((string) ($input['domainName'] ?? ''));
            $registryId = (string) ($input['registryId'] ?? '.com');
            if ($domainName === '') {
                jsonResponse(['success' => false, 'code' => 'invalid', 'message' => 'domainName required']);
                exit;
            }
            $r = $client->domainDelete($registryId, $domainName);
            jsonResponse(coreToJson($r));
            break;

        case $method === 'POST' && preg_match('#^/api/domain/modify$#', $path):
            $domainName = trim((string) ($input['domainName'] ?? ''));
            $registryId = (string) ($input['registryId'] ?? '.com');
            $ns1 = trim((string) ($input['ns1'] ?? ''));
            $ns2 = trim((string) ($input['ns2'] ?? ''));
            if ($domainName === '') {
                jsonResponse(['success' => false, 'code' => 'invalid', 'message' => 'domainName required']);
                exit;
            }
            $extra = ['update' => 'nameservers'];
            if ($ns1 !== '') {
                $extra['ns.1.name'] = $ns1;
            }
            if ($ns2 !== '') {
                $extra['ns.2.name'] = $ns2;
            }
            $r = $client->domainModify($registryId, $domainName, $extra);
            jsonResponse(coreToJson($r));
            break;

        case $method === 'POST' && preg_match('#^/api/zone/create$#', $path):
            $zoneId = trim((string) ($input['zoneId'] ?? ''));
            $domainName = trim((string) ($input['domainName'] ?? ''));
            $ns1 = trim((string) ($input['ns1'] ?? ''));
            $ns2 = trim((string) ($input['ns2'] ?? ''));
            $records = $input['records'] ?? [];
            if ($zoneId === '' || $domainName === '') {
                jsonResponse(['success' => false, 'code' => 'invalid', 'message' => 'zoneId and domainName required']);
                exit;
            }
            $extra = ['zone.id' => $zoneId, 'domain.name' => $domainName];
            if ($ns1 !== '') {
                $extra['ns.1.name'] = $ns1;
            }
            if ($ns2 !== '') {
                $extra['ns.2.name'] = $ns2;
            }
            foreach (is_array($records) ? $records : [] as $i => $rr) {
                $extra['rr.' . ($i + 1)] = is_string($rr) ? $rr : '';
            }
            $r = $client->zoneCreate($extra);
            jsonResponse(coreToJson($r));
            break;

        case $method === 'GET' && preg_match('#^/api/zone/inquire$#', $path):
            $zoneId = $_GET['zoneId'] ?? '';
            if ($zoneId === '') {
                jsonResponse(['success' => false, 'code' => 'invalid', 'message' => 'zoneId required']);
                exit;
            }
            $r = $client->zoneInquire($zoneId);
            jsonResponse(coreToJson($r));
            break;

        case $method === 'POST' && preg_match('#^/api/zone/modify$#', $path):
            $zoneId = trim((string) ($input['zoneId'] ?? ''));
            $records = $input['records'] ?? [];
            if ($zoneId === '') {
                jsonResponse(['success' => false, 'code' => 'invalid', 'message' => 'zoneId required']);
                exit;
            }
            $recordLines = [];
            foreach (is_array($records) ? $records : [] as $r) {
                if (is_string($r) && $r !== '') {
                    $recordLines[] = $r;
                } elseif (is_array($r) && isset($r['type'], $r['name'], $r['value'])) {
                    $recordLines[] = ($r['name'] ?? '@') . ' IN ' . $r['type'] . ' ' . $r['value'];
                }
            }
            $r = $client->zoneModify($zoneId, $recordLines);
            jsonResponse(coreToJson($r));
            break;

        case $method === 'POST' && preg_match('#^/api/zone/delete$#', $path):
            $zoneId = trim((string) ($input['zoneId'] ?? ''));
            if ($zoneId === '') {
                jsonResponse(['success' => false, 'code' => 'invalid', 'message' => 'zoneId required']);
                exit;
            }
            $r = $client->zoneDelete($zoneId);
            jsonResponse(coreToJson($r));
            break;

        default:
            jsonResponse(['success' => false, 'code' => 'not_found', 'message' => 'Not found'], 404);
    }
} catch (Throwable $e) {
    jsonResponse([
        'success' => false,
        'code' => 'error',
        'message' => $e->getMessage(),
    ], 500);
}

function coreToJson(array $r): array
{
    $success = CoreGatewayClient::isSuccess($r);
    $subresults = [];
    foreach ($r as $key => $val) {
        if (preg_match('/^result\.(\d+)\.(code|msg)$/', $key, $m) && is_string($val)) {
            $i = (int) $m[1];
            $subresults[$i][$m[2]] = $val;
        }
    }
    ksort($subresults);
    $out = [
        'success' => $success,
        'code' => CoreGatewayClient::getResultCode($r),
        'message' => CoreGatewayClient::getResultMessage($r),
        'data' => $r,
    ];
    if ($subresults !== []) {
        $out['subresults'] = array_values($subresults);
    }
    return $out;
}

function jsonResponse(array $body, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}
