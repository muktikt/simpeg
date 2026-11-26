<?php

namespace App\Support;

class PgArrayHelper
{
    /**
     * Parse a PostgreSQL text[] literal, JSON array string, or PHP array into
     * a clean list of non-empty strings without splitting inside quoted elements
     * (e.g. data:image/jpeg;base64,... URIs containing commas).
     */
    public static function parse($val): array
    {
        if (empty($val) || $val === '{}' || $val === '[]' || $val === 'null') {
            return [];
        }

        $items = [];
        if (is_array($val)) {
            $items = $val;
        } elseif (is_string($val)) {
            $trim = trim($val);
            if ($trim === '' || $trim === '{}' || $trim === '[]' || strtolower($trim) === 'null') {
                return [];
            }

            if (str_starts_with($trim, '[') && str_ends_with($trim, ']')) {
                $decoded = json_decode($trim, true);
                if (is_array($decoded)) {
                    $items = $decoded;
                }
            } elseif (str_starts_with($trim, '{') && str_ends_with($trim, '}')) {
                $items = self::parsePgLiteral($trim);
            } else {
                $items = [$trim];
            }
        } else {
            return [];
        }

        $cleaned = [];
        foreach ($items as $item) {
            if (! is_string($item) && ! is_numeric($item)) {
                continue;
            }
            $s = trim((string) $item);
            if ($s !== '') {
                $cleaned[] = $s;
            }
        }

        return self::restitchSplitDataUris($cleaned);
    }

    /**
     * Parse PostgreSQL array text literal `{...}` respecting double quotes
     * and backslash escapes.
     */
    protected static function parsePgLiteral(string $literal): array
    {
        $inner = substr($literal, 1, -1);
        $len = strlen($inner);
        if ($len === 0) {
            return [];
        }

        $result = [];
        $current = '';
        $inQuote = false;
        $wasQuoted = false;
        $escaped = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $inner[$i];

            if ($escaped) {
                $current .= $ch;
                $escaped = false;
                continue;
            }

            if ($inQuote) {
                if ($ch === '\\') {
                    $escaped = true;
                } elseif ($ch === '"') {
                    if ($i + 1 < $len && $inner[$i + 1] === '"') {
                        $current .= '"';
                        $i++;
                    } else {
                        $inQuote = false;
                    }
                } else {
                    $current .= $ch;
                }
                continue;
            }

            if ($ch === '"') {
                $inQuote = true;
                $wasQuoted = true;
            } elseif ($ch === ',') {
                $val = $wasQuoted ? $current : trim($current);
                if ($val !== '' && ($wasQuoted || strtoupper($val) !== 'NULL')) {
                    $result[] = $val;
                }
                $current = '';
                $wasQuoted = false;
            } else {
                $current .= $ch;
            }
        }

        $val = $wasQuoted ? $current : trim($current);
        if ($val !== '' && ($wasQuoted || strtoupper($val) !== 'NULL')) {
            $result[] = $val;
        }

