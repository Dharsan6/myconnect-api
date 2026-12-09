<?php

namespace App\Support;

class PhoneMasker
{
    /**
     * Mask an E.164 phone number for telecaller UI display (e.g. "+91 98••• ••210").
     */
    public static function mask(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $trimmed = trim($phone);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^\+91(\d{10})$/', $trimmed, $matches) === 1) {
            $subscriber = $matches[1];

            return sprintf(
                '+91 %s••• ••%s',
                substr($subscriber, 0, 2),
                substr($subscriber, -3),
            );
        }

        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
        $length = strlen($digits);

        if ($length <= 4) {
            return str_repeat('•', max(1, $length));
        }

        $prefix = str_starts_with($trimmed, '+') ? '+' : '';
        $leading = substr($digits, 0, min(4, $length - 3));
        $trailing = substr($digits, -3);

        return "{$prefix}{$leading}••• ••{$trailing}";
    }
}
