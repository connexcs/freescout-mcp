<?php

namespace Modules\McpServer\Tests\Unit;

use Modules\McpServer\Support\ThreadBodyText;
use PHPUnit\Framework\TestCase;

final class ThreadBodyTextTest extends TestCase
{
    public function testPreservesSuccessfulConversion(): void
    {
        $warnings = [];
        $result = ThreadBodyText::convert('<b>HTML</b>', function () { return 'Converted text'; }, 42, function (array $context) use (&$warnings) { $warnings[] = $context; });
        self::assertSame(['body' => 'Converted text', 'body_fallback' => false], $result);
        self::assertSame([], $warnings);
    }

    public function testFallsBackOnThrowableAndLogsOnlyIdAndType(): void
    {
        $warnings = [];
        $result = ThreadBodyText::convert('<p>Hello &amp; goodbye</p><div>Next<br>line</div>', function () {
            throw new \Error('Private email content');
        }, 42, function (array $context) use (&$warnings) { $warnings[] = $context; });
        self::assertSame("Hello & goodbye\nNext\nline\n", $result['body']);
        self::assertTrue($result['body_fallback']);
        self::assertSame([['thread_id' => 42, 'exception_type' => \Error::class]], $warnings);
    }

    public function testFallsBackWhenConverterReturnsNullButAcceptsEmptyText(): void
    {
        $result = ThreadBodyText::convert('<b>Original</b>', function () { return null; }, 1, function () {});
        self::assertSame(['body' => 'Original', 'body_fallback' => true], $result);
        $empty = ThreadBodyText::convert('', function () { return ''; }, 1, function () {});
        self::assertSame(['body' => '', 'body_fallback' => false], $empty);
    }

    public function testLoggerFailureDoesNotPreventFallback(): void
    {
        $result = ThreadBodyText::convert('<b>Original</b>', function () { throw new \RuntimeException(); }, 1, function () { throw new \RuntimeException(); });
        self::assertSame(['body' => 'Original', 'body_fallback' => true], $result);
    }

    public function testFallbackPreservesOutlookBreaksWithAttributesAndClosingWhitespace(): void
    {
        $result = ThreadBodyText::convert('<p>First<br style="mso-special-character:line-break">Second<BR class="break" />Third</p ><div>Fourth</div >', function () { throw new \RuntimeException(); }, 1, function () {});
        self::assertSame("First\nSecond\nThird\nFourth\n", $result['body']);
    }

    public function testInvalidUtf8CanBeEncodedInBothPaths(): void
    {
        foreach ([false, true] as $fail) {
            $result = ThreadBodyText::convert("<p>Hello \xFF world &eacute;</p>", function () use ($fail) {
                if ($fail) { throw new \RuntimeException(); }
                return "Hello \xC3\x28 world";
            }, 1, function () {});
            self::assertTrue(mb_check_encoding($result['body'], 'UTF-8'));
            self::assertStringContainsString('Hello', $result['body']);
            self::assertIsString(json_encode($result, JSON_THROW_ON_ERROR));
        }
    }

    public function testLargeMalformedOutlookEmailCanUseFallback(): void
    {
        $html = '<!--[if mso]><xml>Outlook</xml><![endif]--><div class="WordSection1">'.str_repeat('<p class="MsoNormal"><span>Quoted &amp; text<br></span></p>', 10000).'<div><span>Unclosed';
        $result = ThreadBodyText::convert($html, function () { throw new \RuntimeException('Conversion failed'); }, 1, function () {});
        self::assertTrue($result['body_fallback']);
        self::assertStringStartsWith("Quoted & text\n", $result['body']);
        self::assertSame(50000, mb_strlen($result['body'], 'UTF-8'));
        self::assertIsString(json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testBothPathsTruncateAtCharacterBoundary(): void
    {
        $text = str_repeat('é', 50001);
        foreach ([false, true] as $fail) {
            $result = ThreadBodyText::convert('<p>'.$text.'</p>', function () use ($fail, $text) {
                if ($fail) { throw new \RuntimeException(); }
                return $text;
            }, 1, function () {});
            self::assertSame(str_repeat('é', 50000), $result['body']);
            self::assertIsString(json_encode($result, JSON_THROW_ON_ERROR));
        }
    }
}
