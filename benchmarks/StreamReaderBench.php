<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Benchmarks;

use Componenta\Stdlib\StreamReader;
use GuzzleHttp\Psr7\Utils;
use PhpBench\Attributes as Bench;
use Psr\Http\Message\StreamInterface;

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
        $this->small = Utils::streamFor(str_repeat('a',1024));
        $this->large = Utils::streamFor(str_repeat(str_repeat('a',1023)."\n",1024));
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
