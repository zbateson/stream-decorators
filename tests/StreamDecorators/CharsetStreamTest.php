<?php

namespace ZBateson\StreamDecorators;

use GuzzleHttp\Psr7;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZBateson\MbWrapper\MbWrapper;

#[CoversClass(CharsetStream::class)]
#[Group('CharsetStream')]
class CharsetStreamTest extends TestCase
{
    /**
     * @var MbWrapper
     */
    private $converter;

    protected function SetUp() : void
    {
        $this->converter = new MbWrapper();
    }

    public function testRead() : void
    {
        $str = \str_repeat('هلا هلا شخبار بعد؟ شلون تبرمج؟', 50);

        $stream = Psr7\Utils::streamFor($this->converter->convert($str, 'UTF-8', 'UTF-32'));
        for ($i = 1; $i < \mb_strlen($str, 'UTF-8'); ++$i) {
            $stream->rewind();
            $csStream = new CharsetStream(new NonClosingStream($stream), 'UTF-32', 'UTF-8');
            for ($j = 0; $j < \mb_strlen($str, 'UTF-8'); $j += $i) {
                $char = $csStream->read($i);
                $this->assertSame(\mb_substr($str, $j, $i, 'UTF-8'), $char, "Read $j failed at $i step");
            }
            $this->assertSame(\mb_strlen($str, 'UTF-8'), $csStream->tell(), "Final tell failed with $i step");
        }
    }

    public function testReadContents() : void
    {
        $str = \str_repeat('هلا هلا شخبار بعد؟ شلون تبرمج؟', 50);

        for ($i = 0; $i < \mb_strlen($str); ++$i) {
            $substr = \mb_substr($str, 0, $i + 1, 'UTF-8');
            $stream = Psr7\Utils::streamFor($this->converter->convert($substr, 'UTF-8', 'UTF-16'));
            $csStream = new CharsetStream($stream, 'UTF-16', 'UTF-8');
            $this->assertSame($substr, $csStream->getContents());
        }
    }

    public function testReadToEof() : void
    {
        $str = \str_repeat('هلا هلا شخبار بعد؟ شلون تبرمج؟', 10);
        for ($i = 0; $i < \mb_strlen($str, 'UTF-8'); ++$i) {
            $substr = \mb_substr($str, $i, null, 'UTF-8');
            $stream = Psr7\Utils::streamFor($this->converter->convert($substr, 'UTF-8', 'WINDOWS-1256'));
            $csStream = new CharsetStream($stream, 'WINDOWS-1256', 'UTF-8');
            for ($j = 0; !$csStream->eof(); ++$j) {
                $read = $csStream->read(1);
                $this->assertSame(\mb_substr($substr, $j, 1, 'UTF-8'), $read, "Failed reading to EOF on substr $i iteration $j");
            }
        }
    }

    public function testReadUtf16LeToEof() : void
    {
        $str = \str_repeat('هلا هلا شخبار بعد؟ شلون تبرمج؟', 10);
        for ($i = 0; $i < \mb_strlen($str, 'UTF-8'); ++$i) {
            $substr = \mb_substr($str, $i, null, 'UTF-8');
            $stream = Psr7\Utils::streamFor($this->converter->convert($substr, 'UTF-8', 'UTF-16LE'));
            $csStream = new CharsetStream($stream, 'UTF-16LE', 'UTF-8');
            for ($j = 0; !$csStream->eof(); ++$j) {
                $read = $csStream->read(1);
                $this->assertSame(\mb_substr($substr, $j, 1, 'UTF-8'), $read, "Failed reading to EOF on substr $i iteration $j");
            }
        }
    }

    public function testReadToEmpty() : void
    {
        $str = \str_repeat('هلا هلا شخبار بعد؟ شلون تبرمج؟', 10);
        $stream = Psr7\Utils::streamFor($this->converter->convert($str, 'UTF-8', 'WINDOWS-1256'));
        $csStream = new CharsetStream($stream, 'WINDOWS-1256', 'UTF-8');
        $i = 0;
        while (($chr = $csStream->read(1)) !== '') {
            $this->assertSame(\mb_substr($str, $i++, 1, 'UTF-8'), $chr, "Failed reading to false on substr $i");
        }
    }

    public static function multiByteCharsetProvider() : array
    {
        $japanese = "日本語テキスト abc 漢字かな混じり文。\r\n";
        $korean = "한국어 텍스트 abc 가나다.\r\n";
        $chinese = "中文文本 abc 汉字测试。\r\n";
        $emoji = "a😀b日c😀😀";
        return [
            'utf-8' => ['UTF-8', $japanese],
            'utf-8 without line feeds' => ['UTF-8', $emoji],
            'iso-2022-jp' => ['ISO-2022-JP', $japanese],
            'euc-jp' => ['EUC-JP', $japanese],
            'shift_jis' => ['SJIS', $japanese],
            'gb18030' => ['GB18030', $chinese],
            'hz' => ['HZ', $chinese],
            'euc-kr' => ['EUC-KR', $korean],
            'cp949 (iconv)' => ['CP949', $korean],
            'utf-7' => ['UTF-7', $japanese],
            'utf-16' => ['UTF-16', $emoji],
            'utf-16le' => ['UTF-16LE', $emoji],
            'utf-32be' => ['UTF-32BE', $emoji],
        ];
    }

