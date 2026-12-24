<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Tests\Support;

use Easybdit\LaravelMikrotik\Exceptions\ConnectionException;
use Easybdit\LaravelMikrotik\Transport\Api\Protocol;
use Easybdit\LaravelMikrotik\Transport\Api\Socket;

/**
 * A pretend RouterOS API service. $router receives each complete
 * sentence the client sends and returns the reply sentences.
 */
final class FakeApiSocket implements Socket
{
    /** @var list<list<string>> Every sentence the client sent. */
    public array $sent = [];

    private string $in = '';

    private string $out = '';

    private bool $open = true;

    /** @param \Closure(list<string>, FakeApiSocket): list<list<string>> $router */
    public function __construct(private readonly \Closure $router)
    {
    }

    /** A router that accepts the login and answers commands from $replies. */
    public static function router(array $replies, string $user = 'admin', string $password = 'secret'): self
    {
        return new self(function (array $s) use ($replies, $user, $password) {
            if ($s[0] === '/login') {
                return in_array("=name={$user}", $s, true) && in_array("=password={$password}", $s, true)
                    ? [['!done']]
                    : [['!trap', '=message=invalid user name or password (6)'], ['!done']];
            }

            $reply = $replies[$s[0]] ?? [['!trap', '=message=no such command prefix'], ['!done']];

            return $reply instanceof \Closure ? $reply($s) : $reply;
        });
    }

    public function write(string $bytes): void
    {
        $this->in .= $bytes;

        while (($sentence = $this->takeSentence()) !== null) {
            $this->sent[] = $sentence;
            foreach (($this->router)($sentence, $this) as $reply) {
                $this->out .= Protocol::encodeSentence($reply);
            }
        }
    }

    public function read(int $length): string
    {
        if (strlen($this->out) < $length) {
            throw ConnectionException::timedOut('fake', 1);
        }
        $chunk = substr($this->out, 0, $length);
        $this->out = substr($this->out, $length);

        return $chunk;
    }

    public function close(): void
    {
        $this->open = false;
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    /** @return list<string>|null */
    private function takeSentence(): ?array
    {
        $probe = new class ($this->in) implements Socket {
            public int $pos = 0;

            public function __construct(private readonly string $buf)
            {
            }

            public function write(string $bytes): void
            {
            }

            public function read(int $length): string
            {
                if ($this->pos + $length > strlen($this->buf)) {
                    throw new \UnderflowException();
                }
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

        try {
            $words = Protocol::readSentence($probe, 'fake');
        } catch (\UnderflowException) {
            return null;
        }

        $this->in = substr($this->in, $probe->pos);

        return $words;
    }
}
