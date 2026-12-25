<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Service/DirectFallbackResolver.php';
require_once dirname(__DIR__) . '/src/Service/PidmrClient.php';

use Pidmr\Service\DirectFallbackResolver;
use Pidmr\Service\PidmrClient;

$passed = 0;
$failed = 0;

function assertSameValue($expected, $actual, string $label): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label} (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")\n";
    }
}

// 1. ISBN-10 and ISBN-13 check digits
assertSameValue(true, DirectFallbackResolver::isValidIsbn('0-306-40615-2'), 'valid ISBN-10');
assertSameValue(true, DirectFallbackResolver::isValidIsbn('978-3-14-028030-3'), 'valid ISBN-13');
assertSameValue(false, DirectFallbackResolver::isValidIsbn('978-3-14-028030-9'), 'invalid ISBN-13 rejected');

// 2. Direct fallback resolution
assertSameValue(
    'https://n2t.net/ark:/67531/metapth346554?',
    DirectFallbackResolver::resolve('ark:/67531/metapth346554', 'metadata')['url'] ?? null,
    'ARK metadata fallback'
);
assertSameValue(
    'https://web.isan.org/public/en/isan/0000-0003-F322-0000-E-0000-0000-W',
    DirectFallbackResolver::resolve('0000-0003-F322-0000-E-0000-0000-W', 'landingpage')['url'] ?? null,
    'ISAN landingpage fallback'
);
assertSameValue(
    'https://archive.softwareheritage.org/api/1/resolve/swh:1:dir:a287b76446a4d6cd0c31392ba72979952c7c29dd',
    DirectFallbackResolver::resolve('swh:1:dir:a287b76446a4d6cd0c31392ba72979952c7c29dd', 'metadata')['url'] ?? null,
    'SWHID metadata fallback'
);
assertSameValue(
    'https://doi.org/10.5240/1234-5678-90AB-CDEF-1234-G',
    DirectFallbackResolver::resolve('eidr:10.5240/1234-5678-90AB-CDEF-1234-G', 'landingpage')['url'] ?? null,
    'EIDR landingpage fallback strips eidr: prefix'
);

// 3. URL encoding (& -> %26) and successful PIDMR API response
$seenUrl = '';
$clientOk = new PidmrClient(
    ['https://pidmr.example'],
    5,
    true,
    static function (string $url) use (&$seenUrl): array {
        $seenUrl = $url;
        return ['status' => 200, 'body' => json_encode(['url' => 'https://doi.org/10.1000/a&b'])];
    }
);
$resOk = $clientOk->resolve('10.1000/a&b', 'metadata');
assertSameValue(true, str_contains($seenUrl, 'pid=10.1000%2Fa%26b'), 'URL-encodes ampersand in PID');
assertSameValue('https://doi.org/10.1000/a&b', $resOk['url'] ?? null, 'returns API resolved URL');
assertSameValue(false, $resOk['fallback'] ?? null, 'marks API hit as non-fallback');

// 4. Bare Handle Proxy root triggers direct fallback
$clientBareHandle = new PidmrClient(
    ['https://pidmr.example'],
    5,
    true,
    static fn (): array => ['status' => 200, 'body' => json_encode(['url' => 'http://hdl.handle.net/'])]
);
$resIsan = $clientBareHandle->resolve('0000-0003-F322-0000-E-0000-0000-W', 'landingpage');
assertSameValue(true, $resIsan['fallback'] ?? null, 'bare Handle root triggers direct fallback');
assertSameValue(
    'https://web.isan.org/public/en/isan/0000-0003-F322-0000-E-0000-0000-W',
    $resIsan['url'] ?? null,
    'bare Handle root resolves ISAN canonically'
);

// 5. Explicit 406 on primary tries configured custom resolver before returning null
$client406 = new PidmrClient(
    ['https://pidmr.example'],
    5,
    true,
    static fn (): array => ['status' => 406, 'body' => json_encode(['message' => 'Not supported'])]
);
assertSameValue(null, $client406->resolve('10.5281/zenodo.11192206', 'metadata'), 'preserves explicit 406 when single host rejects');

