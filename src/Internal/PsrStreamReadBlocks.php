<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use Componenta\Stdlib\Exception\StreamSizeLimitException;
use Componenta\Stdlib\StreamReadBlocks;
use Psr\Http\Message\StreamInterface;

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
        return $stream->eof() ? null : StreamReadResult::read($stream, $length);
    }

    private static function blockSizeLimitFailure(int $limit): StreamSizeLimitException
    {
        return new StreamSizeLimitException($limit);
    }
}
