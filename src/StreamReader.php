<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Stdlib\Exception\StreamExceptionInterface;
use Componenta\Stdlib\Exception\StreamLineSizeLimitException;
use Componenta\Stdlib\Exception\StreamPositionRestoreException;
use Componenta\Stdlib\Exception\StreamReadException;
use Componenta\Stdlib\Exception\StreamSeekException;
use Componenta\Stdlib\Internal\PsrStreamReadBlocks;
use Componenta\Stdlib\Internal\StreamReadExtent;
use Psr\Http\Message\StreamInterface;

final class StreamReader
{
    /** @use StreamReadLifecycle<StreamInterface> */
    use StreamReadLifecycle;
    use PsrStreamReadBlocks;

    private function __construct() {}

    /** @throws StreamExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function read(StreamInterface $stream, ?int $maxBytes = null, StreamReadMode $mode = StreamReadMode::Auto): string
    {
        return StreamReadOperations::collect(self::readChunks($stream, maxBytes: $maxBytes, mode: $mode));
    }

    /** Read up to maxBytes from the position selected by the mode.
     * @throws StreamExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function readPrefix(StreamInterface $stream, int $maxBytes, StreamReadMode $mode = StreamReadMode::Auto): string
    {
        StreamReadOperations::requireNonnegative($maxBytes);
        return StreamReadOperations::collect(self::withStream(
            $stream, $mode, false,
            self::blocks($stream, $maxBytes, StreamReadOperations::CHUNK_BYTES, false),
        ));
    }

    /**
     * Read a probe, then optionally extend it in bounded stages on the same stream.
     * The callback receives each complete prefix before maxBytes is reached.
     * false stops, true reads the rest of the budget, an integer requests a
     * strictly greater total prefix length not exceeding maxBytes.
     * The callback must not move or close the stream.
     *
     * @param callable(string): (bool|int) $requiresMore
     * @throws \InvalidArgumentException If a probe size or requested extent is invalid.
     * @throws StreamExceptionInterface
     */
    public static function readAdaptivePrefix(
        StreamInterface $stream,
        int $probeBytes,
        int $maxBytes,
        callable $requiresMore,
        StreamReadMode $mode = StreamReadMode::Auto,
    ): string {
        StreamReadOperations::requireValidProbeSize($probeBytes, $maxBytes);

        $targetBytes = $probeBytes;
        $chunks = self::withStream(
            $stream, $mode, false,
            self::adaptiveBlocks($stream, $targetBytes),
        );

        return StreamReadOperations::collectAdaptivePrefix($chunks, $targetBytes, $maxBytes, $requiresMore);
    }

