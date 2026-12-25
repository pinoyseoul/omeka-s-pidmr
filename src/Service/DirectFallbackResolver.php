<?php
declare(strict_types=1);

namespace Pidmr\Service;

/**
 * Neutral direct-resolver fallback for standard persistent identifier systems
 * when the EOSC PIDMR API is unreachable, times out, fails TLS verification,
 * or returns a bare Handle root URL.
 */
class DirectFallbackResolver
{
    /**
     * Validates ISBN-10 (mod-11) and ISBN-13 (mod-10) check digits.
     */
    public static function isValidIsbn(string $raw): bool
    {
        $clean = preg_replace('/^isbn:/i', '', trim($raw));
        $digits = strtoupper((string) preg_replace('/[-\s]/', '', (string) $clean));

        if (strlen($digits) === 10 && preg_match('/^\d{9}[\dX]$/', $digits)) {
            $sum = 0;
            for ($i = 0; $i < 9; $i++) {
                $sum += ((int) $digits[$i]) * ($i + 1);
            }
            $check = $digits[9] === 'X' ? 10 : (int) $digits[9];
            return ($sum % 11) === $check;
        }

        if (strlen($digits) === 13 && preg_match('/^\d{13}$/', $digits)) {
            $sum = 0;
            for ($i = 0; $i < 12; $i++) {
                $sum += ((int) $digits[$i]) * ($i % 2 === 0 ? 1 : 3);
            }
            $check = (10 - ($sum % 10)) % 10;
            return $check === (int) $digits[12];
        }

        return false;
    }

