<?php

namespace App\Support;

class MimeText
{
    /**
     * Decode RFC 2047 encoded words (for example =?UTF-8?B?...?=) to UTF-8.
     */
    public static function decode(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        if (str_contains($value, '=?')) {
            $decoded = function_exists('mb_decode_mimeheader')
                ? mb_decode_mimeheader($value)
                : (string) iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

            if ($decoded !== '') {
                $value = $decoded;
            }
        }

        return trim($value);
    }
}
