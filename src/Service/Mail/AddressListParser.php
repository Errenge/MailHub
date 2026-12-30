<?php

declare(strict_types=1);

namespace App\Service\Mail;

/**
 * Splits comma/semicolon/newline separated address input while respecting
 * quoted display names (e.g. "Doe, John" <john@example.com>) and angle brackets.
 */
final readonly class AddressListParser
{
    /**
     * @return list<string>
     */
    public function parse(string $input): array
    {
        $items = [];
        $current = '';
        $inQuotes = false;
        $inAngleBrackets = false;
        $escaped = false;
        $length = \strlen($input);

        for ($index = 0; $index < $length; ++$index) {
            $character = $input[$index];

            if ($escaped) {
                $current .= $character;
                $escaped = false;
                continue;
            }

            if ($inQuotes) {
                $current .= $character;

                if ('\\' === $character) {
                    $escaped = true;
                } elseif ('"' === $character) {
                    $inQuotes = false;
                }

                continue;
            }

            if ('"' === $character) {
                $inQuotes = true;
                $current .= $character;
                continue;
            }

            if ('<' === $character) {
                $inAngleBrackets = true;
                $current .= $character;
                continue;
            }

            if ('>' === $character) {
                $inAngleBrackets = false;
                $current .= $character;
                continue;
            }

            if (!$inAngleBrackets && (',' === $character || ';' === $character || "\n" === $character || "\r" === $character)) {
                $trimmed = trim($current);

                if ('' !== $trimmed) {
                    $items[] = $trimmed;
                }

                $current = '';
                continue;
            }

            $current .= $character;
        }

        $trimmed = trim($current);

        if ('' !== $trimmed) {
            $items[] = $trimmed;
        }

        return $items;
    }
}
