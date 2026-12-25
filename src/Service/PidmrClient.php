<?php
declare(strict_types=1);

namespace Pidmr\Service;

/**
 * Vendor-neutral HTTP client for the EOSC PID Meta Resolver (PIDMR) API
 * (FC4E-WP5/fc4eosc-PIDMR-api) with strict timeouts, multi-host circuit breaking,
 * file/memory TTL caching, bare Handle proxy detection, and neutral direct fallback.
 */
class PidmrClient
{
    public const DEFAULT_BASE_URL = 'https://api.pidmr.argo.grnet.gr';
    public const DEFAULT_FALLBACK_URL = 'https://api.pidmr.devel.argo.grnet.gr';

    /** @var string[] */
    private array $baseUrls;
    private int $timeoutSeconds;
    private bool $enableDirectFallback;
    private int $cacheTtlSeconds;
    private ?string $cacheDir;
    /** @var callable */
    private $httpGet;
    /** @var array<string, bool> */
    private array $unhealthyHosts = [];
    /** @var array<string, array{expires: int, value: ?array}> */
    private array $memoryCache = [];

    /**
     * @param string[] $baseUrls
     * @param callable|null $httpGet Signature: fn(string $url, int $timeoutSeconds): array{status: int, body: string}
     */
    public function __construct(
        array $baseUrls = [self::DEFAULT_BASE_URL, self::DEFAULT_FALLBACK_URL],
        int $timeoutSeconds = 5,
        bool $enableDirectFallback = true,
        ?callable $httpGet = null,
        int $cacheTtlSeconds = 86400,
        ?string $cacheDir = null
    ) {
        $cleaned = [];
        foreach ($baseUrls as $url) {
            $u = rtrim(trim($url), '/');
            if ($u !== '' && !in_array($u, $cleaned, true)) {
                $cleaned[] = $u;
            }
        }
        $this->baseUrls = !empty($cleaned) ? $cleaned : [self::DEFAULT_BASE_URL];
        $this->timeoutSeconds = max(1, min(30, $timeoutSeconds));
        $this->enableDirectFallback = $enableDirectFallback;
        $this->httpGet = $httpGet ?? [self::class, 'defaultHttpGet'];
        $this->cacheTtlSeconds = max(0, $cacheTtlSeconds);
        $this->cacheDir = $cacheDir ?? ($this->cacheTtlSeconds > 0 ? rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'omeka-s-pidmr-cache' : null);
    }

    /**
     * Fast pre-filter to skip local museum accession numbers, filenames, or free text
     * (e.g. "Box 4, Folder 12", "IMG_2048.JPG") before making any network request.
     */
    public static function looksLikePidCandidate(string $raw): bool
    {
        $clean = trim($raw);
        if ($clean === '' || strlen($clean) < 5 || strlen($clean) > 512) {
            return false;
        }
        // Reject strings with internal whitespace (sentences, box/folder labels)
        if (preg_match('/\s/', $clean)) {
            return false;
        }
        // Reject plain media filenames
        if (preg_match('/^[a-z0-9._-]+\.(?:jpe?g|png|gif|webp|tiff?|pdf|mp3|mp4|wav|mov|txt|csv|xml|json)$/i', $clean)) {
            return false;
        }
        // Match known PID prefixes, URLs, slash-based PIDs (DOI/ARK/Handle), or hyphenated codes (ISBN/ISSN/ISAN/ORCID)
        if (preg_match('/^(?:https?:\/\/|doi:|ark:|hdl:|urn:|swh:|arxiv:|eidr:|isan:|ismn:|isbn:|issn:|isrc:|orcid:|ror:|gnd:|np:|10\.\d{4,9}\/|21\.T?\d+\/|\d{4,5}\/)/i', $clean)) {
            return true;
        }
        if (preg_match('/^(?:(?:[0-9A-F]{4}-){4}[0-9A-Z]|97[89]-?|\d{4}-\d{3}[\dX]|(?:\d{4}-){3}\d{3}[\dX]|0[a-z0-9]{6}\d{2}|\d{15}[1-9X]|Q\d{2,}|PPN\d+|T3D\d+|PMC\d+)/i', $clean)) {
            return true;
        }
        return false;
    }

