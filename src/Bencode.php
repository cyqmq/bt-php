<?php
declare(strict_types=1);

namespace Bt;

use InvalidArgumentException;
use RuntimeException;

/**
 * Bencode encoder/decoder (BEP 3).
 *
 * PHP mapping:
 *   integer  <-> int
 *   string   <-> string
 *   list     <-> list array (array_is_list)
 *   dict     <-> associative array (keys sorted on encode), or stdClass for an empty dict
 */
final class Bencode
{
    private const MAX_DEPTH = 256;

    public static function encode(mixed $value): string
    {
        if (is_int($value)) {
            return 'i' . $value . 'e';
        }
        if (is_bool($value)) {
            return 'i' . ($value ? '1' : '0') . 'e';
        }
        if (is_float($value)) {
            return 'i' . (int) $value . 'e';
        }
        if (is_string($value)) {
            return strlen($value) . ':' . $value;
        }
        if ($value instanceof \stdClass) {
            return 'de';
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                $out = 'l';
                foreach ($value as $item) {
                    $out .= self::encode($item);
                }
                return $out . 'e';
            }
            $entries = [];
            foreach ($value as $k => $v) {
                $entries[(string) $k] = $v;
            }
            ksort($entries, SORT_STRING);
            $out = 'd';
            foreach ($entries as $k => $v) {
                $out .= strlen($k) . ':' . $k . self::encode($v);
            }
            return $out . 'e';
        }
        throw new InvalidArgumentException('Cannot bencode value of type ' . get_debug_type($value));
    }

    public static function decode(string $data): mixed
    {
        $pos = 0;
        $len = strlen($data);
        $value = self::decodeValue($data, $pos, $len, 0);
        if ($pos !== $len) {
            throw new RuntimeException('Trailing data after bencoded value at offset ' . $pos);
        }
        return $value;
    }

    /**
     * Returns the raw bencoded bytes of a value stored under $key in the top-level dictionary.
     * Used to hash the exact on-wire "info" dictionary for the info-hash.
     */
    public static function rawDictValue(string $data, string $key): ?string
    {
        $len = strlen($data);
        if ($len === 0 || $data[0] !== 'd') {
            throw new RuntimeException('Expected a bencoded dictionary at top level');
        }
        $pos = 1;
        while ($pos < $len && $data[$pos] !== 'e') {
            if ($data[$pos] < '0' || $data[$pos] > '9') {
                throw new RuntimeException('Dictionary key must be a byte string at offset ' . $pos);
            }
            $k = self::decodeString($data, $pos, $len);
            $start = $pos;
            self::skipValue($data, $pos, $len, 0);
            if ($k === $key) {
                return substr($data, $start, $pos - $start);
            }
        }
        return null;
    }

    private static function decodeValue(string $data, int &$pos, int $len, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new RuntimeException('Bencoded data is nested too deeply');
        }
        if ($pos >= $len) {
            throw new RuntimeException('Unexpected end of bencoded data');
        }
        $c = $data[$pos];

        if ($c === 'i') {
            $end = strpos($data, 'e', $pos + 1);
            if ($end === false) {
                throw new RuntimeException('Unterminated bencoded integer at offset ' . $pos);
            }
            $num = substr($data, $pos + 1, $end - $pos - 1);
            if (!preg_match('/^(0|-?[1-9][0-9]*)$/', $num)) {
                throw new RuntimeException('Invalid bencoded integer "' . $num . '"');
            }
            $negative = $num[0] === '-';
            $digits = $negative ? substr($num, 1) : $num;
            $limit = $negative ? substr((string) PHP_INT_MIN, 1) : (string) PHP_INT_MAX;
            if (strlen($digits) > strlen($limit)
                || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
                throw new RuntimeException('Bencoded integer out of range: ' . $num);
            }
            $pos = $end + 1;
            return (int) $num;
        }

        if ($c === 'l') {
            $pos++;
            $list = [];
            while (true) {
                if ($pos >= $len) {
                    throw new RuntimeException('Unterminated bencoded list');
                }
                if ($data[$pos] === 'e') {
                    $pos++;
                    return $list;
                }
                $list[] = self::decodeValue($data, $pos, $len, $depth + 1);
            }
        }

        if ($c === 'd') {
            $pos++;
            $dict = [];
            while (true) {
                if ($pos >= $len) {
                    throw new RuntimeException('Unterminated bencoded dictionary');
                }
                if ($data[$pos] === 'e') {
                    $pos++;
                    return $dict;
                }
                if ($data[$pos] < '0' || $data[$pos] > '9') {
                    throw new RuntimeException('Dictionary key must be a byte string at offset ' . $pos);
                }
                $key = self::decodeString($data, $pos, $len);
                $dict[$key] = self::decodeValue($data, $pos, $len, $depth + 1);
            }
        }

        if ($c >= '0' && $c <= '9') {
            return self::decodeString($data, $pos, $len);
        }

        throw new RuntimeException('Invalid bencode marker 0x' . bin2hex($c) . ' at offset ' . $pos);
    }

    private static function decodeString(string $data, int &$pos, int $len): string
    {
        $colon = strpos($data, ':', $pos);
        if ($colon === false) {
            throw new RuntimeException('Invalid bencoded string at offset ' . $pos);
        }
        $num = substr($data, $pos, $colon - $pos);
        if ($num === '' || !preg_match('/^(0|[1-9][0-9]*)$/', $num) || strlen($num) > 12) {
            throw new RuntimeException('Invalid bencoded string length "' . $num . '"');
        }
        $strLen = (int) $num;
        $start = $colon + 1;
        if ($start + $strLen > $len) {
            throw new RuntimeException('Bencoded string exceeds data length');
        }
        $pos = $start + $strLen;
        return substr($data, $start, $strLen);
    }

    private static function skipValue(string $data, int &$pos, int $len, int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new RuntimeException('Bencoded data is nested too deeply');
        }
        if ($pos >= $len) {
            throw new RuntimeException('Unexpected end of bencoded data');
        }
        $c = $data[$pos];
        if ($c === 'i') {
            $end = strpos($data, 'e', $pos + 1);
            if ($end === false) {
                throw new RuntimeException('Unterminated bencoded integer at offset ' . $pos);
            }
            $pos = $end + 1;
            return;
        }
        if ($c === 'l' || $c === 'd') {
            $pos++;
            while (true) {
                if ($pos >= $len) {
                    throw new RuntimeException('Unterminated bencoded container');
                }
                if ($data[$pos] === 'e') {
                    $pos++;
                    return;
                }
                if ($c === 'd') {
                    if ($data[$pos] < '0' || $data[$pos] > '9') {
                        throw new RuntimeException('Dictionary key must be a byte string at offset ' . $pos);
                    }
                    self::decodeString($data, $pos, $len);
                }
                self::skipValue($data, $pos, $len, $depth + 1);
            }
        }
        if ($c >= '0' && $c <= '9') {
            self::decodeString($data, $pos, $len);
            return;
        }
        throw new RuntimeException('Invalid bencode marker 0x' . bin2hex($c) . ' at offset ' . $pos);
    }
}
