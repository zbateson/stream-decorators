<?php
/**
 * This file is part of the ZBateson\StreamDecorator project.
 *
 * @license http://opensource.org/licenses/bsd-license.php BSD
 */

namespace ZBateson\StreamDecorators;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use ZBateson\MbWrapper\MbWrapper;
use ZBateson\MbWrapper\UnsupportedCharsetException;

/**
 * GuzzleHttp\Psr7 stream decoder extension for charset conversion.
 *
 * @author Zaahid Bateson
 */
class CharsetStream implements StreamInterface
{
    use StreamDecoratorTrait;

    /**
     * @var MbWrapper the charset converter
     */
    protected readonly MbWrapper $converter;

    /**
     * @var int current read/write position
     */
    private int $position = 0;

    /**
     * @var string bytes read from the underlying stream that can't be converted
     *      yet, because the rest of a line or character hasn't been read
     */
    private string $rawBuffer = '';

    /**
     * @var string a buffer of converted characters in UTF-8
     */
    private string $buffer = '';

    /**
     * @var int position of the first unread byte in $buffer
     */
    private int $bufferOffset = 0;

    /**
     * @var int number of unread characters in $buffer
     */
    private int $bufferLength = 0;

    /**
     * @var ?int the size in bytes of a code unit of $streamCharset if it's a
     *      2 or 4 byte encoding (UTF-16, UTF-32, UCS-2, UCS-4 and their
     *      aliases), 1 otherwise, or null if it hasn't been determined yet
     */
    private ?int $unitSize = null;

    /**
     * @var bool true if 2 or 4 byte code units are little endian
     */
    private bool $littleEndian = false;

    /**
     * @var ?string the byte order mark the stream started with if
     *      $streamCharset uses it to determine the byte order (it's prepended
     *      to the blocks converted after the first one), or null if the start
     *      of the stream hasn't been looked at yet
     */
    private ?string $byteOrderMark = null;

    /**
     * @var bool true after the first block was converted
     */
    private bool $convertedFirst = false;

    /**
     * @param StreamInterface $stream Stream to decorate
     * @param string $streamCharset The underlying stream's charset
     * @param string $stringCharset The charset to encode strings to (or
     *        expected for write)
     */
    public function __construct(
        private readonly StreamInterface $stream,
        protected readonly string $streamCharset = 'ISO-8859-1',
        protected readonly string $stringCharset = 'UTF-8',
    ) {
        $this->converter = new MbWrapper();
    }

    /**
     * Overridden to return the position in the target encoding.
     */
    public function tell() : int
    {
        return $this->position;
    }

    /**
     * Returns null, getSize isn't supported
     *
     * @return null
     */
    public function getSize() : ?int
    {
        return null;
    }

    /**
     * Not supported.
     *
     * @param int $offset
     * @param int $whence
     * @throws RuntimeException
     */
    public function seek($offset, $whence = SEEK_SET) : never
    {
        throw new RuntimeException('Cannot seek a CharsetStream');
    }

    /**
     * Overridden to return false
     */
    public function isSeekable() : bool
    {
        return false;
    }

    /**
     * Returns true if $bytes is converted to a single line feed.
     */
    private function isLineFeed(string $bytes) : bool
    {
        try {
            return $this->converter->convert($bytes, $this->streamCharset, 'UTF-8') === "\n";
        } catch (UnsupportedCharsetException $e) {
            return false;
        }
    }

    /**
     * Determines if $streamCharset is a 2 or 4 byte encoding by converting to
     * it, so aliases like 'unicode' or 'csUnicode' are found as well.
     */
    private function getUnitSize() : int
    {
        if ($this->unitSize === null) {
            $this->unitSize = 1;
            try {
                $size = \strlen($this->converter->convert("\n\n", 'UTF-8', $this->streamCharset))
                    - \strlen($this->converter->convert("\n", 'UTF-8', $this->streamCharset));
            } catch (UnsupportedCharsetException $e) {
                // thrown again when the stream is converted
                return $this->unitSize;
            }
            if (($size === 2 || $size === 4) && !$this->isLineFeed("\n")) {
                $this->unitSize = $size;
                $this->littleEndian = $this->isLineFeed("\n" . \str_repeat("\0", $size - 1));
            }
        }
        return $this->unitSize;
    }

    /**
     * Looks for a byte order mark at the start of the stream, if the charset
     * uses it.
     */
    private function readByteOrderMark(int $size) : void
    {
        $this->byteOrderMark = '';
        $pad = \str_repeat("\0", $size - 2);
        $zeros = \str_repeat("\0", $size - 1);
        $marks = [["\xFF\xFE" . $pad, "\n" . $zeros, true], [$pad . "\xFE\xFF", $zeros . "\n", false]];
        foreach ($marks as [$mark, $lineFeed, $littleEndian]) {
            if (\str_starts_with($this->rawBuffer, $mark) && $this->isLineFeed($mark . $lineFeed)) {
                $this->byteOrderMark = $mark;
                $this->littleEndian = $littleEndian;
                return;
            }
        }
    }

