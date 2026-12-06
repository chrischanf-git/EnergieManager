<?php

declare(strict_types=1);

/**
 * Compact, validated payloads for Symcon module buffers.
 *
 * Symcon's buffered storage is finite (soft threshold 256 KiB; newer versions
 * additionally enforce per-buffer/per-instance limits). Never store historical
 * aggregate arrays there as uncompressed JSON. The decoder accepts legacy JSON
 * from v0.3.2 so running analyses can be migrated without a reset.
 */
final class SEMArchiveStateCodec
{
    private const PREFIX = 'SEMZ1:';
    // Deliberately below Symcon's documented 256 KiB warning threshold.
    public const MAX_WIRE_BYTES = 192 * 1024;
    private const MAX_JSON_BYTES = 16 * 1024 * 1024;

    public static function encode(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAX_JSON_BYTES) {
            throw new RuntimeException('Analysezustand zu gross (ungepackt).');
        }
        if (!function_exists('gzcompress')) {
            throw new RuntimeException('PHP zlib wird fuer den komprimierten Analysezustand benoetigt.');
        }
        $packed = gzcompress($json, 6);
        if ($packed === false) {
            throw new RuntimeException('Komprimierung des Analysezustands fehlgeschlagen.');
        }
        $wire = self::PREFIX . base64_encode($packed);
        if (strlen($wire) > self::MAX_WIRE_BYTES) {
            throw new RuntimeException('Analysezustand ueberschreitet das sichere Modul-Pufferlimit ('
                . strlen($wire) . ' Bytes). Vorgang gestoppt; Daten nicht ueberschrieben.');
        }
        return $wire;
    }

    /**
     * @throws RuntimeException for a corrupt, truncated or incompatible record.
     * @return array<string, mixed>|null
     */
    public static function decode(string $wire): ?array
    {
        if ($wire === '') { return null; }
        if (str_starts_with($wire, self::PREFIX)) {
            $blob = base64_decode(substr($wire, strlen(self::PREFIX)), true);
            if ($blob === false || !function_exists('gzuncompress')) {
                throw new RuntimeException('Komprimierter Analysezustand ist nicht lesbar (base64/zlib).');
            }
            $plain = @gzuncompress($blob, self::MAX_JSON_BYTES);
            if (!is_string($plain)) {
                throw new RuntimeException('Komprimierter Analysezustand ungueltig oder unvollstaendig.');
            }
        } else {
            // Legacy uncompressed JSON as written by v0.3.2.
            $plain = $wire;
            if (strlen($plain) > self::MAX_JSON_BYTES) {
                throw new RuntimeException('Alter Analysezustand zu gross.');
            }
        }
        try {
            $decoded = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Analysezustand ungueltig (eventuell abgeschnittener Symcon-Puffer): '
                . $e->getMessage(), 0, $e);
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('Analysezustand muss ein JSON-Objekt sein.');
        }
        return $decoded;
    }

    public static function isCompressed(string $value): bool
    {
        return str_starts_with($value, self::PREFIX);
    }
}
