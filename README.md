# Componenta Stream Reader

[Русский](README.ru.md)

Bounded, binary-safe reads from caller-owned PSR-7 streams. No stream implementation, DI container, or filesystem package is required at runtime.

## Installation

```sh
composer require componenta/stream-reader:^1.2
```

Requires PHP 8.4+ within PHP 8.x, `psr/http-message` 2.x and `componenta/resource-stream-reader` 2.x.

## Quick start

```php
use Componenta\Stdlib\StreamReader;
use Componenta\Stdlib\StreamReadMode;

$bytes = StreamReader::read($stream, maxBytes: 1048576);
$prefix = StreamReader::readPrefix($stream, 8192);
$range = StreamReader::readRange($stream, 128, 64);
$tail = StreamReader::readTail($stream, 4096);

foreach (StreamReader::readChunks($stream, mode: StreamReadMode::Consume) as $chunk) {
    // Process incrementally.
}
```

## `StreamReadMode`

The shared enum is supplied by [componenta/resource-stream-reader](https://github.com/componenta/resource-stream-reader).

| Case | Sequential operations | Range and tail |
| --- | --- | --- |
| `Auto` (default) | Seekable: read from start and restore original position. Otherwise consume from current position. | Require seeking; restore position. |
| `PreservePosition` | Require seeking; read from start and restore original position. | Require seeking; restore position. |
| `Consume` | Read from current position, without repositioning or restoring. | Require seeking; position absolutely, leave cursor after the read. |

The caller owns the stream. The reader never calls `close()`, `detach()` or `__toString()`. It does not perform locking or impose I/O timeouts.

## [`StreamReader`](src/StreamReader.php)

### `read()`

`read(StreamInterface $stream, ?int $maxBytes = null, StreamReadMode $mode = StreamReadMode::Auto): string`

Reads all remaining bytes according to the selected mode. When a limit is supplied, exceeding it fails rather than returning truncated content.

| Argument | Description |
| --- | --- |
| `$stream` | Readable PSR-7 stream. |
| `$maxBytes` | Optional nonnegative total byte limit. `null` means no explicit limit. |
| `$mode` | Position policy. |

**Returns:** Complete binary string; empty at EOF.

**Exceptions:** `InvalidArgumentException` for negative limits; `StreamExceptionInterface` for read, positioning, limit or restoration failures.

### `readPrefix()`

`readPrefix(StreamInterface $stream, int $maxBytes, StreamReadMode $mode = StreamReadMode::Auto): string`

Reads at most the requested bytes from the mode-selected position. A longer stream is permitted. No extra byte is requested to test for overflow.

| Argument | Description |
| --- | --- |
| `$stream` | Readable PSR-7 stream. |
| `$maxBytes` | Maximum returned bytes, nonnegative. |
| `$mode` | Position policy. |

**Returns:** Binary prefix, possibly shorter at EOF.

**Exceptions:** `InvalidArgumentException` for a negative limit; `StreamExceptionInterface` for read, positioning or restoration failures.

### `readRange()`

`readRange(StreamInterface $stream, int $offset, int $length, StreamReadMode $mode = StreamReadMode::Auto): string`

Reads an absolute zero-based byte range. Requires a seekable stream in every mode. If size is known, an offset at or beyond that size returns an empty string and positions at the reported end in Consume mode. Otherwise the underlying seek operation determines whether the offset is supported. Zero length still validates and positions the stream.

| Argument | Description |
| --- | --- |
| `$stream` | Readable, seekable PSR-7 stream. |
| `$offset` | Nonnegative absolute byte offset. |
| `$length` | Nonnegative maximum returned length. |
| `$mode` | Position policy. |

**Returns:** At most `$length` bytes.

**Exceptions:** `InvalidArgumentException` for negative offset/length; `StreamExceptionInterface` for read, positioning or restoration failures.

### `readTail()`

`readTail(StreamInterface $stream, int $length, StreamReadMode $mode = StreamReadMode::Auto): string`

Reads the last requested bytes using `getSize()`, or seeks to the end and calls `tell()` when size is unknown. The stream must support the required seek operations. A zero length positions at the end in Consume mode. Concurrent changes or inaccurate size metadata can affect results.

| Argument | Description |
| --- | --- |
| `$stream` | Readable, seekable PSR-7 stream. |
| `$length` | Nonnegative maximum returned length. |
| `$mode` | Position policy. |

**Returns:** At most `$length` bytes in original order.

**Exceptions:** `InvalidArgumentException` for negative length; `StreamExceptionInterface` for read, positioning or restoration failures.

### `readChunks()`

`readChunks(StreamInterface $stream, int $chunkSize = 65536, ?int $maxBytes = null, StreamReadMode $mode = StreamReadMode::Auto): Generator`

Lazily reads the stream as nonempty binary chunks. All but the final chunk have exactly the specified size. Native read requests are at most 64 KiB; short reads are accumulated without changing logical boundaries. Empty streams yield nothing.

| Argument | Description |
| --- | --- |
| `$stream` | Readable PSR-7 stream. |
| `$chunkSize` | Positive logical chunk size in bytes. |
| `$maxBytes` | Optional nonnegative total byte limit. |
| `$mode` | Position policy. |

**Returns:** One-shot `Generator<int, string, mixed, void>` with zero-based consecutive keys.

**Exceptions:** `InvalidArgumentException` at call time for invalid numbers; `StreamExceptionInterface` during iteration.

### `readLines()`

`readLines(StreamInterface $stream, ?int $maxBytes = null, ?int $maxLineBytes = null, StreamReadMode $mode = StreamReadMode::Auto): Generator`

Lazily reads LF-delimited binary lines. LF and CRLF terminators are retained, lone CR is data, no encoding conversion or BOM removal occurs. A trailing LF does not create an extra empty line. The final unterminated line is returned as-is.

| Argument | Description |
| --- | --- |
| `$stream` | Readable PSR-7 stream. |
| `$maxBytes` | Optional nonnegative total byte limit. |
| `$maxLineBytes` | Optional nonnegative limit for one line including its terminator. |
| `$mode` | Position policy. |

**Returns:** One-shot `Generator<int, string, mixed, void>` with zero-based consecutive keys.

**Exceptions:** `InvalidArgumentException` at call time for negative limits; `StreamExceptionInterface` during iteration, including `StreamLineSizeLimitException`.

## Ownership, limits and lazy operations

Numeric arguments are validated immediately. Lazy operations inspect and position the stream on first iteration. Position restoration occurs when iteration finishes, fails or the generator is destroyed. A retained suspended generator after `break` still owns the temporary cursor position. Do not use or mutate the same stream concurrently while it is being iterated. Separate stream objects can be iterated independently.

Sequential full reads enforce limits on actual bytes without trusting `getSize()`. At an exact limit, the reader may consume one extra byte to distinguish EOF from oversize. For nonseekable or Consume modes, this probe cannot be undone. Prefix/range/tail operations do not probe past their requested length. Chunk reads do not request bytes beyond the current logical chunk, except the explicit total-limit probe. Line reads process each available short read immediately, without waiting for a 64 KiB logical block. They may read ahead within one read request; stopping early in Consume or nonseekable mode may leave the cursor beyond the last yielded line.

Partial items may already have been yielded before a later failure. Full reads accumulate content; lazy reads require memory for one logical chunk or the longest line plus internal buffers, provided callers do not retain the results. Set explicit limits for untrusted streams. A stream that returns no bytes without EOF, or more bytes than requested, fails rather than looping indefinitely. The reader does not retry asynchronous/nonblocking reads.

## Exceptions

| Exception | Meaning |
| --- | --- |
| `StreamExceptionInterface` | Common contract for expected reader failures. |
| `StreamReadException` | Unreadable stream, read failure or invalid read progress. |
| `StreamSeekException` | Required positioning unsupported or failed, invalid reported position/size. |
| `StreamSizeLimitException` | Complete read exceeds total byte limit; exposes `$maxBytes`. |
| `StreamLineSizeLimitException` | Line exceeds limit; exposes `$maxLineBytes`. |
| `StreamPositionRestoreException` | Original position could not be restored. |

Expected `RuntimeException` from PSR-7 `read`, `tell`, `rewind` and `seek` is classified with its original cause. Already classified reader errors are preserved. Unexpected implementation defects, including state-query failures, propagate unchanged if restoration succeeds. A restoration failure retains its native cause in `getPrevious()` and the earlier throwable (if any) in `readFailure`. Never assume a stream's cursor is valid after restoration failure.

### Adaptive bounded prefix

`readAdaptivePrefix(StreamInterface $stream, int $probeBytes, int $maxBytes, callable $requiresMore, StreamReadMode $mode = StreamReadMode::Auto): string` reads at most `maxBytes`. The positive probe size must not exceed the budget. The callback receives each complete prefix while further bytes are allowed; `true` extends to the budget, `false` stops, and an integer requests a strictly greater total prefix length within the budget. Short reads are coalesced, and a short probe at EOF is returned without invoking the callback. The callback must not alter or close the source; it runs synchronously. Its exceptions propagate unchanged unless restoration fails, in which case both failures are retained. The usual stream mode and ownership guarantees apply to the entire operation, not separately to the read stages. The existing readPrefix contract is unchanged.

Changes the callback makes to its argument do not affect the bytes delivered at later stages or returned to the caller. The callback must return a `bool` or `int`. Any other result raises `InvalidArgumentException` without reading a further stage. Cursor restoration follows the selected read mode.

On 32-bit PHP, a stream's reported size may wrap to a nonnegative integer. A range uses absolute seeking when size metadata is unrepresentable and verifies the reported boundary before clamping on narrow platforms. Tail reads verify the narrow reported end before using it. These checks may read up to two bytes at the reported boundary; Consume mode can move the cursor during verification. A false or unverifiable tail boundary fails with an expected reader exception. An `OverflowException` from PSR-7 `getSize()` is treated as unknown size, not as a failure of a representable absolute range.
