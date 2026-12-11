<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use Psr\Http\Message\StreamInterface;
use Componenta\Stdlib\Exception\StreamExceptionInterface;
use Componenta\Stdlib\Exception\StreamReadException;
use RuntimeException;

/** @internal Shared validation for a single PSR-7 read. The caller owns positioning and exception translation. */
final class StreamReadResult
{
    /** @param positive-int $length
     *  @return non-empty-string|null
     *  @throws StreamExceptionInterface
     */
    public static function readAvailable(StreamInterface $stream, int $length): ?string
    {
        return $stream->eof() ? null : self::read($stream, $length);
    }

    /** @param positive-int $length
     *  @return non-empty-string|null
     *  @throws StreamExceptionInterface
     */
    public static function read(StreamInterface $stream, int $length): ?string
    {
        try {
            $bytes = $stream->read($length);
        } catch (RuntimeException $error) {
            throw $error instanceof StreamExceptionInterface
                ? $error
                : new StreamReadException('Unable to read stream content.', previous: $error);
        }

        return self::validate($stream, $bytes, $length, StreamReadException::class);
    }

    /**
     * @param positive-int $requestedBytes
     * @param class-string<RuntimeException> $failure
     * @return non-empty-string|null Returns null if the empty read established EOF.
     */
    public static function validate(
        StreamInterface $stream,
        string $bytes,
        int $requestedBytes,
        string $failure = RuntimeException::class,
    ): ?string {
        if (strlen($bytes) > $requestedBytes) {
            throw new $failure('Stream returned more bytes than requested.');
        }
        if ($bytes !== '') {
            return $bytes;
        }

        if (!$stream->eof()) {
            throw new $failure('Stream read made no progress before EOF.');
        }

        return null;
    }
}
