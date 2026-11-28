<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Exception;

/** The original position could not be restored; the stream remains caller-owned. */
final class StreamPositionRestoreException extends \RuntimeException implements StreamExceptionInterface
{
    public function __construct(\Throwable $restorationFailure, public readonly ?\Throwable $readFailure = null)
    {
        parent::__construct(
            $readFailure === null
                ? 'Unable to restore the stream position.'
                : 'Unable to read stream content and restore its original position.',
            previous: $restorationFailure,
        );
    }
}
