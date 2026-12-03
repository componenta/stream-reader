<?php

declare(strict_types=1);

use Componenta\Stdlib\Exception\StreamSeekException;
use Componenta\Stdlib\Internal\StreamReadExtent;
use Componenta\Stdlib\StreamReader;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\StreamInterface;

test('a range remains readable if the underlying size is not representable', function (): void {
    $backing = Utils::streamFor('abcdefghij');
    $backing->seek(3);
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('getSize')->willThrowException(new OverflowException('Unrepresentable size.'));
    $stream->method('tell')->willReturnCallback($backing->tell(...));
    $stream->method('seek')->willReturnCallback($backing->seek(...));
    $stream->method('read')->willReturnCallback($backing->read(...));
    $stream->method('eof')->willReturnCallback($backing->eof(...));
    Assert::assertSame('efg', StreamReader::readRange($stream, 4, 3));
    Assert::assertSame(3, $backing->tell());
    Assert::assertSame('hij', StreamReader::readTail($stream, 3));
    Assert::assertSame(3, $backing->tell());
});

test('narrow range positioning verifies a possibly wrapped size before clamping', function (?int $reported, int $offset, int $integerBytes, bool $readable, int $position): void {
    $backing = Utils::streamFor('abcdefghij');
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('getSize')->willReturn($reported);
    $stream->method('seek')->willReturnCallback($backing->seek(...));
    $stream->method('read')->willReturnCallback($backing->read(...));
    $stream->method('eof')->willReturnCallback($backing->eof(...));
    Assert::assertSame($readable, StreamReadExtent::positionRange($stream, $offset, $integerBytes));
    Assert::assertSame($position, $backing->tell());
})->with([
    [2, 4, 4, true, 4],
    [0, 4, 4, true, 4],
    [-1, 4, 4, true, 4],
    [null, 4, 4, true, 4],
    [10, 10, 4, false, 10],
    [10, 100, 4, false, 10],
    [10, 4, 4, true, 4],
    [10, 100, 8, false, 10],
    [10, 4, 8, true, 4],
]);

test('tail positioning rejects narrow positive wrap and oversized metadata, but accepts a real boundary', function (string $content, ?int $reported, int $request, int $integerBytes, ?int $expected): void {
    $backing = Utils::streamFor($content);
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('getSize')->willReturn($reported);
    $stream->method('tell')->willReturnCallback($backing->tell(...));
    $stream->method('seek')->willReturnCallback($backing->seek(...));
    $stream->method('eof')->willReturnCallback($backing->eof(...));
    $stream->method('read')->willReturnCallback($backing->read(...));
    if ($expected === null) {
        expect(fn () => StreamReadExtent::positionTail($stream, $request, $integerBytes))
            ->toThrow(StreamSeekException::class);
        return;
    }
    Assert::assertSame($expected, StreamReadExtent::positionTail($stream, $request, $integerBytes));
    Assert::assertSame(strlen($content) - $expected, $backing->tell());
})->with([
    ['abcdefghij', 2, 3, 4, null],
    ['abcdefghij', 0, 0, 4, null],
    ['abcdefghij', 12, 3, 4, null],
    ['abcdefghij', 10, 3, 4, 3],
    ['abcdefghij', 10, 20, 4, 10],
    ['abcdefghij', 10, 0, 4, 0],
    ['abcdefghij', -1, 3, 4, 3],
    ['abcdefghij', null, 3, 4, 3],
    ['abcdefghij', -1, 3, 8, null],
    ['', 0, 3, 4, 0],
    ['', 0, 0, 4, 0],
]);
