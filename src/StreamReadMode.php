<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

enum StreamReadMode
{
    /** Seekable: read from start and restore. Otherwise consume from current position. */
    case Auto;
    /** Require seeking; restore the original position on completion or failure. */
    case PreservePosition;
    /** Sequential reads start at the current position and never restore it. */
    case Consume;
}
