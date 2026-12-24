<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Transport\Api;

use Easybdit\LaravelMikrotik\Exceptions\MalformedResponseException;

/**
 * RouterOS API wire format (help.mikrotik.com "API"): a sentence is a
 * list of words, each prefixed by its length, ended by an empty word.
 */
final class Protocol
{
    /** Largest single word this client accepts from a router (16 MiB). */
    private const MAX_WORD = 16 * 1024 * 1024;

    public static function encodeLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        if ($length < 0x4000) {
            return pack('n', $length | 0x8000);
        }
        if ($length < 0x200000) {
            $v = $length | 0xC00000;

            return chr(($v >> 16) & 0xFF) . chr(($v >> 8) & 0xFF) . chr($v & 0xFF);
        }
        if ($length < 0x10000000) {
            return pack('N', $length | 0xE0000000);
        }

        return chr(0xF0) . pack('N', $length);
    }

    /** @param list<string> $words */
    public static function encodeSentence(array $words): string
    {
        $out = '';
        foreach ($words as $word) {
            $out .= self::encodeLength(strlen($word)) . $word;
        }

        return $out . chr(0);
    }

    public static function readLength(Socket $socket, string $hostLabel): int
    {
        $b = ord($socket->read(1));

        if (($b & 0x80) === 0x00) {
            return $b;
        }
        if (($b & 0xC0) === 0x80) {
            return (($b & 0x3F) << 8) | ord($socket->read(1));
        }
        if (($b & 0xE0) === 0xC0) {
            $r = $socket->read(2);

            return (($b & 0x1F) << 16) | (ord($r[0]) << 8) | ord($r[1]);
        }
        if (($b & 0xF0) === 0xE0) {
            $r = $socket->read(3);

            return (($b & 0x0F) << 24) | (ord($r[0]) << 16) | (ord($r[1]) << 8) | ord($r[2]);
        }
        if ($b === 0xF0) {
            return (int) unpack('N', $socket->read(4))[1];
        }

        throw MalformedResponseException::invalidApiReply($hostLabel, 'bad length byte');
    }

    /** @return list<string> */
    public static function readSentence(Socket $socket, string $hostLabel): array
    {
        $words = [];

        while (true) {
            $length = self::readLength($socket, $hostLabel);
            if ($length === 0) {
                return $words;
            }
            if ($length > self::MAX_WORD) {
                throw MalformedResponseException::invalidApiReply($hostLabel, 'word too long');
            }
            $words[] = $socket->read($length);
        }
    }

    /**
     * Splits a reply sentence into its type ("!re", "!done", "!trap",
     * "!fatal", "!empty"), its "=key=value" attributes and its tag.
     *
     * @param list<string> $words
     * @return array{type: string, attributes: array<string, string>, tag: ?string}
     */
    public static function parseReply(array $words): array
    {
        $type = array_shift($words) ?? '';
        $attributes = [];
        $tag = null;

        foreach ($words as $word) {
            if (str_starts_with($word, '.tag=')) {
                $tag = substr($word, 5);
                continue;
            }
            if (str_starts_with($word, '=')) {
                $pos = strpos($word, '=', 1);
                if ($pos === false) {
                    $attributes[substr($word, 1)] = '';
                } else {
                    $attributes[substr($word, 1, $pos - 1)] = substr($word, $pos + 1);
                }
                continue;
            }
            // "!fatal" carries its reason as a bare word.
            if ($type === '!fatal') {
                $attributes['message'] = $word;
            }
        }

        return ['type' => $type, 'attributes' => $attributes, 'tag' => $tag];
    }
}
