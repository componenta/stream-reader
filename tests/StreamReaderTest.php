<?php

declare(strict_types=1);

use Componenta\Stdlib\Exception\StreamExceptionInterface;
use Componenta\Stdlib\Exception\StreamLineSizeLimitException;
use Componenta\Stdlib\Exception\StreamPositionRestoreException;
use Componenta\Stdlib\Exception\StreamReadException;
use Componenta\Stdlib\Exception\StreamSeekException;
use Componenta\Stdlib\Exception\StreamSizeLimitException;
use Componenta\Stdlib\StreamReadMode;
use Componenta\Stdlib\StreamReader;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\StreamInterface;

dataset('stream modes', StreamReadMode::cases());

test('complete reads are binary safe and respect explicit limits', function (int $length): void {
    $bytes = substr(str_repeat("a\0\xff", intdiv($length, 3) + 1), 0, $length);
    $stream = Utils::streamFor($bytes);
    $stream->seek(min(2, $length));
    $position = $stream->tell();
    Assert::assertSame($bytes, StreamReader::read($stream));
    Assert::assertSame($bytes, StreamReader::read($stream, $length));
    Assert::assertSame($bytes, StreamReader::read($stream, PHP_INT_MAX));
    Assert::assertSame($position, $stream->tell());
    Assert::assertTrue($stream->isReadable());
    if ($length > 0) {
        try {
            StreamReader::read($stream, $length - 1);
            Assert::fail('Expected size limit.');
        } catch (StreamSizeLimitException $error) {
            Assert::assertSame($length - 1, $error->maxBytes);
            Assert::assertSame($position, $stream->tell());
        }
    }
})->with([0, 1, 65535, 65536, 65537, 131073]);

test('sequential modes select the correct start position and ownership', function (StreamReadMode $mode): void {
    $stream = Utils::streamFor('abcdef');
    $stream->seek(2);
    Assert::assertSame($mode === StreamReadMode::Consume ? 'cd' : 'ab', StreamReader::readPrefix($stream, 2, $mode));
    Assert::assertSame($mode === StreamReadMode::Consume ? 4 : 2, $stream->tell());
    Assert::assertSame($mode === StreamReadMode::Consume ? 'ef' : 'abcdef', StreamReader::read($stream, mode: $mode));
    Assert::assertSame($mode === StreamReadMode::Consume ? 6 : 2, $stream->tell());
    Assert::assertTrue($stream->isReadable());
})->with('stream modes');

test('nonseekable streams consume from current position in auto and consume modes', function (StreamReadMode $mode): void {
    $underlying = Utils::streamFor('abcdef');
    $underlying->seek(2);
    $stream = new NoSeekStream($underlying);
    Assert::assertSame('cd', StreamReader::readPrefix($stream, 2, $mode));
    Assert::assertSame('ef', StreamReader::read($stream, mode: $mode));
    Assert::assertSame(6, $underlying->tell());
    Assert::assertTrue($underlying->isReadable());
})->with([StreamReadMode::Auto, StreamReadMode::Consume]);

test('nonseekable streams reject operations requiring positioning without reading', function (string $method): void {
    $underlying = Utils::streamFor("a\nb\n");
    $underlying->seek(1);
    $stream = new NoSeekStream($underlying);
    try {
        match ($method) {
            'read' => StreamReader::read($stream, mode: StreamReadMode::PreservePosition),
            'prefix' => StreamReader::readPrefix($stream, 0, StreamReadMode::PreservePosition),
            'chunks' => iterator_to_array(StreamReader::readChunks($stream, mode: StreamReadMode::PreservePosition)),
            'lines' => iterator_to_array(StreamReader::readLines($stream, mode: StreamReadMode::PreservePosition)),
            'range' => StreamReader::readRange($stream, 0, 0, StreamReadMode::Consume),
            'tail' => StreamReader::readTail($stream, 0),
        };
        Assert::fail('Expected a positioning failure.');
    } catch (StreamSeekException) {
        Assert::assertSame(1, $underlying->tell());
    }
})->with(['read','prefix','chunks','lines','range','tail']);

