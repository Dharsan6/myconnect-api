<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

class OpaqueCursor
{
    /**
     * Encode cursor payload into a URL-safe opaque token.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function encode(array $payload): string
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * Decode and validate an opaque cursor token.
     *
     * @param  list<string>  $requiredKeys
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function decode(string $cursor, array $requiredKeys): array
    {
        $padded = strtr($cursor, '-_', '+/');
        $remainder = strlen($padded) % 4;
        if ($remainder > 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);
        if ($decoded === false) {
            self::invalidCursor();
        }

        $payload = json_decode($decoded, true);
        if (! is_array($payload)) {
            self::invalidCursor();
        }

        foreach ($requiredKeys as $key) {
            if (! array_key_exists($key, $payload)) {
                self::invalidCursor();
            }
        }

        return $payload;
    }

    /**
     * @throws ValidationException
     */
    private static function invalidCursor(): never
    {
        throw ValidationException::withMessages([
            'cursor' => ['The cursor parameter is invalid.'],
        ]);
    }
}
