<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use Componenta\Stdlib\Exception\StreamExceptionInterface;
use Componenta\Stdlib\Exception\StreamReadException;
use Componenta\Stdlib\Exception\StreamSizeLimitException;
use Componenta\Stdlib\StreamReadBlocks;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/** @internal Common PSR-7 binding for bounded blocks and narrow extent probes. */
trait PsrStreamReadBlocks
{
    /** @use StreamReadBlocks<StreamInterface> */
    use StreamReadBlocks;

    /**
     * @param StreamInterface $stream
     * @param positive-int $length
     * @return non-empty-string|null
     */
    private static function readBlock(mixed $stream, int $length): ?string
    {
        // State queries remain outside the transport read exception mapping.
        if ($stream->eof()) {
            return null;
        }
        try {
            $bytes = $stream->read($length);
        } catch (RuntimeException $error) {
            throw $error instanceof StreamExceptionInterface
                ? $error
                : new StreamReadException('Unable to read stream content.', previous: $error);
        }

        if (strlen($bytes) > $length) {
            throw new StreamReadException('Stream returned more bytes than requested.');
        }
        if ($bytes !== '') {
            return $bytes;
        }
        return self::emptyReadResult($stream);
    }

    private static function emptyReadResult(StreamInterface $stream): null
    {
        // An empty read can change EOF state. Observe it again, rather than
        // carrying the pre-read state into this validation.
        if (!$stream->eof()) {
            throw new StreamReadException('Stream read made no progress before EOF.');
        }
        return null;
    }

    private static function blockSizeLimitFailure(int $limit): StreamSizeLimitException
    {
        return new StreamSizeLimitException($limit);
    }
}
