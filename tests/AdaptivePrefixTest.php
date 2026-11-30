<?php

declare(strict_types=1);

use Componenta\Stdlib\Exception\StreamPositionRestoreException;
use Componenta\Stdlib\Exception\StreamReadException;
use Componenta\Stdlib\Exception\StreamSeekException;
use Componenta\Stdlib\StreamReadMode;
use Componenta\Stdlib\StreamReader;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\StreamInterface;

test('adaptive prefix returns a complete probe or extends it within one total budget', function (bool $more, StreamReadMode $mode): void {
    $stream = Utils::streamFor('abcdefghij');
    $stream->seek(2);
    $probes = [];
    $result = StreamReader::readAdaptivePrefix($stream, 3, 5, static function (string $probe) use (&$probes, $more): bool {
        $probes[] = $probe;
        return $more;
    }, $mode);
    $start = $mode === StreamReadMode::Consume ? 2 : 0;
    $length = $more ? 5 : 3;
    Assert::assertSame([substr('abcdefghij', $start, 3)], $probes);
    Assert::assertSame(substr('abcdefghij', $start, $length), $result);
    Assert::assertSame($mode === StreamReadMode::Consume ? $start + $length : 2, $stream->tell());
    Assert::assertTrue($stream->isReadable());
})->with([false, true])->with(StreamReadMode::cases());

test('adaptive prefix bypasses the callback at EOF or when the budget is exhausted', function (string $content, int $probe, int $budget, string $expected): void {
    $stream = Utils::streamFor($content);
    $position = $stream->tell();
    Assert::assertSame($expected, StreamReader::readAdaptivePrefix($stream, $probe, $budget, static function (): never {
        throw new LogicException('A further read is impossible.');
    }));
    Assert::assertSame($position, $stream->tell());
})->with([['', 3, 8, ''], ['ab', 3, 8, 'ab'], ['abcdef', 3, 3, 'abc']]);

test('adaptive prefix coalesces short reads and never requests more than the remaining budget', function (bool $more): void {
    $bytes = "ab\0cdefgh";
    $position = 4;
    $read = 0;
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->expects($this->once())->method('tell')->willReturn(4);
    $stream->expects($this->once())->method('rewind')->willReturnCallback(static function () use (&$position): void { $position = 0; });
    $stream->expects($this->once())->method('seek')->with(4)->willReturnCallback(static function (int $offset) use (&$position): void { $position = $offset; });
    $stream->method('eof')->willReturnCallback(static function () use (&$position, $bytes): bool { return $position >= strlen($bytes); });
    $stream->method('read')->willReturnCallback(static function (int $length) use (&$position, &$read, $bytes): string {
        $chunk = substr($bytes, $position, min(2, $length));
        $position += strlen($chunk);
        $read += strlen($chunk);
        return $chunk;
    });
    $stream->expects($this->never())->method('close');
    $stream->expects($this->never())->method('detach');
    $result = StreamReader::readAdaptivePrefix($stream, 3, 7, static function (string $probe) use ($more): bool {
        Assert::assertSame("ab\0", $probe);
        return $more;
    });
    Assert::assertSame($more ? "ab\0cdef" : "ab\0", $result);
    Assert::assertSame($more ? 7 : 3, $read);
    Assert::assertSame(4, $position);
})->with([true, false]);

test('adaptive prefix preserves callback failure and restoration failure separately', function (bool $restoreFails): void {
    $cause = new StreamReadException('Decision failed.');
    $restore = new RuntimeException('Restore failed.');
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('tell')->willReturn(8);
    $stream->expects($this->once())->method('rewind');
    $stream->method('eof')->willReturn(false);
    $stream->expects($this->once())->method('read')->with(3)->willReturn('abc');
    $seek = $stream->expects($this->once())->method('seek')->with(8);
    if ($restoreFails) {
        $seek->willThrowException($restore);
    }
    try {
        StreamReader::readAdaptivePrefix($stream, 3, 6, static function () use ($cause): never { throw $cause; });
        Assert::fail('Callback failure was swallowed.');
    } catch (Throwable $failure) {
        if ($restoreFails) {
            Assert::assertInstanceOf(StreamPositionRestoreException::class, $failure);
            Assert::assertSame($restore, $failure->getPrevious());
            Assert::assertSame($cause, $failure->readFailure);
        } else {
            Assert::assertSame($cause, $failure);
        }
    }
})->with([false, true]);

test('adaptive prefix rejects invalid budgets and preserves nonseekable stream policy', function (): void {
    $stream = Utils::streamFor('abcdef');
    $stream->seek(2);
    $callback = static function (): never { throw new LogicException('Unexpected callback.'); };
    foreach ([[0, 4], [-1, 4], [4, 3], [1, -1]] as [$probe, $budget]) {
        try {
            StreamReader::readAdaptivePrefix($stream, $probe, $budget, $callback);
            Assert::fail('Invalid budget accepted.');
        } catch (InvalidArgumentException) {
            Assert::assertSame(2, $stream->tell());
        }
    }
    $unseekable = new NoSeekStream($stream);
    try {
        StreamReader::readAdaptivePrefix($unseekable, 2, 4, $callback, StreamReadMode::PreservePosition);
        Assert::fail('Nonseekable stream accepted in preserve mode.');
    } catch (StreamSeekException) {
        Assert::assertSame(2, $stream->tell());
    }
    Assert::assertSame('cd', StreamReader::readAdaptivePrefix($unseekable, 2, 4, static fn (string $probe): bool => false));
    Assert::assertSame(4, $stream->tell());
});