    /**
     * Returns the number of bytes at the start of $this->rawBuffer that can be
     * converted without the bytes following them.
     *
     * For 2 and 4 byte encodings, that's any number of complete characters,
     * for UTF-8 everything up to an incomplete character at the end, and for
     * single-byte charsets everything.  In all other charsets, a line feed
     * can't be part of a multi-byte character, and charsets with a shift state
     * are back in their initial state after one.
     *
     * @param int $added The number of bytes last added to $this->rawBuffer
     */
    private function getConvertibleLength(int $added) : int
    {
        $total = \strlen($this->rawBuffer);
        $size = $this->getUnitSize();
        if ($size === 1) {
            $charset = \preg_replace('/[^A-Z0-9]+/', '', \strtoupper($this->streamCharset));
            if ($charset === 'UTF8') {
                $incomplete = '/(?:[\xC2-\xDF]|[\xE0-\xEF][\x80-\xBF]?|[\xF0-\xF4][\x80-\xBF]{0,2})$/D';
                return $total - (\preg_match($incomplete, \substr($this->rawBuffer, -3), $matches) ? \strlen($matches[0]) : 0);
            } elseif (\preg_match('/^(?:(?:US)?ASCII|ISO8859\d{1,2}|WINDOWS125[0-467]|KOI8[RU])$/', $charset)) {
                return $total;
            }
            $pos = \strrpos($this->rawBuffer, "\n", $total - $added);
            return ($pos === false) ? 0 : $pos + 1;
        }
        $length = $total - $total % 4;
        if ($length !== 0 && $this->byteOrderMark === null) {
            $this->readByteOrderMark($size);
        }
        if ($length !== 0 && $size === 2) {
            // don't separate a high surrogate from the low surrogate after it
            $high = \ord($this->rawBuffer[$length - ($this->littleEndian ? 1 : 2)]);
            return ($high >= 0xD8 && $high <= 0xDB) ? $length - 2 : $length;
        }
        return $length;
    }

    /**
     * Converts the first $length bytes of $this->rawBuffer and moves them to
     * $this->buffer.
     */
    private function convertRawBuffer(int $length) : void
    {
        $converted = $this->converter->convert(
            ($this->convertedFirst ? (string) $this->byteOrderMark : '') . \substr($this->rawBuffer, 0, $length),
            $this->streamCharset,
            'UTF-8'
        );
        $this->convertedFirst = true;
        $this->rawBuffer = \substr($this->rawBuffer, $length);
        $this->buffer = \substr($this->buffer, $this->bufferOffset) . $converted;
        $this->bufferOffset = 0;
        $this->bufferLength += $this->converter->getLength($converted, 'UTF-8');
    }

    /**
     * Reads from the underlying stream until $this->buffer contains a minimum
     * of $length unread characters, or the end of the stream is reached.
     */
    private function fillBuffer(int $length) : void
    {
        while ($this->bufferLength < $length) {
            $raw = $this->stream->read($length + 512);
            if ($raw === '') {
                if ($this->rawBuffer !== '') {
                    $this->convertRawBuffer(\strlen($this->rawBuffer));
                }
                return;
            }
            $this->rawBuffer .= $raw;
            $convertible = $this->getConvertibleLength(\strlen($raw));
            if ($convertible !== 0) {
                $this->convertRawBuffer($convertible);
            }
        }
    }

    /**
     * Returns true if the end of stream has been reached.
     */
    public function eof() : bool
    {
        return ($this->bufferLength === 0 && $this->rawBuffer === '' && $this->stream->eof());
    }

    /**
     * Reads up to $length decoded chars from the underlying stream and returns
     * them after converting to the target string charset.
     *
     * @param int $length
     */
    public function read($length) : string
    {
        // let Guzzle decide what to do.
        if ($length <= 0 || $this->eof()) {
            return $this->stream->read($length);
        }
        $this->fillBuffer($length);
        $numChars = \min([$this->bufferLength, $length]);
        // a character is at most 4 bytes long in UTF-8
        $bytes = \substr($this->buffer, $this->bufferOffset, $numChars * 4);
        $chars = $this->converter->getSubstr($bytes, 'UTF-8', 0, $numChars);

        $this->position += $numChars;
        $this->bufferOffset += \strlen($chars);
        $this->bufferLength -= $numChars;

        return $this->converter->convert($chars, 'UTF-8', $this->stringCharset);
    }

    /**
     * Writes the passed string to the underlying stream after converting it to
     * the target stream encoding.
     *
     * @param string $string
     * @return int the number of bytes written
     */
    public function write($string) : int
    {
        $converted = $this->converter->convert($string, $this->stringCharset, $this->streamCharset);
        $written = $this->converter->getLength($converted, $this->streamCharset);
        $this->position += $written;
        return $this->stream->write($converted);
    }
}