    #[DataProvider('multiByteCharsetProvider')]
    public function testReadMultiByteCharsetInChunks(string $charset, string $line) : void
    {
        $str = \str_repeat($line, 200);
        $encoded = $this->converter->convert($str, 'UTF-8', $charset);
        foreach ([1, 7, 100, 1000, 8192] as $length) {
            $csStream = new CharsetStream(Psr7\Utils::streamFor($encoded), $charset, 'UTF-8');
            $read = '';
            while (!$csStream->eof()) {
                $chars = $csStream->read($length);
                $this->assertLessThanOrEqual($length, \mb_strlen($chars, 'UTF-8'));
                $read .= $chars;
            }
            $this->assertSame($str, $read, "Reading $charset failed with a length of $length");
            $this->assertSame(\mb_strlen($str, 'UTF-8'), $csStream->tell());
        }
    }

    public function testReadUtf16WithByteOrderMarkInChunks() : void
    {
        $str = \str_repeat('a😀b日c😀😀', 200);
        foreach (['UTF-16LE' => "\xFF\xFE", 'UTF-16BE' => "\xFE\xFF"] as $charset => $bom) {
            $encoded = $bom . $this->converter->convert($str, 'UTF-8', $charset);
            $csStream = new CharsetStream(Psr7\Utils::streamFor($encoded), 'UTF-16', 'UTF-8');
            $read = '';
            while (!$csStream->eof()) {
                $read .= $csStream->read(100);
            }
            $this->assertSame($str, $read, "Reading $charset with a byte order mark failed");
        }
    }

    public function testReadUtf16AliasesAndLongLinesInChunks() : void
    {
        // 0x0A is part of some of these characters in UTF-16
        $str = \str_repeat("a\u{4E0A}\u{010A}\n\u{0A0A}b", 400);
        foreach (['unicode', 'csUnicode', 'UnicodeLittle', 'UnicodeBig', 'UTF-8', 'ISO-8859-1'] as $charset) {
            $expected = ($charset === 'ISO-8859-1') ? \str_repeat("a\u{E9}b", 2000) : $str;
            $encoded = $this->converter->convert($expected, 'UTF-8', $charset);
            foreach ([1, 100, 8192] as $length) {
                $csStream = new CharsetStream(Psr7\Utils::streamFor($encoded), $charset, 'UTF-8');
                $read = '';
                while (!$csStream->eof()) {
                    $read .= $csStream->read($length);
                }
                $this->assertSame($expected, $read, "Reading $charset failed with a length of $length");
            }
        }
    }

    public function testGetSize() : void
    {
        $str = 'Sweetest little pie';
        $stream = Psr7\Utils::streamFor($this->converter->convert($str, 'UTF-8', 'UTF-16'));
        $csStream = new CharsetStream($stream, 'UTF-16', 'UTF-8');
        $this->assertNull($csStream->getSize());
    }

    public function testTell() : void
    {
        $str = 'é J\'interdis aux marchands de vanter trop leur marchandises. Car '
            . 'ils se font vite pédagogues et t\'enseignent comme but ce qui '
            . 'n\'est par essence qu\'un moyen, et te trompant ainsi sur la '
            . 'route à suivre les voilà bientôt qui te dégradent, car si leur '
            . 'musique est vulgaire ils te fabriquent pour te la vendre une âme '
            . 'vulgaire.é';
        $stream = Psr7\Utils::streamFor($str);

        for ($i = 1; $i < \strlen($str); ++$i) {
            $stream->rewind();
            $csStream = new CharsetStream(new NonClosingStream($stream));
            for ($j = 0; $j < \strlen($str); $j += $i) {
                $this->assertSame($j, $csStream->tell(), "Tell at $j failed with $i step");
                $csStream->read($i);
            }
            $this->assertSame(\strlen($str), $csStream->tell(), "Final tell failed with $i step");
        }
    }

    public function testSeekUnsopported() : void
    {
        $stream = Psr7\Utils::streamFor('Sweetest little pie');
        $test = new CharsetStream($stream);
        $this->assertFalse($test->isSeekable());
        $exceptionThrown = false;
        try {
            $test->seek(0);
        } catch (RuntimeException $exc) {
            $exceptionThrown = true;
        }
        $this->assertTrue($exceptionThrown);
    }

    public function testWrite() : void
    {
        $str = \str_repeat('هلا هلا شخبار بعد؟ شلون تبرمج؟', 10);
        for ($i = 1; $i < \mb_strlen($str); ++$i) {
            $stream = Psr7\Utils::streamFor(\fopen('php://temp', 'r+'));
            $oStream = new CharsetStream(new NonClosingStream($stream), 'UTF-32', 'UTF-8');
            for ($j = 0; $j < \mb_strlen($str, 'UTF-8'); $j += $i) {
                $oStream->write(\mb_substr($str, $j, $i, 'UTF-8'));
            }
            $stream->rewind();

            $iStream = new CharsetStream(new NonClosingStream($stream), 'UTF-32', 'UTF-8');
            $this->assertSame($str, $iStream->getContents());

            $stream->rewind();
            $streamContents = $stream->getContents();
            $this->assertNotEquals($str, $streamContents);
            $this->assertGreaterThan(\strlen($str), \strlen($streamContents));
            $this->assertSame($str, $this->converter->convert($streamContents, 'UTF-32', 'UTF-8'));
        }
    }
}