    /**
     * Resolves a recognized persistent identifier to a canonical public URL.
     *
     * @return array{url: string, provider: string, fallback: bool}|null
     */
    public static function resolve(string $pid, string $mode = 'landingpage'): ?array
    {
        $clean = trim($pid);
        if ($clean === '') {
            return null;
        }

        // Zenodo DOI
        if (preg_match('/^(?:https?:\/\/doi\.org\/)?(?:doi:)?10\.5281\/zenodo\.(\d{1,9})$/i', $clean, $m)) {
            $id = $m[1];
            return [
                'url' => $mode === 'landingpage'
                    ? 'https://zenodo.org/records/' . $id
                    : 'https://zenodo.org/api/records/' . $id,
                'provider' => 'zenodo',
                'fallback' => true,
            ];
        }

        // Generic DOI / EIDR
        if (preg_match('/^(?:https?:\/\/(?:dx\.)?doi\.org\/)?(?:doi:|eidr:)?(10\.\d{4,9}\/\S+)$/i', $clean, $m)) {
            $doi = $m[1];
            return [
                'url' => $mode === 'metadata'
                    ? 'https://api.datacite.org/dois/' . rawurlencode($doi)
                    : 'https://doi.org/' . $doi,
                'provider' => stripos($doi, '10.5240/') === 0 ? 'eidr' : 'doi',
                'fallback' => true,
            ];
        }

        // ARK
        if (preg_match('/^(?:https?:\/\/[^\/]+\/)?(ark:\/?\d{4,9}\/\S+)$/i', $clean, $m)) {
            $ark = $m[1];
            return [
                'url' => $mode === 'metadata'
                    ? 'https://n2t.net/' . $ark . '?'
                    : 'https://n2t.net/' . $ark,
                'provider' => 'ark',
                'fallback' => true,
            ];
        }

        // Software Heritage (SWHID)
        if (preg_match('/^swh:[1-9]:(?:cnt|dir|rel|rev|snp):[0-9a-f]+/i', $clean)) {
            return [
                'url' => $mode === 'metadata'
                    ? 'https://archive.softwareheritage.org/api/1/resolve/' . $clean
                    : 'https://archive.softwareheritage.org/' . $clean,
                'provider' => 'swh',
                'fallback' => true,
            ];
        }

        // arXiv
        if (preg_match('/^arxiv:(.+)$/i', $clean, $m)) {
            $id = $m[1];
            if ($mode === 'resource') {
                return ['url' => 'https://arxiv.org/pdf/' . $id . '.pdf', 'provider' => 'arXiv', 'fallback' => true];
            }
            if ($mode === 'metadata') {
                return [
                    'url' => 'https://export.arxiv.org/oai2?verb=GetRecord&metadataPrefix=oai_dc&identifier=oai:arXiv.org:' . rawurlencode($id),
                    'provider' => 'arXiv',
                    'fallback' => true,
                ];
            }
            return ['url' => 'https://arxiv.org/abs/' . $id, 'provider' => 'arXiv', 'fallback' => true];
        }

        // URN:NBN (fi, de, ch)
        if (preg_match('/^urn:nbn:fi:/i', $clean)) {
            return [
                'url' => $mode === 'metadata'
                    ? 'https://urn.fi/rest/v1/metadata/' . $clean
                    : 'https://urn.fi/' . $clean,
                'provider' => 'urn:nbn:fi',
                'fallback' => true,
            ];
        }
        if (preg_match('/^urn:nbn:(?:de|ch):/i', $clean)) {
            return [
                'url' => $mode === 'metadata'
                    ? 'https://nbn-resolving.org/json/' . $clean
                    : 'https://nbn-resolving.org/redirect/' . $clean,
                'provider' => strtolower(substr($clean, 0, 10)),
                'fallback' => true,
            ];
        }

        // Handle (hdl: or ePIC 21.*)
        if (preg_match('/^(?:https?:\/\/hdl\.handle\.net\/|hdl:)?((?:21\.T?\d+|\d{5})\/\S+)$/i', $clean, $m)) {
            $handle = $m[1];
            return [
                'url' => $mode === 'metadata'
                    ? 'https://hdl.handle.net/api/handles/' . $handle
                    : 'https://hdl.handle.net/' . $handle,
                'provider' => 'epic',
                'fallback' => true,
            ];
        }

        // ISAN
        if (preg_match('/^(?:isan:)?((?:[0-9A-F]{4}-){4}[0-9A-Z]-(?:[0-9A-F]{4}-){2}[0-9A-Z])$/i', $clean, $m)) {
            if ($mode !== 'landingpage') {
                return null;
            }
            return [
                'url' => 'https://web.isan.org/public/en/isan/' . rawurlencode(strtoupper($m[1])),
                'provider' => 'ISAN',
                'fallback' => true,
            ];
        }

        // ISMN
        if (preg_match('/^(?:ismn:)?(979-0-\d{4,9}-\d{1,5}-\d)$/i', $clean, $m)) {
            if ($mode !== 'landingpage') {
                return null;
            }
            return [
                'url' => 'https://www.ismn-international.org/directory/' . rawurlencode($m[1]),
                'provider' => 'ISMN',
                'fallback' => true,
            ];
        }

        // ISBN (verified with mod-10/mod-11 check digit)
        $isbnClean = (string) preg_replace('/^isbn:/i', '', $clean);
        if (
            preg_match('/^(?:(?:978|979)-?[1-9]\d{0,4}-?\d{1,7}-?\d{1,7}-?\d|\d{9}[\dX]|\d{1,5}-\d{1,7}-\d{1,7}-[\dX])$/i', $isbnClean)
            && self::isValidIsbn($isbnClean)
        ) {
            return [
                'url' => $mode === 'metadata'
                    ? 'https://www.googleapis.com/books/v1/volumes?q=isbn:' . rawurlencode($isbnClean)
                    : 'https://www.isbn.de/' . rawurlencode($isbnClean),
                'provider' => 'ISBN',
                'fallback' => true,
            ];
        }

        // ISSN
        if (preg_match('/^(?:issn:)?(\d{4}-\d{3}[\dX])$/i', $clean, $m)) {
            $code = strtoupper($m[1]);
            return [
                'url' => $mode === 'metadata'
                    ? 'https://portal.issn.org/resource/ISSN/' . $code . '?format=json'
                    : 'https://portal.issn.org/resource/ISSN/' . $code,
                'provider' => 'ISSN',
                'fallback' => true,
            ];
        }

        // ORCID
        if (preg_match('/^(\d{4}-){3}\d{3}[\dX]$/i', $clean)) {
            if ($mode !== 'landingpage') {
                return null;
            }
            return ['url' => 'https://orcid.org/' . $clean, 'provider' => 'orcid', 'fallback' => true];
        }

        // ROR
        if (preg_match('/^0[a-z0-9]{6}\d{2}$/i', $clean)) {
            return [
                'url' => $mode === 'metadata'
                    ? 'https://api.ror.org/v1/organizations/' . $clean
                    : 'https://ror.org/' . $clean,
                'provider' => 'ROR',
                'fallback' => true,
            ];
        }

        // ISNI
        if (preg_match('/^\d{15}[1-9X]$/i', $clean)) {
            if ($mode !== 'landingpage') {
                return null;
            }
            return ['url' => 'https://isni.org/isni/' . $clean, 'provider' => 'ISNI', 'fallback' => true];
        }

        return null;
    }
}
