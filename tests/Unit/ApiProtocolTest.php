<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Tests\Unit;

use Easybdit\LaravelMikrotik\Transport\Api\Protocol;
use PHPUnit\Framework\TestCase;

final class ApiProtocolTest extends TestCase
{
    public static function lengths(): array
    {
        return [[0], [1], [0x7F], [0x80], [0x3FFF], [0x4000], [0x1FFFFF], [0x200000], [0xFFFFFFF], [0x10000000]];
    }

    /** @dataProvider lengths */
    #[\PHPUnit\Framework\Attributes\DataProvider('lengths')]
    public function test_length_round_trips(int $length): void
    {
        $encoded = Protocol::encodeLength($length);
        $reader = $this->reader($encoded);

        $this->assertSame($length, Protocol::readLength($reader, 'x'));
        $this->assertSame(match (true) {
            $length < 0x80 => 1, $length < 0x4000 => 2, $length < 0x200000 => 3, $length < 0x10000000 => 4, default => 5,
        }, strlen($encoded));
    }

    public function test_known_length_bytes_match_the_routeros_spec(): void
    {
        $this->assertSame("\x80\x80", Protocol::encodeLength(0x80));
        $this->assertSame("\xC0\x40\x00", Protocol::encodeLength(0x4000));
        $this->assertSame("\xE0\x20\x00\x00", Protocol::encodeLength(0x200000));
        $this->assertSame("\xF0\x10\x00\x00\x00", Protocol::encodeLength(0x10000000));
    }

    public function test_sentence_round_trips_including_long_and_binary_words(): void
    {
        $words = ['/ppp/secret/print', '?name=a=b', str_repeat('x', 300), "=comment=\x01\xFF"];
        $reader = $this->reader(Protocol::encodeSentence($words));

        $this->assertSame($words, Protocol::readSentence($reader, 'x'));
    }

    public function test_parse_reply_splits_attributes_on_the_second_equals_sign(): void
    {
        $reply = Protocol::parseReply(['!re', '=.id=*1', '=comment=a=b=c', '=empty=', '.tag=7']);

        $this->assertSame('!re', $reply['type']);
        $this->assertSame(['.id' => '*1', 'comment' => 'a=b=c', 'empty' => ''], $reply['attributes']);
        $this->assertSame('7', $reply['tag']);
    }

    public function test_fatal_reason_is_kept_as_message(): void
    {
        $this->assertSame('session terminated', Protocol::parseReply(['!fatal', 'session terminated'])['attributes']['message']);
    }

    private function reader(string $bytes): \Easybdit\LaravelMikrotik\Transport\Api\Socket
    {
        return new class ($bytes) implements \Easybdit\LaravelMikrotik\Transport\Api\Socket {
            private int $pos = 0;

            public function __construct(private readonly string $buf)
            {
            }

            public function write(string $bytes): void
            {
            }

            public function read(int $length): string
            {
                $s = substr($this->buf, $this->pos, $length);
                $this->pos += $length;

                return $s;
            }

            public function close(): void
            {
            }

            public function isOpen(): bool
            {
                return true;
            }
        };
    }
}
