<?php

declare(strict_types=1);

namespace Market;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use HashContext;
use Psr\Http\Message\StreamInterface;

/** A place to write to that is full at some point, and that counts the checksums of what goes through it. */
final class Capped implements StreamInterface
{
    use StreamDecoratorTrait;

    /** @var array<string, HashContext> */
    private array $sums;

    private int $size = 0;

    private bool $full = false;

    public function __construct(private StreamInterface $stream, private readonly int $limit)
    {
        $this->restart();
    }

    /** What came with a redirect does not belong to the file. */
    public function restart(): void
    {
        if ($this->size > 0) {
            $this->stream->rewind();
            $file = $this->stream->detach();
            ftruncate($file, 0);
            $this->stream = \GuzzleHttp\Psr7\Utils::streamFor($file);
        }
        $this->size = 0;
        $this->sums = ['sha1' => hash_init('sha1'), 'sha256' => hash_init('sha256'), 'sha512' => hash_init('sha512')];
    }

    public function write(string $string): int
    {
        if ($this->size + strlen($string) > $this->limit) {
            $this->full = true;

            return 0; // fewer than it was given: curl stops here
        }
        foreach ($this->sums as $sum) {
            hash_update($sum, $string);
        }
        $this->size += strlen($string);

        return $this->stream->write($string);
    }

    public function full(): bool
    {
        return $this->full;
    }

    /** @return array{size: int, sha1: string, sha256: string, sha512: string} */
    public function sums(): array
    {
        return ['size' => $this->size] + array_map(fn (HashContext $sum): string => hash_final(hash_copy($sum)), $this->sums);
    }
}
