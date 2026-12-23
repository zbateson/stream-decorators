<?php
/**
 * This file is part of the ZBateson\StreamDecorators project.
 *
 * @license http://opensource.org/licenses/bsd-license.php BSD
 */

namespace ZBateson\StreamDecorators;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * GuzzleHttp\Psr7 stream decoder decorator for quoted printable streams.
 *
 * @author Zaahid Bateson
 */
class QuotedPrintableStream implements StreamInterface
{
    use StreamDecoratorTrait;

    /**
     * @var int current read/write position
     */
    private int $position = 0;

    /**
     * @var string Last line of written text (used to maintain good line-breaks)
     */
    private string $lastLine = '';

    /**
     * @var string an incomplete escape sequence or soft line break at the end
     *      of the last block read from the underlying stream
     */
    private string $incomplete = '';

    /**
     * @var string decoded bytes that haven't been returned by read() yet
     */
    private string $buffer = '';

    /**
     * @var StreamInterface $stream
     * @phpstan-ignore-next-line
     */
    private readonly StreamInterface $stream;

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
        throw new RuntimeException('Cannot seek a QuotedPrintableStream');
    }

    /**
     * Overridden to return false
     */
    public function isSeekable() : bool
    {
        return false;
    }

    /**
     * Returns true if the end of stream has been reached.
     */
    public function eof() : bool
    {
        return ($this->buffer === '' && $this->incomplete === '' && $this->stream->eof());
    }

    /**
     * Reads up to $length bytes from the underlying stream, and appends the
     * decoded bytes to $this->buffer.
     *
     * If the bytes end with the beginning of an escape sequence or of a soft
     * line break, that part is kept to be decoded with the next block.
     *
     * @return bool false if there are no more bytes to read
     */
    private function readBlockIntoBuffer(int $length) : bool
    {
        $read = $this->stream->read($length);
        $block = $this->incomplete . $read;
        $this->incomplete = '';
        if ($read !== '' && \preg_match('/=(?:[0-9a-f]|[ \t]{0,76}\r?)$/iD', $block, $matches)) {
            $this->incomplete = $matches[0];
            $block = \substr($block, 0, -\strlen($matches[0]));
        }
        // quoted_printable_decode treats a remaining '=' at the end as a soft
        // line break, but it's literal if it isn't followed by a line ending
        $literal = ($read === '') ? '/=(?=[ \t]+$)/D' : '/=(?=[ \t]*$)/D';
        $block = \preg_replace($literal, '=3D', $block);
        $this->buffer .= \quoted_printable_decode($block);
        return ($read !== '');
    }

    /**
     * Reads up to $length decoded bytes from the underlying quoted-printable
     * encoded stream and returns them.
     *
     * @param int $length
     */
    public function read($length) : string
    {
        // let Guzzle decide what to do.
        if ($length <= 0 || $this->eof()) {
            return $this->stream->read($length);
        }
        while (($missing = $length - \strlen($this->buffer)) > 0) {
            if (!$this->readBlockIntoBuffer($missing)) {
                break;
            }
        }
        $bytes = \substr($this->buffer, 0, $length);
        $this->buffer = \substr($this->buffer, $length);
        $this->position += \strlen($bytes);
        return $bytes;
    }

    /**
     * Writes the passed string to the underlying stream after encoding it as
     * quoted-printable.
     *
     * Note that reading and writing to the same stream without rewinding is not
     * supported.
     *
     * @param string $string
     *
     * @return int the number of bytes written
     */
    public function write($string) : int
    {
        $encodedLine = \quoted_printable_encode($this->lastLine);
        $lineAndString = \rtrim(\quoted_printable_encode($this->lastLine . $string), "\r\n");
        $write = \substr($lineAndString, \strlen($encodedLine));
        $this->stream->write($write);
        $written = \strlen($string);
        $this->position += $written;

        $lpos = \strrpos($lineAndString, "\n");
        $lastLine = $lineAndString;
        if ($lpos !== false) {
            $lastLine = \substr($lineAndString, $lpos + 1);
        }
        $this->lastLine = \quoted_printable_decode($lastLine);
        return $written;
    }

    /**
     * Writes out a final CRLF if the current line isn't empty.
     */
    private function beforeClose() : void
    {
        if ($this->isWritable() && $this->lastLine !== '') {
            $this->stream->write("\r\n");
            $this->lastLine = '';
        }
    }

    /**
     * @inheritDoc
     */
    public function close() : void
    {
        $this->beforeClose();
        $this->stream->close();
    }

    /**
     * @inheritDoc
     */
    public function detach()
    {
        $this->beforeClose();
        $this->stream->detach();

        return null;
    }
}