test('ranges use absolute positions and handle EOF and large integer boundaries', function (int $offset, int $length): void {
    $bytes = str_repeat("ab\0\xff", 32770) . 'end';
    $stream = Utils::streamFor($bytes);
    $stream->seek(2);
    $expected = $offset >= strlen($bytes) ? '' : substr($bytes, $offset, $length);
    Assert::assertSame($expected, StreamReader::readRange($stream, $offset, $length));
    Assert::assertSame(2, $stream->tell());
    Assert::assertSame($expected, StreamReader::readRange($stream, $offset, $length, StreamReadMode::Consume));
    Assert::assertSame(min($offset, strlen($bytes)) + strlen($expected), $stream->tell());
})->with([[0,0],[1,2],[65535,65537],[131082,10],[131083,1],[PHP_INT_MAX,PHP_INT_MAX],[1,PHP_INT_MAX]]);

test('tail reads use the reported end and preserve original bytes', function (int $length): void {
    $bytes = str_repeat("ab\0\xff", 32770) . 'end';
    $stream = Utils::streamFor($bytes);
    $stream->seek(2);
    $expected = $length === 0 ? '' : substr($bytes, -min($length, strlen($bytes)));
    Assert::assertSame($expected, StreamReader::readTail($stream, $length));
    Assert::assertSame(2, $stream->tell());
    Assert::assertSame($expected, StreamReader::readTail($stream, $length, StreamReadMode::Consume));
    Assert::assertSame(strlen($bytes), $stream->tell());
})->with([0,1,65536,65537,PHP_INT_MAX]);

test('unknown size tail uses SEEK_END and restores the caller position', function (): void {
    $backing = Utils::streamFor('abcdef');
    $backing->seek(2);
    $seeks = $reads = [];
    $stream = FnStream::decorate($backing, [
        'getSize' => static fn (): null => null,
        'seek' => static function (int $offset, int $whence = SEEK_SET) use ($backing, &$seeks): void {
            $seeks[] = [$offset, $whence];
            $backing->seek($offset, $whence);
        },
        'read' => static function (int $length) use ($backing, &$reads): string {
            $reads[] = $length;
            return $backing->read($length);
        },
    ]);

    Assert::assertSame('def', StreamReader::readTail($stream, 3));
    Assert::assertSame(2, $stream->tell());
    // Narrow builds probe the last byte and EOF before trusting the end.
    $probe = PHP_INT_SIZE === 4 ? [[5, SEEK_SET]] : [];
    Assert::assertSame([[0, SEEK_END], ...$probe, [3, SEEK_SET], [2, SEEK_SET]], $seeks);
    Assert::assertSame(PHP_INT_SIZE === 4 ? [2, 3] : [3], $reads);
});

test('complete reading does not trust stream size metadata', function (): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->expects($this->never())->method('getSize');
    $stream->expects($this->never())->method('isSeekable');
    $stream->expects($this->never())->method('seek');
    $stream->expects($this->never())->method('close');
    $stream->method('eof')->willReturnOnConsecutiveCalls(false,true);
    $stream->expects($this->once())->method('read')->with(3)->willReturn('abc');
    Assert::assertSame('abc', StreamReader::read($stream, 3, StreamReadMode::Consume));
});