$customHits = 0;
$clientCustomFailover = new PidmrClient(
    ['https://pidmr-primary.example', 'https://custom-resolver.example'],
    5,
    true,
    static function (string $url) use (&$customHits): array {
        if (str_starts_with($url, 'https://pidmr-primary.example')) {
            return ['status' => 406, 'body' => json_encode(['message' => 'Not supported'])];
        }
        $customHits++;
        return ['status' => 200, 'body' => json_encode(['url' => 'https://obraa.org/dx/ark:35919/p1demo'])];
    }
);
$resCustom = $clientCustomFailover->resolve('ark:35919/p1demo', 'landingpage');
assertSameValue('https://obraa.org/dx/ark:35919/p1demo', $resCustom['url'] ?? null, 'fails over to custom resolver when primary returns 406');
assertSameValue(1, $customHits, 'custom resolver called after primary 406');

// 6. Network / TLS error falls back cleanly across hosts and then direct resolver
$hostsHit = [];
$clientFail = new PidmrClient(
    ['https://primary-tls-err.example', 'https://secondary-down.example'],
    5,
    true,
    static function (string $url) use (&$hostsHit): array {
        $hostsHit[] = (string) parse_url($url, PHP_URL_HOST);
        return ['status' => 0, 'body' => ''];
    }
);
$resFail = $clientFail->resolve('10.5281/zenodo.11192206', 'metadata');
assertSameValue(['primary-tls-err.example', 'secondary-down.example'], $hostsHit, 'tries primary then fallback host');
assertSameValue('https://zenodo.org/api/records/11192206', $resFail['url'] ?? null, 'falls back to Zenodo API on network failure');

// 7. Museum accession pre-filter skips non-PID strings with zero HTTP calls
$httpCalls = 0;
$clientFilter = new PidmrClient(
    ['https://pidmr.example'],
    5,
    true,
    static function () use (&$httpCalls): array {
        $httpCalls++;
        return ['status' => 200, 'body' => '[]'];
    },
    0
);
assertSameValue(true, PidmrClient::looksLikePidCandidate('eidr:10.5240/1234-5678-90AB-CDEF-1234-G'), 'accepts eidr: prefix');
assertSameValue(null, $clientFilter->resolveAllModes('Box 4, Folder 12'), 'skips free-text box/folder label');
assertSameValue(null, $clientFilter->resolveAllModes('IMG_2048.JPG'), 'skips plain image filename');
assertSameValue(0, $httpCalls, 'makes zero HTTP calls for non-PID museum strings');

// 8. Host circuit breaker skips broken primary host on subsequent calls + TTL cache avoids duplicate calls
$primaryHits = 0;
$fallbackHits = 0;
$tmpCache = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'omeka-s-pidmr-test-' . uniqid('', true);
$clientCb = new PidmrClient(
    ['https://broken-primary.example', 'https://healthy-fallback.example'],
    5,
    true,
    static function (string $url) use (&$primaryHits, &$fallbackHits): array {
        if (str_starts_with($url, 'https://broken-primary.example')) {
            $primaryHits++;
            return ['status' => 0, 'body' => ''];
        }
        $fallbackHits++;
        if (str_contains($url, '/v2/providers/identify')) {
            return ['status' => 200, 'body' => json_encode([[
                'status' => 'VALID',
                'type' => 'zenodo',
                'resolution_modes' => [
                    ['mode' => 'landingpage'],
                    ['mode' => 'metadata'],
                ],
            ]])];
        }
        if (str_contains($url, 'pidMode=metadata')) {
            return ['status' => 200, 'body' => json_encode(['url' => 'https://zenodo.org/api/records/11192206'])];
        }
        return ['status' => 200, 'body' => json_encode(['url' => 'https://zenodo.org/records/11192206'])];
    },
    3600,
    $tmpCache
);
$first = $clientCb->resolveAllModes('10.5281/zenodo.11192206');
$second = $clientCb->resolveAllModes('10.5281/zenodo.11192206');
assertSameValue('https://zenodo.org/records/11192206', $first['landingpage'] ?? null, 'resolves via healthy fallback');
assertSameValue($first, $second, 'returns identical cached result on second call');
assertSameValue(1, $primaryHits, 'circuit breaker hits broken primary host only once');
assertSameValue(3, $fallbackHits, 'second call served from TTL cache with zero extra fallback calls');

// Clean up temp test cache directory
if (is_dir($tmpCache)) {
    foreach (glob($tmpCache . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmpCache);
}

echo "\nTotal: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
