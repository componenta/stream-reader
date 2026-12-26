<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Benchmarks;

use Componenta\Stdlib\StreamReader;
use GuzzleHttp\Psr7\Utils;
use PhpBench\Attributes as Bench;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

#[Bench\Revs(100)]
#[Bench\Iterations(5)]
#[Bench\BeforeMethods('setUp')]
#[Bench\AfterMethods('tearDown')]
final class StreamReaderBench
{
    private StreamInterface $small;
    private StreamInterface $large;

    public function setUp(): void
    {
        $small = str_repeat('a', 1024);
        $line = str_repeat('a', 1023) . "\n";
        $large = str_repeat($line, 1024);
        $this->small = Utils::streamFor($small);
        $this->large = Utils::streamFor($large);
        try {
            self::verify('small read', $this->small, StreamReader::read($this->small, 1024), $small);
            self::verify('large read', $this->large, StreamReader::read($this->large, 1048576), $large);
            self::verify('unlimited read', $this->large, StreamReader::read($this->large), $large);
            self::verify('prefix', $this->large, StreamReader::readPrefix($this->large, 8192), substr($large, 0, 8192));
            self::verify('range', $this->large, StreamReader::readRange($this->large, 500000, 8192), substr($large, 500000, 8192));
            self::verify('tail', $this->large, StreamReader::readTail($this->large, 8192), substr($large, -8192));
            self::verify('chunks', $this->large, iterator_to_array(StreamReader::readChunks($this->large), false), str_split($large, 65536));
            $lines = array_fill(0, 1024, $line);
            self::verify('small chunks', $this->large, iterator_to_array(StreamReader::readChunks($this->large, 1024), false), $lines);
            self::verify('lines', $this->large, iterator_to_array(StreamReader::readLines($this->large, maxLineBytes: 1024), false), $lines);
        } catch (Throwable $failure) {
            $this->tearDown();
            throw $failure;
        }
    }

    private static function verify(string $subject, StreamInterface $stream, string|array $actual, string|array $expected): void
    {
        if ($actual !== $expected || $stream->tell() !== 0) {
            throw new RuntimeException("Unexpected bytes or cursor after $subject.");
        }
    }

    public function tearDown(): void { $this->small->close(); $this->large->close(); }
    public function benchReadSmall(): void { StreamReader::read($this->small,1024); }
    public function benchReadLarge(): void { StreamReader::read($this->large,1048576); }
    public function benchReadUnlimited(): void { StreamReader::read($this->large); }
    public function benchPrefix(): void { StreamReader::readPrefix($this->large,8192); }
    public function benchRange(): void { StreamReader::readRange($this->large,500000,8192); }
    public function benchTail(): void { StreamReader::readTail($this->large,8192); }
    public function benchChunks(): void { foreach (StreamReader::readChunks($this->large) as $part) strlen($part); }
    public function benchSmallChunks(): void { foreach (StreamReader::readChunks($this->large,1024) as $part) strlen($part); }
    public function benchLines(): void { foreach (StreamReader::readLines($this->large,maxLineBytes:1024) as $part) strlen($part); }
}