test('logical chunk boundaries survive short reads', function (int $chunkSize): void {
    $bytes = str_repeat("ab\0\xff", 33);
    $position = 0;
    $stream = $this->createStub(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(false);
    $stream->method('eof')->willReturnCallback(static function () use (&$position,$bytes): bool {
        return $position >= strlen($bytes);
    });
    $stream->method('read')->willReturnCallback(static function (int $length) use (&$position,$bytes): string {
        Assert::assertGreaterThan(0,$length);
        Assert::assertLessThanOrEqual(65536,$length);
        $part = substr($bytes,$position,min(7,$length));
        $position += strlen($part);
        return $part;
    });
    Assert::assertSame(str_split($bytes,$chunkSize),iterator_to_array(StreamReader::readChunks($stream,$chunkSize,strlen($bytes))));
})->with([1,3,7,8,11,64,65536,65537,PHP_INT_MAX]);

test('lines preserve binary content, LF and CRLF and enforce per-line limits', function (string $bytes, array $expected): void {
    $stream = Utils::streamFor($bytes);
    Assert::assertSame($expected,iterator_to_array(StreamReader::readLines($stream,maxBytes: strlen($bytes))));
    Assert::assertSame(0,$stream->tell());
    Assert::assertSame($bytes,implode('',$expected));
})->with([
    ['',[]],["\n\n",["\n","\n"]],["a\r\nb\n\0\xff",["a\r\n","b\n","\0\xff"]],
    ["\r",["\r"]],["a\n",["a\n"]],[str_repeat('a',65535)."\r\n".str_repeat('b',65537),[str_repeat('a',65535)."\r\n",str_repeat('b',65537)]],
]);

test('line limits include terminators and reject an oversized line before yielding it', function (int $limit): void {
    $stream = Utils::streamFor("a\r\n");
    $stream->seek(1);
    try {
        StreamReader::readLines($stream,maxLineBytes: $limit)->rewind();
        Assert::fail('Expected line-size limit.');
    } catch (StreamLineSizeLimitException $error) {
        Assert::assertSame($limit,$error->maxLineBytes);
        Assert::assertSame(1,$stream->tell());
    }
})->with([0,1,2]);

test('exact line and total limits succeed', function (): void {
    $stream = Utils::streamFor("a\r\nb");
    Assert::assertSame(["a\r\n",'b'],iterator_to_array(StreamReader::readLines($stream,4,3)));
});

test('arguments fail immediately without calling stream methods', function (string $method): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->expects($this->never())->method('isReadable');
    $this->expectException(InvalidArgumentException::class);
    match ($method) {
        'read' => StreamReader::read($stream,-1),
        'prefix' => StreamReader::readPrefix($stream,-1),
        'offset' => StreamReader::readRange($stream,-1,0),
        'length' => StreamReader::readRange($stream,0,-1),
        'tail' => StreamReader::readTail($stream,-1),
        'chunks' => StreamReader::readChunks($stream,0),
        'chunk limit' => StreamReader::readChunks($stream,maxBytes: -1),
        'line total' => StreamReader::readLines($stream,-1),
        'line length' => StreamReader::readLines($stream,maxLineBytes: -1),
    };
})->with(['read','prefix','offset','length','tail','chunks','chunk limit','line total','line length']);

test('zero prefix validates readability and leaves position unchanged in preserve mode', function (): void {
    $stream = Utils::streamFor('abc');
    $stream->seek(2);
    Assert::assertSame('',StreamReader::readPrefix($stream,0));
    Assert::assertSame(2,$stream->tell());
    $stream->close();
    $this->expectException(StreamReadException::class);
    StreamReader::readPrefix($stream,0);
});

test('generators are lazy and restore on exhaustion destruction or explicit cancellation', function (string $method, string $finish): void {
    $stream = Utils::streamFor("a\nb\n");
    $stream->seek(3);
    $iterator = $method === 'chunks' ? StreamReader::readChunks($stream,2) : StreamReader::readLines($stream);
    Assert::assertSame(3,$stream->tell());
    Assert::assertSame("a\n",$iterator->current());
    Assert::assertNotSame(3,$stream->tell());
    if ($finish === 'destroy') {
        unset($iterator);
    } elseif ($finish === 'cancel') {
        $error = new LogicException('cancelled');
        try {
            $iterator->throw($error);
            Assert::fail('Expected cancellation.');
        } catch (LogicException $caught) {
            Assert::assertSame($error,$caught);
        }
    } else {
        $iterator->next();
        Assert::assertSame("b\n",$iterator->current());
        $iterator->next();
        Assert::assertFalse($iterator->valid());
    }
    Assert::assertSame(3,$stream->tell());
    Assert::assertTrue($stream->isReadable());
})->with(['chunks','lines'])->with(['destroy','cancel','exhaust']);

test('abandoning an unstarted lazy reader does not access the transport', function (string $method): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->expects($this->never())->method('isReadable');
    $stream->expects($this->never())->method('isSeekable');
    $stream->expects($this->never())->method('tell');
    $stream->expects($this->never())->method('rewind');
    $stream->expects($this->never())->method('seek');
    $stream->expects($this->never())->method('eof');
    $stream->expects($this->never())->method('read');

    $iterator = $method === 'chunks'
        ? StreamReader::readChunks($stream, 2)
        : StreamReader::readLines($stream);
    Assert::assertInstanceOf(Generator::class, $iterator);
    unset($iterator);
})->with(['chunks', 'lines']);

