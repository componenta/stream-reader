<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use Componenta\Stdlib\Exception\StreamExceptionInterface;
use Componenta\Stdlib\Exception\StreamSeekException;
use Componenta\Stdlib\StreamReadOperations;
use Componenta\Stdlib\Exception\StreamSizeLimitException;
use Psr\Http\Message\StreamInterface;

/** @internal Resolve absolute stream positioning without trusting wrapped sizes. */
final class StreamReadExtent
{
    /** Position at a range start. False means a verified end was reached.
     *  @param non-negative-int $offset
     *  @throws StreamExceptionInterface
     */
    public static function positionRange(StreamInterface $stream, int $offset, int $integerBytes): bool
    {
        $size = self::size($stream, $integerBytes);
        if ($size !== null && $offset >= $size
            && ($integerBytes !== 4 || self::verifySize($stream, $size))) {
            self::seek($stream, $size);
            return false;
        }
        // Unrepresentable size metadata must not prevent a representable range.
        self::seek($stream, $offset);
        return true;
    }

    /** Position at the start of the requested tail, returning its available length.
     *  @param non-negative-int $length
     *  @return non-negative-int
     *  @throws StreamExceptionInterface
     */
    public static function positionTail(StreamInterface $stream, int $length, int $integerBytes): int
    {
        $size = self::size($stream, $integerBytes);
        if ($size === null) {
            self::seek($stream, 0, SEEK_END);
            $size = self::tell($stream);
        }
        if ($integerBytes === 4 && !self::verifySize($stream, $size)) {
            throw new StreamSeekException('Unable to verify reported stream length.');
        }
        $length = min($length, $size);
        self::seek($stream, $size - $length);
        return $length;
    }

    /** @return non-negative-int
     *  @throws StreamExceptionInterface
     */
    public static function tell(StreamInterface $stream): int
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

    public static function seekFailure(\RuntimeException $error): \RuntimeException
    {
        return $error instanceof StreamExceptionInterface
            ? $error
            : new StreamSeekException('Unable to position stream.', previous: $error);
    }

    /** @return non-negative-int|null */
    private static function size(StreamInterface $stream, int $integerBytes): ?int
    {
        try {
            $size = $stream->getSize();
        } catch (\OverflowException) {
            // An unrepresentable size is unknown, not an I/O failure for a range.
            return null;
        }
        if ($size !== null && $size < 0) {
            if ($integerBytes === 4) {
                return null;
            }
            throw new StreamSeekException('Stream returned a negative size.');
        }
        return $size;
    }

    /** A wrapped size may be positive on 32-bit PHP. Probe its last byte
     * and EOF without doing arithmetic beyond a representable offset.
     * @param non-negative-int $size
     */
    private static function verifySize(StreamInterface $stream, int $size): bool
    {
        return StreamReadOperations::matchesEnd(
            $size,
            static function (int $offset, int $limit) use ($stream): string {
                self::seek($stream, $offset);
                return StreamReadOperations::collect(StreamReadOperations::blocks(
                    static fn (int $length): ?string => StreamReadResult::readAvailable($stream, $length),
                    $limit,
                    $limit,
                    false,
                    static fn (int $maximum): StreamSizeLimitException => new StreamSizeLimitException($maximum),
                ));
            },
        );
    }
}
