<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Exception;

final class StreamLineSizeLimitException extends \RuntimeException implements StreamExceptionInterface
{
    public function __construct(public readonly int $maxLineBytes)
    {
        parent::__construct('Stream line exceeds the byte limit.');
    }
}
