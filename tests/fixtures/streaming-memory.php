<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Componenta\Stdlib\StreamReader;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Utils;

if (ini_set('memory_limit', '12M') === false) {
    throw new RuntimeException('Cannot set memory limit.');
}
$expected = 24 * 1024 * 1024;
$handle = fopen($argv[1], 'rb');
if ($handle === false) {
    throw new RuntimeException('Cannot open fixture.');
}
$source = Utils::streamFor($handle);
$stream = new NoSeekStream($source);
try {
    $method = $argv[2];
    $iterator = $method === 'chunks'
        ? StreamReader::readChunks($stream, 65536, $expected)
        : StreamReader::readLines($stream, $expected, 1024);
    $count = 0;
    $parts = 0;
    foreach ($iterator as $part) {
        $length = strlen($part);
        if ($length !== ($method === 'chunks' ? 65536 : 1024)) {
            throw new RuntimeException('Unexpected part length.');
        }
        $count += $length;
        $parts++;
    }
    if ($count !== $expected || $parts !== ($method === 'chunks' ? 384 : 24576)
        || memory_get_peak_usage(true) >= $expected || !$stream->isReadable()) {
        throw new RuntimeException('Streaming memory or ownership contract violated.');
    }
    echo "Bounded stream memory verified.\n";
} finally {
    $source->close();
}
