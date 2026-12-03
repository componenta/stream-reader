<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Stdlib\Exception\StreamExceptionInterface;
use Componenta\Stdlib\Exception\StreamLineSizeLimitException;
use Componenta\Stdlib\Exception\StreamPositionRestoreException;
use Componenta\Stdlib\Exception\StreamReadException;
use Componenta\Stdlib\Exception\StreamSeekException;
use Componenta\Stdlib\Exception\StreamSizeLimitException;
use Componenta\Stdlib\Internal\StreamReadResult;
use Psr\Http\Message\StreamInterface;

final class StreamReader
{
    private const int READ_CHUNK_BYTES = 65536;

    private function __construct() {}

    /** @throws StreamExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function read(StreamInterface $stream, ?int $maxBytes = null, StreamReadMode $mode = StreamReadMode::Auto): string
    {
        return self::collect(self::readChunks($stream, maxBytes: $maxBytes, mode: $mode));
    }

    /** @throws StreamExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function readPrefix(StreamInterface $stream, int $maxBytes, StreamReadMode $mode = StreamReadMode::Auto): string
    {
        self::nonnegative($maxBytes);
        return self::collect(self::withStream(
            $stream, $mode, false,
            static function () use ($stream, $maxBytes): \Generator {
                return self::blocks($stream, $maxBytes, self::READ_CHUNK_BYTES, false);
            },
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
        if ($probeBytes < 1 || $probeBytes > $maxBytes) {
            throw new \InvalidArgumentException('Probe size must be positive and no greater than the prefix budget.');
        }

        $target = $probeBytes;
        $chunks = self::withStream(
            $stream, $mode, false,
            static function () use ($stream, &$target): \Generator {
                $read = 0;
                while ($read < $target) {
                    $end = $target;
                    foreach (self::blocks($stream, $end - $read, self::READ_CHUNK_BYTES, false) as $chunk) {
                        $read += strlen($chunk);
                        yield $chunk;
                    }
                    if ($read < $end) {
                        return;
                    }
                }
            },
        );

        $prefix = '';
        foreach ($chunks as $chunk) {
            $prefix .= $chunk;
            if (strlen($prefix) === $target && $target < $maxBytes) {
                try {
                    // PHPDoc callback return types are not enforced at runtime.
                    /** @var mixed $decision */
                    $decision = $requiresMore($prefix);
                    if (is_int($decision)) {
                        if ($decision <= $target || $decision > $maxBytes) {
                            throw new \InvalidArgumentException('Requested prefix must grow within the byte budget.');
                        }
                        $target = $decision;
                    } elseif ($decision === true) {
                        $target = $maxBytes;
                    } elseif ($decision !== false) {
                        throw new \InvalidArgumentException('Prefix decision must be a boolean or integer.');
                    }
                } catch (\Throwable $error) {
                    // Preserve consumer failure if cleanup fails as well.
                    $chunks->throw($error);
                    throw $error;
                }
            }
        }

        return $prefix;
    }

    /** Absolute zero-based range; requires a seekable stream.
     *  @throws StreamExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function readRange(StreamInterface $stream, int $offset, int $length, StreamReadMode $mode = StreamReadMode::Auto): string
    {
        self::nonnegative($offset);
        self::nonnegative($length);
        return self::collect(self::withStream(
            $stream, $mode, true,
            static function () use ($stream, $offset, $length): \Generator {
                $size = self::size($stream);
                self::seek($stream, $size === null ? $offset : min($offset, $size));
                if ($size !== null && $offset >= $size) {
                    return;
                }
                yield from self::blocks($stream, $length, self::READ_CHUNK_BYTES, false);
            },
        ));
    }

    /** Read the last available bytes; requires a seekable stream.
     *  @throws StreamExceptionInterface
     *  @throws \InvalidArgumentException
     */
    public static function readTail(StreamInterface $stream, int $length, StreamReadMode $mode = StreamReadMode::Auto): string
    {
        self::nonnegative($length);
        return self::collect(self::withStream(
            $stream, $mode, true,
            static function () use ($stream, $length): \Generator {
                $size = self::size($stream);
                if ($size === null) {
                    self::seek($stream, 0, SEEK_END);
                    $size = self::tell($stream);
                }
                $length = min($length, $size);
                self::seek($stream, $size - $length);
                yield from self::blocks($stream, $length, self::READ_CHUNK_BYTES, false);
            },
        ));
    }

    /**
     * @return \Generator<int, string, mixed, void>
     * @throws \InvalidArgumentException At call time.
     * @throws StreamExceptionInterface During iteration.
     */
    public static function readChunks(
        StreamInterface $stream,
        int $chunkSize = self::READ_CHUNK_BYTES,
        ?int $maxBytes = null,
        StreamReadMode $mode = StreamReadMode::Auto,
    ): \Generator {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The chunk size must be positive.');
        }
        self::nonnegative($maxBytes);
        return self::withStream(
            $stream, $mode, false,
            static function () use ($stream, $maxBytes, $chunkSize): \Generator {
                return self::blocks($stream, $maxBytes, $chunkSize, true);
            },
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
        self::nonnegative($maxBytes);
        self::nonnegative($maxLineBytes);
        return self::withStream(
            $stream, $mode, false,
            static function () use ($stream, $maxBytes, $maxLineBytes): \Generator {
                return self::lines($stream, $maxBytes, $maxLineBytes);
            },
        );
    }

    /** @param \Closure(): \Generator<int,string,mixed,void> $consume
     *  @return \Generator<int,string,mixed,void>
     *  @throws StreamExceptionInterface
     */
    private static function withStream(StreamInterface $stream, StreamReadMode $mode, bool $absolute, \Closure $consume): \Generator
    {
        $position = null;
        $failure = null;
        try {
            if (!$stream->isReadable()) {
                throw new StreamReadException('Stream is not readable.');
            }
            if ($absolute || $mode !== StreamReadMode::Consume) {
                $seekable = $stream->isSeekable();
                if (!$seekable && ($absolute || $mode === StreamReadMode::PreservePosition)) {
                    throw new StreamSeekException('Stream is not seekable.');
                }
                if ($seekable && $mode !== StreamReadMode::Consume) {
                    $position = self::tell($stream);
                    if (!$absolute) {
                        try {
                            $stream->rewind();
                        } catch (\RuntimeException $error) {
                            throw self::seekFailure($error);
                        }
                    }
                }
            }
            yield from $consume();
        } catch (\Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            if ($position !== null) {
                try {
                    $stream->seek($position);
                } catch (\Throwable $error) {
                    throw new StreamPositionRestoreException($error, $failure);
                }
            }
        }
    }

    /** @return \Generator<int,string,mixed,void>
     *  @throws StreamExceptionInterface
     */
    private static function blocks(
        StreamInterface $stream,
        ?int $maxBytes,
        int $chunkSize,
        bool $complete,
        bool $coalesce = true,
    ): \Generator {
        $remaining = $maxBytes;
        $chunk = '';
        while (($complete || $remaining === null || $remaining > 0) && !$stream->eof()) {
            $wanted = min(self::READ_CHUNK_BYTES, $chunkSize - strlen($chunk));
            $length = $remaining === null ? $wanted : ($remaining <= 0 ? 1 : min($wanted, $remaining));
            $bytes = self::readNative($stream, max(1, $length));
            if ($bytes === null) {
                break;
            }
            $count = strlen($bytes);
            if ($maxBytes !== null) {
                if ($count > $remaining) {
                    throw new StreamSizeLimitException($maxBytes);
                }
                $remaining -= $count;
            }
            // A line reader can act on each available short read. Do not
            // wait for a full logical block before inspecting delimiters.
            if (!$coalesce) {
                yield $bytes;
                continue;
            }
            $chunk .= $bytes;
            if (strlen($chunk) === $chunkSize) {
                yield $chunk;
                $chunk = '';
            }
        }
        if ($chunk !== '') {
            yield $chunk;
        }
    }

    /**
     * @param positive-int $length
     * @throws StreamExceptionInterface
     */
    private static function readNative(StreamInterface $stream, int $length): ?string
    {
        try {
            $bytes = $stream->read($length);
        } catch (\RuntimeException $error) {
            throw $error instanceof StreamExceptionInterface
                ? $error
                : new StreamReadException('Unable to read stream content.', previous: $error);
        }

        return StreamReadResult::validate($stream, $bytes, $length, StreamReadException::class);
    }

    /** @return \Generator<int,string,mixed,void>
     *  @throws StreamExceptionInterface
     */
    private static function lines(StreamInterface $stream, ?int $maxBytes, ?int $maxLineBytes): \Generator
    {
        $line = '';
        foreach (self::blocks($stream, $maxBytes, self::READ_CHUNK_BYTES, true, coalesce: false) as $block) {
            $offset = 0;
            $size = strlen($block);
            while ($offset < $size) {
                $newline = strpos($block, "\n", $offset);
                $end = $newline === false ? $size : $newline + 1;
                $length = $end - $offset;
                if ($maxLineBytes !== null && strlen($line) > $maxLineBytes - $length) {
                    throw new StreamLineSizeLimitException($maxLineBytes);
                }
                $line .= substr($block, $offset, $length);
                $offset = $end;
                if ($newline !== false) {
                    yield $line;
                    $line = '';
                }
            }
        }
        if ($line !== '') {
            yield $line;
        }
    }

    /** @return non-negative-int
     *  @throws StreamExceptionInterface
     */
    private static function tell(StreamInterface $stream): int
    {
        try {
            $position = $stream->tell();
        } catch (\RuntimeException $error) {
            throw self::seekFailure($error);
        }
        if ($position < 0) {
            throw new StreamSeekException('Stream returned a negative position.');
        }
        return $position;
    }

    /** @throws StreamExceptionInterface */
    private static function seek(StreamInterface $stream, int $offset, int $whence = SEEK_SET): void
    {
        try {
            $stream->seek($offset, $whence);
        } catch (\RuntimeException $error) {
            throw self::seekFailure($error);
        }
    }

    private static function seekFailure(\RuntimeException $error): \RuntimeException
    {
        return $error instanceof StreamExceptionInterface
            ? $error
            : new StreamSeekException('Unable to position stream.', previous: $error);
    }

    /** @return non-negative-int|null
     *  @throws StreamSeekException
     */
    private static function size(StreamInterface $stream): ?int
    {
        $size = $stream->getSize();
        if ($size !== null && $size < 0) {
            throw new StreamSeekException('Stream returned a negative size.');
        }
        return $size;
    }

    /** @throws \InvalidArgumentException */
    private static function nonnegative(?int $value): void
    {
        if ($value !== null && $value < 0) {
            throw new \InvalidArgumentException('Byte counts and offsets must be nonnegative.');
        }
    }

    /** @param iterable<int,string> $chunks */
    private static function collect(iterable $chunks): string
    {
        $content = '';
        foreach ($chunks as $chunk) {
            $content .= $chunk;
        }
        return $content;
    }
}