    /**
     * Default pure-PHP HTTP GET implementation using stream context (no external Composer deps).
     *
     * @return array{status: int, body: string}
     */
    public static function defaultHttpGet(string $url, int $timeoutSeconds): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $timeoutSeconds,
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\nUser-Agent: omeka-s-pidmr/0.1.0\r\n",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            return ['status' => 0, 'body' => ''];
        }

        $status = 0;
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $headerLine) {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $headerLine, $m)) {
                    $status = (int) $m[1];
                }
            }
        }

        return ['status' => $status, 'body' => $body];
    }

    /**
     * Requests a JSON endpoint across configured PIDMR base URLs with in-process
     * circuit breaking so a failing host is not hammered repeatedly in one request.
     *
     * @return array{status: int, data: mixed}
     */
    private function requestJson(string $path, bool $tryNextOnNotFound = false): array
    {
        $lastStatus = 0;
        $lastData = null;
        foreach ($this->baseUrls as $base) {
            if (!empty($this->unhealthyHosts[$base])) {
                continue;
            }
            $res = ($this->httpGet)($base . $path, $this->timeoutSeconds);
            $status = (int) ($res['status'] ?? 0);
            $body = (string) ($res['body'] ?? '');

            if ($status >= 200 && $status < 300) {
                $decoded = json_decode($body, true);
                if ($tryNextOnNotFound && is_array($decoded) && empty($decoded)) {
                    $lastStatus = $status;
                    $lastData = $decoded;
                    continue;
                }
                return ['status' => $status, 'data' => $decoded];
            }

            if ($status >= 400 && $status < 500) {
                $lastStatus = $status;
                $lastData = json_decode($body, true);
                if ($tryNextOnNotFound && ($status === 404 || $status === 406)) {
                    continue;
                }
                return ['status' => $status, 'data' => $lastData];
            }

            // Trip in-process circuit breaker for this host on transport/TLS/5xx failure
            $this->unhealthyHosts[$base] = true;
            $lastStatus = $status;
        }

        return ['status' => $lastStatus, 'data' => $lastData];
    }

    /**
     * Identifies matching PIDMR providers for a candidate string (GET /v2/providers/identify).
     *
     * @return array{ok: bool, matches: array<int, array<string, mixed>>}
     */
    public function identifyWithStatus(string $text): array
    {
        $res = $this->requestJson('/v2/providers/identify?text=' . rawurlencode(trim($text)), true);
        if ($res['status'] >= 200 && $res['status'] < 300 && is_array($res['data'])) {
            return ['ok' => true, 'matches' => $res['data']];
        }
        return ['ok' => false, 'matches' => []];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function identify(string $text): array
    {
        return $this->identifyWithStatus($text)['matches'];
    }

    /**
     * Resolves a PID in the requested mode (landingpage, metadata, or resource).
     *
     * @return array{url: string, provider: string, fallback: bool}|null
     */
    public function resolve(string $pid, string $mode = 'landingpage'): ?array
    {
        $clean = trim($pid);
        if ($clean === '') {
            return null;
        }

        $path = '/v1/metaresolvers/resolve?pid=' . rawurlencode($clean)
            . '&pidMode=' . rawurlencode($mode)
            . '&redirect=false';

        $res = $this->requestJson($path, true);
        $status = $res['status'];

        if ($status >= 200 && $status < 300 && is_array($res['data']) && !empty($res['data']['url'])) {
            $resolvedUrl = trim((string) $res['data']['url']);
            // Guard against bare Handle Proxy root responses (e.g. http://hdl.handle.net/)
            if (!preg_match('/^https?:\/\/hdl\.handle\.net\/?$/i', $resolvedUrl)) {
                return [
                    'url' => $resolvedUrl,
                    'provider' => 'pidmr',
                    'fallback' => false,
                ];
            }
            if ($this->enableDirectFallback) {
                return DirectFallbackResolver::resolve($clean, $mode);
            }
            return null;
        }

        // Preserve explicit 4xx responses (e.g. 400 unsupported mode, 406 unsupported PID)
        if ($status >= 400 && $status < 500) {
            return null;
        }

        if ($this->enableDirectFallback) {
            return DirectFallbackResolver::resolve($clean, $mode);
        }

        return null;
    }

    private function readCache(string $key): array
    {
        $now = time();
        if (isset($this->memoryCache[$key]) && $this->memoryCache[$key]['expires'] > $now) {
            return ['hit' => true, 'value' => $this->memoryCache[$key]['value']];
        }

        if ($this->cacheTtlSeconds > 0 && $this->cacheDir !== null) {
            $file = $this->cacheDir . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
            if (is_file($file)) {
                $raw = @file_get_contents($file);
                if ($raw !== false) {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded) && isset($decoded['expires']) && (int) $decoded['expires'] > $now) {
                        $val = array_key_exists('value', $decoded) ? $decoded['value'] : null;
                        $this->memoryCache[$key] = ['expires' => (int) $decoded['expires'], 'value' => $val];
                        return ['hit' => true, 'value' => $val];
                    }
                }
            }
        }

        return ['hit' => false, 'value' => null];
    }

    private function writeCache(string $key, ?array $value): void
    {
        if ($this->cacheTtlSeconds <= 0) {
            return;
        }
        $expires = time() + $this->cacheTtlSeconds;
        $this->memoryCache[$key] = ['expires' => $expires, 'value' => $value];

        if ($this->cacheDir !== null) {
            if (!is_dir($this->cacheDir)) {
                @mkdir($this->cacheDir, 0755, true);
            }
            if (is_dir($this->cacheDir) && is_writable($this->cacheDir)) {
                $file = $this->cacheDir . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
                @file_put_contents($file, json_encode(['expires' => $expires, 'value' => $value]));
            }
        }
    }

    /**
     * Resolves landingpage, metadata, and resource URLs for a single candidate PID.
     * Uses pre-filtering and TTL caching to keep Omeka S page loads fast.
     *
     * @return array{pid: string, provider: string, status: string, fallback: bool, landingpage: ?string, metadata: ?string, resource: ?string}|null
     */
    public function resolveAllModes(string $candidate): ?array
    {
        $clean = trim($candidate);
        if (!self::looksLikePidCandidate($clean)) {
            return null;
        }

        $cacheKey = implode('|', $this->baseUrls) . '|' . $clean;
        $cached = $this->readCache($cacheKey);
        if ($cached['hit']) {
            return $cached['value'];
        }

        $provider = 'unknown';
        $status = 'UNVERIFIED';
        $supportsMetadata = true;
        $supportsResource = false;

        $idResult = $this->identifyWithStatus($clean);
        $hasValidMatch = false;
        foreach ($idResult['matches'] as $match) {
            if (($match['status'] ?? '') === 'VALID') {
                $hasValidMatch = true;
                $provider = (string) ($match['type'] ?? 'unknown');
                $status = 'VALID';
                $modes = array_map(
                    static fn ($m) => (string) ($m['mode'] ?? ''),
                    is_array($match['resolution_modes'] ?? null) ? $match['resolution_modes'] : []
                );
                if (!empty($modes)) {
                    $supportsMetadata = in_array('metadata', $modes, true);
                    $supportsResource = in_array('resource', $modes, true);
                }
                break;
            }
        }

        // If PIDMR API answered cleanly with 0 VALID providers, still try direct canonical fallback if enabled
        if ($idResult['ok'] && !$hasValidMatch) {
            if ($this->enableDirectFallback) {
                $directLp = DirectFallbackResolver::resolve($clean, 'landingpage');
                if ($directLp !== null) {
                    $directMd = DirectFallbackResolver::resolve($clean, 'metadata');
                    $directRs = DirectFallbackResolver::resolve($clean, 'resource');
                    $bundle = [
                        'pid' => $clean,
                        'provider' => (string) ($directLp['provider'] ?? 'unknown'),
                        'status' => 'FALLBACK',
                        'fallback' => true,
                        'landingpage' => $directLp['url'],
                        'metadata' => $directMd['url'] ?? null,
                        'resource' => $directRs['url'] ?? null,
                    ];
                    $this->writeCache($cacheKey, $bundle);
                    return $bundle;
                }
            }
            $this->writeCache($cacheKey, null);
            return null;
        }

        $lp = $this->resolve($clean, 'landingpage');
        if ($lp === null) {
            $this->writeCache($cacheKey, null);
            return null;
        }

        if ($provider === 'unknown' && !empty($lp['provider'])) {
            $provider = $lp['provider'];
        }
        if ($status === 'UNVERIFIED' && $lp['fallback'] === true) {
            $status = 'FALLBACK';
        }

        $md = $supportsMetadata ? $this->resolve($clean, 'metadata') : null;
        $rs = $supportsResource ? $this->resolve($clean, 'resource') : null;

        $bundle = [
            'pid' => $clean,
            'provider' => $provider,
            'status' => $status,
            'fallback' => (bool) $lp['fallback'],
            'landingpage' => $lp['url'],
            'metadata' => $md['url'] ?? null,
            'resource' => $rs['url'] ?? null,
        ];

        $this->writeCache($cacheKey, $bundle);
        return $bundle;
    }
}
