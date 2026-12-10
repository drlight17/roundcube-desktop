<?php

namespace Tests\Unit;

use App\Support\MimeText;
use PHPUnit\Framework\TestCase;

class MimeTextTest extends TestCase
{
    public function test_encoded_russian_words_are_decoded_to_utf8(): void
    {
        $this->assertSame('Привет мир', MimeText::decode('=?UTF-8?B?0J/RgNC40LLQtdGCINC80LjRgA==?='));
    }

    public function test_plain_text_is_returned_trimmed(): void
    {
        $this->assertSame('Hello', MimeText::decode('  Hello  '));
    }

    public function test_empty_values_are_empty_strings(): void
    {
        $this->assertSame('', MimeText::decode(null));
        $this->assertSame('', MimeText::decode(''));
    }
}
