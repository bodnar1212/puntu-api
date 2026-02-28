<?php

/**
 * Extended CORE Gateway (CPP) sample – uses CoreGatewayClient
 * with the same credentials/URLs as the working sample.
 *
 * Run: php src/sample_extended.php
 */

require_once __DIR__ . '/CoreGatewayClient.php';

// Same credentials as sample.php (eval, CORE-703)
$client = new CoreGatewayClient(
    'CORE-703',
    '728917',      // ATP – set at https://cpng-eval.corenic.net/#/client/edit/703
    'Client-703-01',
    false          // false = eval, true = production
);

$client->setVerbose(1);
$client->setVerifySsl(false); // match original sample for eval

echo "=== 1. domain.check (single domain) ===\n";
$domainToCheck = 'test-' . uniqid() . '.com';
$r1 = $client->domainCheck([$domainToCheck], '.com');
printResponse($r1);
echo "\n";

echo "=== 2. domain.check (multiple domains) ===\n";
$r2 = $client->domainCheck(
    ['example.com', 'test-availability-12345.com', 'google.com'],
    '.com'
);
printResponse($r2);
printDomainCheckResults($r2);
echo "\n";

echo "=== 3. Raw payload (domain.check) – same as original sample style ===\n";
$rawPayload = "request.type: domain.check\nregistry.id: .com\ndomain.1.name: " . $domainToCheck;
$r3 = $client->send($rawPayload);
printResponse($r3);
echo "\n";

echo "=== 4. tld.inquire (.com) ===\n";
// Note: tld.inquire may require registry.id in backend form (e.g. centralnic for .com); 20101 = payload violation
$r4 = $client->tldInquire('.com');
if (CoreGatewayClient::isSuccess($r4)) {
    echo "Success. Keys in response: " . implode(', ', array_slice(array_keys($r4), 0, 15)) . "...\n";
    if (isset($r4['tld.name'])) {
        echo "tld.name: " . $r4['tld.name'] . "\n";
    }
} else {
    printResponse($r4);
}
echo "\n";

echo "=== 5. core.member.inquire ===\n";
$r5 = $client->memberInquire();
if (CoreGatewayClient::isSuccess($r5)) {
    echo "Member inquire OK.\n";
    foreach (['core.member.id', 'result.msg'] as $k) {
        if (isset($r5[$k])) {
            echo "  $k: " . $r5[$k] . "\n";
        }
    }
} else {
    printResponse($r5);
}
echo "\n";

echo "=== 6. domain.inquire (for a known or checked domain) ===\n";
$r6 = $client->domainInquire('.com', 'example.com');
if (CoreGatewayClient::isSuccess($r6)) {
    echo "Domain inquire OK. Sample fields:\n";
    foreach (['domain.name', 'domain.id', 'domain.expiration.date', 'domain.status'] as $k) {
        if (isset($r6[$k])) {
            $v = is_array($r6[$k]) ? implode(', ', $r6[$k]) : $r6[$k];
            echo "  $k: $v\n";
        }
    }
} else {
    echo "domain.inquire result (may be not-found or restricted):\n";
    printResponse($r6);
}

echo "\nDone.\n";

// --- Helpers ---

function printResponse(array $r): void
{
    $code = CoreGatewayClient::getResultCode($r);
    $msg = CoreGatewayClient::getResultMessage($r);
    echo "result.code: " . ($code ?? 'n/a') . "\n";
    echo "result.msg: " . ($msg ?? 'n/a') . "\n";
    if (isset($r['response.type'])) {
        echo "response.type: " . $r['response.type'] . "\n";
    }
}

function printDomainCheckResults(array $r): void
{
    $i = 1;
    while (isset($r["domain.{$i}.name"])) {
        $name = $r["domain.{$i}.name"];
        $avail = $r["domain.{$i}.avail"] ?? $r["domain.{$i}.available"] ?? '?';
        $reason = $r["domain.{$i}.reason"] ?? '';
        echo "  domain.{$i}.name: $name => avail: $avail" . ($reason ? " ($reason)" : "") . "\n";
        $i++;
    }
}
