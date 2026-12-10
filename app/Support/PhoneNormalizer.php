<?php

namespace App\Support;

class PhoneNormalizer
{
    /**
     * Normalize a raw phone string into strict E.164 format (`+[1-9][0-9]{6,14}`),
     * or return null if invalid/unparseable.
     */
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $compact = preg_replace('/[\s\-\(\)]+/', '', trim($raw));
        if ($compact === null || $compact === '') {
            return null;
        }

        if (str_starts_with($compact, '00')) {
            $compact = '+'.substr($compact, 2);
        } elseif (! str_starts_with($compact, '+') && preg_match('/^[1-9]\d{6,14}$/', $compact) === 1) {
            $compact = '+'.$compact;
        }

        return self::isValidE164($compact) ? $compact : null;
    }

    public static function isValidE164(?string $value): bool
    {
        return $value !== null && preg_match('/^\+[1-9]\d{6,14}$/', $value) === 1;
    }

    public static function toRestDigits(?string $raw): ?string
    {
        $e164 = self::normalize($raw);

        return $e164 !== null ? ltrim($e164, '+') : null;
    }
}