test('consume chunks do not read ahead of the yielded chunk', function (): void {
    $stream = Utils::streamFor('abcdef');
    $iterator = StreamReader::readChunks($stream,2,mode: StreamReadMode::Consume);
    Assert::assertSame('ab',$iterator->current());
    unset($iterator);
    Assert::assertSame(2,$stream->tell());
    Assert::assertSame('cd',$stream->read(2));
});

test('consume line iterator may read ahead but never closes the stream', function (): void {
    $stream = Utils::streamFor("a\nb\n");
    $iterator = StreamReader::readLines($stream,mode: StreamReadMode::Consume);
    Assert::assertSame("a\n",$iterator->current());
    unset($iterator);
    Assert::assertSame(4,$stream->tell());
    Assert::assertTrue($stream->isReadable());
});

test('a nonseekable complete read probes at most one extra byte on limit failure', function (): void {
    $stream = Utils::streamFor('abcdef');
    try {
        StreamReader::read(new NoSeekStream($stream),3);
        Assert::fail('Expected size limit.');
    } catch (StreamSizeLimitException $error) {
        Assert::assertSame(3,$error->maxBytes);
        Assert::assertSame(4,$stream->tell());
    }
});

test('non-progress and over-return are stream read failures', function (string $returned): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(false);
    $stream->method('eof')->willReturn(false);
    $stream->expects($this->once())->method('read')->with(2)->willReturn($returned);
    $this->expectException(StreamReadException::class);
    StreamReader::read($stream,2);
})->with(['','abc']);

test('an empty read that reaches EOF is allowed', function (): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(false);
    $stream->method('eof')->willReturnOnConsecutiveCalls(false,true);
    $stream->expects($this->once())->method('read')->willReturn('');
    Assert::assertSame('',StreamReader::read($stream));
});

test('a stream already at EOF is not read again', function (): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(false);
    $stream->expects($this->once())->method('eof')->willReturn(true);
    $stream->expects($this->never())->method('read');
    Assert::assertSame('', StreamReader::read($stream));
});

test('an EOF query failure after an empty read retains its identity and restores the cursor', function (): void {
    $cause = new RuntimeException('EOF query failed.');
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('tell')->willReturn(3);
    $stream->expects($this->once())->method('rewind');
    $stream->expects($this->once())->method('seek')->with(3);
    $queries = 0;
    $stream->expects($this->exactly(2))->method('eof')->willReturnCallback(
        static function () use (&$queries, $cause): bool {
            if (++$queries === 1) {
                return false;
            }
            throw $cause;
        },
    );
    $stream->expects($this->once())->method('read')->willReturn('');
    try {
        StreamReader::readPrefix($stream, 4);
        Assert::fail('Expected original EOF query failure.');
    } catch (RuntimeException $error) {
        Assert::assertSame($cause, $error);
    }
});

test('expected read and seek failures are classified and original causes retained', function (string $method): void {
    $cause = new RuntimeException('native failure');
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->expects($method === 'tell' ? $this->never() : $this->once())->method('seek')->with(2);
    if ($method !== 'tell') {
        $stream->method('tell')->willReturn(2);
    }
    $stream->method('eof')->willReturn(false);
    $stream->method($method)->willThrowException($cause);
    try {
        StreamReader::read($stream);
        Assert::fail('Expected classified failure.');
    } catch (StreamExceptionInterface $error) {
        Assert::assertInstanceOf($method === 'read' ? StreamReadException::class : StreamSeekException::class,$error);
        Assert::assertSame($cause,$error->getPrevious());
    }
})->with(['tell','rewind','read']);

test('a negative saved position prevents a range read before moving the cursor', function (): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('tell')->willReturn(-1);
    $stream->expects($this->never())->method('seek');
    $stream->expects($this->never())->method('read');

    expect(fn () => StreamReader::readRange($stream, 1, 2))
        ->toThrow(StreamSeekException::class, 'Stream returned a negative position.');
});