    /** Absolute zero-based range; requires a seekable stream.
     *  @throws StreamExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function readRange(StreamInterface $stream, int $offset, int $length, StreamReadMode $mode = StreamReadMode::Auto): string
    {
        StreamReadOperations::requireNonnegative($offset);
        StreamReadOperations::requireNonnegative($length);
        return StreamReadOperations::collect(self::withStream(
            $stream, $mode, true,
            self::rangeBlocks($stream, $offset, $length),
        ));
    }

    /** Read the last available bytes; requires a seekable stream.
     *  @throws StreamExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function readTail(StreamInterface $stream, int $length, StreamReadMode $mode = StreamReadMode::Auto): string
    {
        StreamReadOperations::requireNonnegative($length);
        return StreamReadOperations::collect(self::withStream(
            $stream, $mode, true,
            self::tailBlocks($stream, $length),
        ));
    }

    /**
     * @return \Generator<int, string, mixed, void>
     * @throws \InvalidArgumentException At call time.
     * @throws StreamExceptionInterface During iteration.
     */
    public static function readChunks(
        StreamInterface $stream,
        int $chunkSize = StreamReadOperations::CHUNK_BYTES,
        ?int $maxBytes = null,
        StreamReadMode $mode = StreamReadMode::Auto,
    ): \Generator {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The chunk size must be positive.');
        }
        StreamReadOperations::requireNonnegative($maxBytes);
        return self::withStream(
            $stream, $mode, false,
            self::blocks($stream, $maxBytes, $chunkSize, true),
        );
    }

    /**
     * LF-delimited binary lines, including original terminators.
     * @return \Generator<int, string, mixed, void>
     * @throws \InvalidArgumentException At call time.
     * @throws StreamExceptionInterface During iteration.
     */
    public static function readLines(
        StreamInterface $stream,
        ?int $maxBytes = null,
        ?int $maxLineBytes = null,
        StreamReadMode $mode = StreamReadMode::Auto,
    ): \Generator {
        StreamReadOperations::requireNonnegative($maxBytes);
        StreamReadOperations::requireNonnegative($maxLineBytes);
        return self::withStream(
            $stream, $mode, false,
            self::lines($stream, $maxBytes, $maxLineBytes),
        );
    }

    /** @return \Generator<int, string, mixed, void> */
    private static function adaptiveBlocks(StreamInterface $stream, int &$targetBytes): \Generator
    {
        $read = 0;
        while ($read < $targetBytes) {
            $end = $targetBytes;
            // The while condition proves the remaining target is positive.
            /** @var positive-int $remaining */
            $remaining = $end - $read;
            foreach (self::blocks($stream, $remaining, StreamReadOperations::CHUNK_BYTES, false) as $chunk) {
                $read += strlen($chunk);
                yield $chunk;
            }
            if ($read < $end) {
                return;
            }
        }
    }

    /**
     * @param non-negative-int $offset
     * @param non-negative-int $length
     * @return \Generator<int, string, mixed, void>
     */
    private static function rangeBlocks(StreamInterface $stream, int $offset, int $length): \Generator
    {
        if (!StreamReadExtent::positionRange($stream, $offset, PHP_INT_SIZE)) {
            return;
        }
        yield from self::blocks($stream, $length, StreamReadOperations::CHUNK_BYTES, false);
    }

    /**
     * @param non-negative-int $length
     * @return \Generator<int, string, mixed, void>
     */
    private static function tailBlocks(StreamInterface $stream, int $length): \Generator
    {
        $length = StreamReadExtent::positionTail($stream, $length, PHP_INT_SIZE);
        yield from self::blocks($stream, $length, StreamReadOperations::CHUNK_BYTES, false);
    }

    /** @param StreamInterface $stream */
    private static function prepareRead(mixed $stream, StreamReadMode $mode, bool $absolute): bool
    {
        if (!$stream->isReadable()) {
            throw new StreamReadException('Stream is not readable.');
        }
        return ($absolute || $mode !== StreamReadMode::Consume) && $stream->isSeekable();
    }

    /** @param StreamInterface $stream */
    private static function saveReadPosition(mixed $stream): int
    {
        return StreamReadExtent::tell($stream);
    }

    /** @param StreamInterface $stream */
    private static function rewindForRead(mixed $stream): void
    {
        try {
            $stream->rewind();
        } catch (\RuntimeException $error) {
            throw StreamReadExtent::seekFailure($error);
        }
    }

    /** @param StreamInterface $stream */
    private static function restoreReadPosition(mixed $stream, int $position): void
    {
        $stream->seek($position);
    }

    private static function notSeekable(): StreamSeekException
    {
        return new StreamSeekException('Stream is not seekable.');
    }

    private static function restorationFailure(\Throwable $error, ?\Throwable $failure): StreamPositionRestoreException
    {
        return new StreamPositionRestoreException($error, $failure);
    }

    /** @param non-negative-int|null $maxBytes
     *  @param non-negative-int|null $maxLineBytes
     *  @return \Generator<int,string,mixed,void>
     *  @throws StreamExceptionInterface
     */
    private static function lines(StreamInterface $stream, ?int $maxBytes, ?int $maxLineBytes): \Generator
    {
        return StreamReadOperations::lines(
            self::blocks($stream, $maxBytes, StreamReadOperations::CHUNK_BYTES, true, coalesce: false),
            $maxLineBytes,
            static fn (int $limit): StreamLineSizeLimitException => new StreamLineSizeLimitException($limit),
        );
    }
}