        return $result;
    }

    /**
     * Recover any legacy data URI that was previously split into two items
     * (`data:<meta>;base64` + `<payload>`).
     */
    protected static function restitchSplitDataUris(array $items): array
    {
        $out = [];
        $count = count($items);
        for ($i = 0; $i < $count; $i++) {
            $curr = $items[$i];
            if (
                $i + 1 < $count &&
                preg_match('/^data:[^,]+;base64$/i', $curr) &&
                ! preg_match('/^(data:|https?:\/\/|\/storage\/|storage\/)/i', $items[$i + 1])
            ) {
                $out[] = $curr . ',' . $items[$i + 1];
                $i++;
            } else {
                $out[] = $curr;
            }
        }
        return $out;
    }

    /**
     * Encode a PHP array / JSON array / PG array literal into a PostgreSQL
     * text[] literal `{"...","..."}`, or null when empty.
     */
    public static function encode($items): ?string
    {
        $parsed = self::parse($items);
        if (empty($parsed)) {
            return null;
        }
        $escaped = array_map(function ($val) {
            $v = str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $val);
            return '"' . $v . '"';
        }, array_values($parsed));

        return '{' . implode(',', $escaped) . '}';
    }

    /**
     * Check whether an attachment URL or data URI represents an image.
     */
    public static function isImageUrl(string $url): bool
    {
        $lower = strtolower(trim($url));
        if (str_starts_with($lower, 'data:')) {
            $commaPos = strpos($lower, ',');
            $header = $commaPos !== false ? substr($lower, 0, $commaPos) : $lower;
            if (str_contains($header, 'image/')) {
                return true;
            }
            if (preg_match('/name=[^;]*\.(jpg|jpeg|png|webp|gif|bmp|heic)(?:;|$)/i', $header)) {
                return true;
            }
            return false;
        }

        $clean = explode('?', $lower)[0];
        $ext = strtolower(pathinfo(parse_url($clean, PHP_URL_PATH) ?? $clean, PATHINFO_EXTENSION));
        return in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'heic'], true);
    }

    /**
     * Extract a clean human-readable filename from a data URI or URL.
     */
    public static function extractFileName(string $url, string $fallback = 'lampiran'): string
    {
        $trim = trim($url);
        if ($trim === '') {
            return $fallback;
        }
        if (str_starts_with(strtolower($trim), 'data:')) {
            $commaPos = strpos($trim, ',');
            $header = $commaPos !== false ? substr($trim, 0, $commaPos) : $trim;
            if (preg_match('/name=([^;]+)/i', $header, $m)) {
                return rawurldecode(trim($m[1]));
            }
            $lowerHeader = strtolower($header);
            if (str_contains($lowerHeader, 'application/pdf')) return $fallback . '.pdf';
            if (str_contains($lowerHeader, 'image/png')) return $fallback . '.png';
            if (str_contains($lowerHeader, 'image/webp')) return $fallback . '.webp';
            if (str_contains($lowerHeader, 'image/')) return $fallback . '.jpg';
            if (str_contains($lowerHeader, 'video/')) return $fallback . '.mp4';
            if (str_contains($lowerHeader, 'audio/mpeg')) return $fallback . '.mp3';
            if (str_contains($lowerHeader, 'audio/')) return $fallback . '.m4a';
            if (str_contains($lowerHeader, 'word')) return $fallback . '.docx';
            if (str_contains($lowerHeader, 'excel') || str_contains($lowerHeader, 'sheet')) return $fallback . '.xlsx';
            return $fallback;
        }

        $path = parse_url($trim, PHP_URL_PATH) ?? $trim;
        $base = basename($path);
        return $base !== '' ? rawurldecode($base) : $fallback;
    }

    /**
     * Classify an attachment URL or filename into a high-level content kind.
     */
    public static function inferAttachmentKind(string $url, ?string $filename = null): string
    {
        if (self::isImageUrl($url)) {
            return 'image';
        }

        $lowerUrl = strtolower(trim($url));
        $lowerName = strtolower(trim($filename ?? self::extractFileName($url)));

        if (str_starts_with($lowerUrl, 'data:')) {
            $commaPos = strpos($lowerUrl, ',');
            $header = $commaPos !== false ? substr($lowerUrl, 0, $commaPos) : $lowerUrl;
            if (str_contains($header, 'application/pdf') || str_ends_with($lowerName, '.pdf')) {
                return 'pdf';
            }
            if (str_contains($header, 'video/')) {
                return 'video';
            }
            if (str_contains($header, 'audio/')) {
                return 'audio';
            }
            if (str_contains($header, 'wordprocessingml') || str_ends_with($lowerName, '.docx')) {
                return 'docx';
            }
            if (str_contains($header, 'spreadsheetml') || str_ends_with($lowerName, '.xlsx')) {
                return 'xlsx';
            }
            if (
                str_contains($header, 'text/plain') ||
                str_contains($header, 'text/csv') ||
                str_contains($header, 'application/json')
            ) {
                return 'text';
            }
        }

        $ext = strtolower(pathinfo(parse_url($lowerName, PHP_URL_PATH) ?? $lowerName, PATHINFO_EXTENSION));
        return match ($ext) {
            'pdf' => 'pdf',
            'docx' => 'docx',
            'xlsx' => 'xlsx',
            'txt', 'csv', 'log', 'json', 'md' => 'text',
            'mp4', 'mov', 'avi', 'mkv', 'webm', '3gp' => 'video',
            'm4a', 'mp3', 'wav', 'ogg', 'aac' => 'audio',
            default => 'other',
        };
    }

    /**
     * Decode bytes from a data URI or safe local storage path (max 5 MB).
     */
    public static function decodeAttachmentBytes(string $url): ?array
    {
        $trim = trim($url);
        if ($trim === '') {
            return null;
        }

        if (str_starts_with(strtolower($trim), 'data:')) {
            $commaPos = strpos($trim, ',');
            if ($commaPos === false) {
                return null;
            }
            $header = substr($trim, 5, $commaPos - 5);
            $payload = preg_replace('/\s+/', '', substr($trim, $commaPos + 1));
            if ($payload === null || $payload === '') {
                return null;
            }
            $bytes = base64_decode($payload, true);
            if ($bytes === false || strlen($bytes) > 5 * 1024 * 1024) {
                return null;
            }
            $mime = strtolower(trim(explode(';', $header)[0] ?? 'application/octet-stream'));
            return [
                'bytes' => $bytes,
                'mime' => $mime,
                'filename' => self::extractFileName($trim),
            ];
        }

        // Handle local public storage files cleanly without external network calls
        $path = parse_url($trim, PHP_URL_PATH) ?? $trim;
        $relative = null;
        if (str_starts_with($path, '/api/v1/storage/')) {
            $relative = substr($path, strlen('/api/v1/storage/'));
        } elseif (str_starts_with($path, '/storage/')) {
            $relative = substr($path, strlen('/storage/'));
        } elseif (str_starts_with($path, 'storage/')) {
            $relative = substr($path, strlen('storage/'));
        }

        if ($relative !== null && function_exists('storage_path')) {
            $baseDir = realpath(storage_path('app/public'));
            if ($baseDir !== false) {
                $candidate = realpath($baseDir . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative));
                if (
                    $candidate !== false &&
                    str_starts_with($candidate, $baseDir . DIRECTORY_SEPARATOR) &&
                    is_file($candidate) &&
                    is_readable($candidate) &&
                    filesize($candidate) <= 5 * 1024 * 1024
                ) {
                    $bytes = @file_get_contents($candidate);
                    if ($bytes !== false) {
                        return [
                            'bytes' => $bytes,
                            'mime' => '',
                            'filename' => basename($candidate),
                        ];
                    }
                }
            }
        }

        return null;
    }

    /**
     * Extract human-readable text preview for `.docx`, `.xlsx`, and plain text files
     * without requiring the optional PHP Zip extension (uses built-in zlib).
     */
    public static function extractDocumentPreviewText(string $url, int $maxChars = 15000): ?string
    {
        $decoded = self::decodeAttachmentBytes($url);
        if ($decoded === null || empty($decoded['bytes'])) {
            return null;
        }

        $bytes = $decoded['bytes'];
        $filename = $decoded['filename'] ?? self::extractFileName($url);
        $kind = self::inferAttachmentKind($url, $filename);

        $text = null;
        $isZip = strlen($bytes) >= 4 && substr($bytes, 0, 4) === "PK\x03\x04";

        if ($isZip || in_array($kind, ['docx', 'xlsx'], true)) {
            $text = self::extractOoxmlZipText($bytes);
        } elseif ($kind === 'text') {
            $text = str_replace(["\r\n", "\r"], "\n", $bytes);
            if (str_ends_with(strtolower($filename), '.json')) {
                $json = json_decode($text, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $pretty = json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if ($pretty !== false) {
                        $text = $pretty;
                    }
                }
            }
        }

        if ($text === null) {
            return null;
        }

        $trimmed = trim($text);
        if ($trimmed === '') {
            return null;
        }

        if (function_exists('mb_strlen') && mb_strlen($trimmed, 'UTF-8') > $maxChars) {
            return rtrim(mb_substr($trimmed, 0, $maxChars, 'UTF-8')) . "\n\n... (isi dokumen dipotong karena terlalu panjang)";
        }
        if (strlen($trimmed) > $maxChars) {
            return rtrim(substr($trimmed, 0, $maxChars)) . "\n\n... (isi dokumen dipotong karena terlalu panjang)";
        }

        return $trimmed;
    }

    /**
     * Read selected XML entries from a ZIP archive purely using zlib/gzinflate.
     */
    protected static function extractOoxmlZipText(string $zipBytes): ?string
    {
        $entries = self::readZipEntries($zipBytes, function (string $name): bool {
            return $name === 'word/document.xml' ||
                $name === 'xl/sharedStrings.xml' ||
                (bool) preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name);
        });

        if (isset($entries['word/document.xml'])) {
            return self::extractWordXmlText($entries['word/document.xml']);
        }

        $sheetNames = [];
        foreach ($entries as $name => $_) {
            if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name)) {
                $sheetNames[] = $name;
            }
        }
        if (!empty($sheetNames)) {
            sort($sheetNames);
            return self::extractExcelEntriesText($entries['xl/sharedStrings.xml'] ?? null, array_intersect_key($entries, array_flip($sheetNames)));
        }

        return null;
    }

    protected static function readZipEntries(string $zipBytes, callable $matcher): array
    {
        $len = strlen($zipBytes);
        if ($len < 22) {
            return [];
        }

        // Locate End of Central Directory record (PK\x05\x06)
        $minStart = max(0, $len - 65557);
        $eocdOffset = false;
        for ($i = $len - 22; $i >= $minStart; $i--) {
            if (
                $zipBytes[$i] === "\x50" &&
                $zipBytes[$i + 1] === "\x4b" &&
                $zipBytes[$i + 2] === "\x05" &&
                $zipBytes[$i + 3] === "\x06"
            ) {
                $eocdOffset = $i;
                break;
            }
        }
        if ($eocdOffset === false) {
            return [];
        }

        $totalEntries = unpack('v', substr($zipBytes, $eocdOffset + 10, 2))[1];
        $cdOffset = unpack('V', substr($zipBytes, $eocdOffset + 16, 4))[1];
        if ($cdOffset < 0 || $cdOffset >= $eocdOffset) {
            return [];
        }

        $out = [];
        $pos = $cdOffset;
        for ($e = 0; $e < $totalEntries && $pos + 46 <= $eocdOffset; $e++) {
            if (substr($zipBytes, $pos, 4) !== "PK\x01\x02") {
                break;
            }
            $method = unpack('v', substr($zipBytes, $pos + 10, 2))[1];
            $compSize = unpack('V', substr($zipBytes, $pos + 20, 4))[1];
            $nameLen = unpack('v', substr($zipBytes, $pos + 28, 2))[1];
            $extraLen = unpack('v', substr($zipBytes, $pos + 30, 2))[1];
            $commentLen = unpack('v', substr($zipBytes, $pos + 32, 2))[1];
            $localOffset = unpack('V', substr($zipBytes, $pos + 42, 4))[1];

            $name = substr($zipBytes, $pos + 46, $nameLen);
            $pos += 46 + $nameLen + $extraLen + $commentLen;

            if (! $matcher($name) || $localOffset + 30 > $cdOffset) {
                continue;
            }
            if (substr($zipBytes, $localOffset, 4) !== "PK\x03\x04") {
                continue;
            }

            $lNameLen = unpack('v', substr($zipBytes, $localOffset + 26, 2))[1];
            $lExtraLen = unpack('v', substr($zipBytes, $localOffset + 28, 2))[1];
            $dataStart = $localOffset + 30 + $lNameLen + $lExtraLen;
            if ($dataStart + $compSize > $cdOffset) {
                continue;
            }

            $raw = substr($zipBytes, $dataStart, $compSize);
            if ($method === 0) {
                $out[$name] = $raw;
            } elseif ($method === 8 && function_exists('gzinflate')) {
                $inflated = @gzinflate($raw);
                if ($inflated !== false) {
                    $out[$name] = $inflated;
                }
            }
        }

        return $out;
    }

    protected static function extractWordXmlText(string $xml): ?string
    {
        $text = preg_replace('/<w:tab\b[^>]*\/?>/i', "\t", $xml);
        $text = preg_replace('/<w:(br|cr)\b[^>]*\/?>/i', "\n", $text);
        $text = preg_replace('/<\/w:p\s*>\s*<\/w:tc\s*>/i', ' | ', $text);
        $text = preg_replace('/<\/w:tc\s*>/i', ' | ', $text);
        $text = preg_replace('/<\/w:tr\s*>/i', "\n", $text);
        $text = preg_replace('/<\/w:p\s*>/i', "\n", $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');

        $lines = array_map(
            fn ($line) => rtrim(preg_replace('/\s*\|\s*$/', '', $line)),
            explode("\n", $text)
        );

        $compacted = [];
        $prevBlank = false;
        foreach ($lines as $line) {
            $blank = trim($line) === '';
            if ($blank) {
                if (! $prevBlank && ! empty($compacted)) {
                    $compacted[] = '';
                }
            } else {
                $compacted[] = $line;
            }
            $prevBlank = $blank;
        }

        $res = trim(implode("\n", $compacted));
        return $res === '' ? null : $res;
    }

    protected static function extractExcelEntriesText(?string $sharedStringsXml, array $sheets): ?string
    {
        $sharedStrings = [];
        if ($sharedStringsXml !== null && preg_match_all('/<si\b[^>]*>(.*?)<\/si>/s', $sharedStringsXml, $siMatches)) {
            foreach ($siMatches[1] as $siBody) {
                $buf = '';
                if (preg_match_all('/<t\b[^>]*>(.*?)<\/t>/s', $siBody, $tMatches)) {
                    foreach ($tMatches[1] as $tVal) {
                        $buf .= html_entity_decode($tVal, ENT_QUOTES | ENT_XML1, 'UTF-8');
                    }
                }
                $sharedStrings[] = $buf;
            }
        }

        $out = [];
        $sheetKeys = array_keys($sheets);
        $multiSheet = count($sheetKeys) > 1;
        $sheetNo = 1;

        foreach (array_slice($sheets, 0, 5, true) as $sheetXml) {
            $rows = [];
            if (preg_match_all('/<row\b[^>]*>(.*?)<\/row>/s', $sheetXml, $rowMatches)) {
                foreach ($rowMatches[1] as $rowBody) {
                    $cells = [];
                    if (preg_match_all('/<c\b([^>]*)>(.*?)<\/c>/s', $rowBody, $cellMatches, PREG_SET_ORDER)) {
                        foreach ($cellMatches as $cm) {
                            $attrs = $cm[1];
                            $body = $cm[2];
                            $type = preg_match('/\bt="([^"]+)"/', $attrs, $tm) ? $tm[1] : '';
                            $val = '';
                            if ($type === 'inlineStr') {
                                if (preg_match_all('/<t\b[^>]*>(.*?)<\/t>/s', $body, $tms)) {
                                    foreach ($tms[1] as $t) {
                                        $val .= html_entity_decode($t, ENT_QUOTES | ENT_XML1, 'UTF-8');
                                    }
                                }
                            } elseif (preg_match('/<v\b[^>]*>(.*?)<\/v>/s', $body, $vm)) {
                                $rawV = html_entity_decode(trim($vm[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
                                if ($type === 's' && is_numeric($rawV)) {
                                    $val = $sharedStrings[(int) $rawV] ?? '';
                                } else {
                                    $val = $rawV;
                                }
                            }
                            if (trim($val) !== '') {
                                $cells[] = trim($val);
                            }
                        }
                    }
                    if (!empty($cells)) {
                        $rows[] = implode(' | ', $cells);
                    }
                }
            }

            if (!empty($rows)) {
                if ($multiSheet) {
                    $out[] = "[Sheet {$sheetNo}]";
                }
                $out[] = implode("\n", array_slice($rows, 0, 250));
            }
            $sheetNo++;
        }

        $joined = trim(implode("\n\n", $out));
        return $joined === '' ? null : $joined;
    }
}