test('a failed range seek preserves the cause and restores the original position', function (bool $classified): void {
    $cause = $classified ? new StreamSeekException('Already classified') : new RuntimeException('Seek failed');
    $backing = Utils::streamFor('abcdef');
    $backing->seek(1);
    $stream = FnStream::decorate($backing, [
        'seek' => static function (int $offset, int $whence = SEEK_SET) use ($backing, $cause): void {
            $backing->seek($offset, $whence);
            if ($offset === 3) {
                throw $cause;
            }
        },
    ]);

    try {
        StreamReader::readRange($stream, 3, 2);
        Assert::fail('Expected the range seek to fail.');
    } catch (StreamSeekException $error) {
        Assert::assertSame($cause, $classified ? $error : $error->getPrevious());
        Assert::assertSame(1, $backing->tell());
    }
})->with(['native error' => false, 'stream exception' => true]);

test('unexpected state-query failures propagate unchanged and restore when possible', function (string $method): void {
    $cause = new RuntimeException('unexpected state query');
    $stream = $this->createMock(StreamInterface::class);
    if ($method !== 'isReadable') $stream->method('isReadable')->willReturn(true);
    if ($method === 'eof') {
        $stream->method('isSeekable')->willReturn(true);
        $stream->method('tell')->willReturn(2);
        $stream->expects($this->once())->method('seek')->with(2);
    } else {
        $stream->expects($this->never())->method('seek');
    }
    $stream->method($method)->willThrowException($cause);
    try {
        StreamReader::read($stream);
        Assert::fail('Expected original failure.');
    } catch (RuntimeException $error) {
        Assert::assertSame($cause,$error);
    }
})->with(['isReadable','isSeekable','eof']);

test('restoration failures preserve both causes including unexpected defects', function (string $kind): void {
    $restore = new RuntimeException('restore');
    $read = $kind === 'logic' ? new LogicException('defect') : new RuntimeException('read');
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('tell')->willReturn(2);
    $stream->expects($this->once())->method('seek')->with(2)->willThrowException($restore);
    $stream->expects($this->never())->method('close');
    if ($kind === 'success') {
        $stream->method('eof')->willReturnOnConsecutiveCalls(false,true);
        $stream->method('read')->willReturn('abc');
    } else {
        $stream->method('eof')->willReturn(false);
        $stream->method('read')->willThrowException($read);
    }
    try {
        StreamReader::read($stream);
        Assert::fail('Expected restoration failure.');
    } catch (StreamPositionRestoreException $error) {
        Assert::assertSame($restore,$error->getPrevious());
        if ($kind === 'success') Assert::assertNull($error->readFailure);
        elseif ($kind === 'logic') Assert::assertSame($read,$error->readFailure);
        else {
            Assert::assertInstanceOf(StreamReadException::class,$error->readFailure);
            Assert::assertSame($read,$error->readFailure->getPrevious());
        }
    }
})->with(['success','read','logic']);

test('already classified errors are not wrapped again', function (): void {
    $cause = new StreamReadException('already classified');
    $stream = $this->createStub(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(false);
    $stream->method('eof')->willReturn(false);
    $stream->method('read')->willThrowException($cause);
    try {
        StreamReader::read($stream);
        Assert::fail('Expected original exception.');
    } catch (StreamReadException $error) {
        Assert::assertSame($cause,$error);
    }
});

test('lines yield complete delimiters from short reads before requesting more bytes', function (StreamReadMode $mode): void {
    $reads = 0;
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('tell')->willReturn(3);
    $stream->expects($mode === StreamReadMode::Consume ? $this->never() : $this->once())->method('rewind');
    $stream->expects($mode === StreamReadMode::Consume ? $this->never() : $this->once())->method('seek')->with(3);
    $stream->expects($this->never())->method('close');
    $stream->method('eof')->willReturnCallback(static function () use (&$reads): bool { return $reads === 3; });
    $stream->method('read')->willReturnCallback(static function (int $length) use (&$reads): string {
        Assert::assertLessThanOrEqual(65536, $length);
        return ["one\n", "two\r", "\nlast"][$reads++];
    });

    $iterator = StreamReader::readLines($stream, mode: $mode);
    Assert::assertSame(0, $reads);
    Assert::assertSame("one\n", $iterator->current());
    Assert::assertSame(1, $reads);
    $iterator->next();
    Assert::assertSame("two\r\n", $iterator->current());
    Assert::assertSame(3, $reads);
    $iterator->next();
    Assert::assertSame('last', $iterator->current());
    $iterator->next();
    Assert::assertFalse($iterator->valid());
})->with('stream modes');

test('a line limit fails immediately on a short read without requesting the next block', function (): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(false);
    $stream->method('eof')->willReturn(false);
    $stream->expects($this->once())->method('read')->willReturn('abcd');
    $this->expectException(StreamLineSizeLimitException::class);
    StreamReader::readLines($stream, maxLineBytes: 3)->rewind();
});

