<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Exception;

final class StreamSizeLimitException extends \RuntimeException implements StreamExceptionInterface
{
    public function __construct(public readonly int $maxBytes)
    {
        parent::__construct('Stream exceeds the byte limit.');
    }
}