test('a completed line is delivered before an error from a later short read', function (): void {
    $cause = new RuntimeException('later read failed');
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('tell')->willReturn(2);
    $stream->method('eof')->willReturn(false);
    $stream->expects($this->once())->method('seek')->with(2);
    $reads = 0;
    $stream->expects($this->exactly(2))->method('read')->willReturnCallback(static function () use (&$reads, $cause): string {
        if ($reads++ === 0) {
            return "first\n";
        }
        throw $cause;
    });
    $iterator = StreamReader::readLines($stream);
    Assert::assertSame("first\n", $iterator->current());
    try {
        $iterator->next();
        Assert::fail('Expected the subsequent read failure.');
    } catch (StreamReadException $error) {
        Assert::assertSame($cause, $error->getPrevious());
    }
    Assert::assertFalse($iterator->valid());
});

test('lazy restoration failures surface on generator exhaustion and destruction', function (string $method, string $finish): void {
    $cause = new RuntimeException('restore failed');
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('tell')->willReturn(2);
    $stream->method('eof')->willReturnOnConsecutiveCalls(false, true);
    $stream->method('read')->willReturn("a\n");
    $stream->expects($this->once())->method('seek')->with(2)->willThrowException($cause);
    $stream->expects($this->never())->method('close');
    $iterator = $method === 'chunks' ? StreamReader::readChunks($stream, 2) : StreamReader::readLines($stream);
    Assert::assertSame("a\n", $iterator->current());
    try {
        if ($finish === 'destroy') {
            unset($iterator);
        } else {
            $iterator->next();
        }
        Assert::fail('Expected restoration failure.');
    } catch (StreamPositionRestoreException $error) {
        Assert::assertSame($cause, $error->getPrevious());
        Assert::assertNull($error->readFailure);
    }
})->with(['chunks', 'lines'])->with(['destroy', 'exhaust']);

test('stream size and line limits preserve the earlier failure when restoration also fails', function (string $method): void {
    $restore = new RuntimeException('restore failed');
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isReadable')->willReturn(true);
    $stream->method('isSeekable')->willReturn(true);
    $stream->method('tell')->willReturn(2);
    $stream->method('eof')->willReturn(false);
    $stream->method('read')->willReturnCallback(static fn (int $length): string => str_repeat('a', $length));
    $stream->expects($this->once())->method('seek')->with(2)->willThrowException($restore);
    try {
        if ($method === 'read') {
            StreamReader::read($stream, 3);
        } else {
            StreamReader::readLines($stream, maxLineBytes: 3)->rewind();
        }
        Assert::fail('Expected combined failure.');
    } catch (StreamPositionRestoreException $error) {
        Assert::assertSame($restore, $error->getPrevious());
        if ($method === 'read') {
            Assert::assertInstanceOf(StreamSizeLimitException::class, $error->readFailure);
            Assert::assertSame(3, $error->readFailure->maxBytes);
        } else {
            Assert::assertInstanceOf(StreamLineSizeLimitException::class, $error->readFailure);
            Assert::assertSame(3, $error->readFailure->maxLineBytes);
        }
    }
})->with(['read', 'lines']);

test('lazy reads process files larger than the PHP process memory limit', function (string $method): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support required.');
    }
    $path = tempnam(sys_get_temp_dir(), 'stream-reader-memory-');
    Assert::assertIsString($path);
    try {
        $handle = fopen($path, 'wb');
        Assert::assertIsResource($handle);
        try {
            $block = str_repeat(str_repeat('a', 1023) . "\n", 64);
            for ($i = 0; $i < 384; $i++) {
                Assert::assertSame(65536, fwrite($handle, $block));
            }
        } finally {
            fclose($handle);
        }
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/streaming-memory.php', $path, $method],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        Assert::assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        Assert::assertSame(0, proc_close($process), (string) $output . (string) $errors);
        Assert::assertSame("Bounded stream memory verified.\n", str_replace("\r\n", "\n", (string) $output));
    } finally {
        unlink($path);
    }
})->with(['chunks', 'lines']);

