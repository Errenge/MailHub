<?php

declare(strict_types=1);

namespace App\Service\Attachment;

/**
 * Cleans attachment filenames for storage/display and builds safe
 * Content-Disposition values (no CR/LF, quotes, path separators or invalid
 * ASCII fallbacks).
 */
final readonly class AttachmentFilenameSanitizer
{
    public function sanitize(?string $filename, string $fallback = 'anhang'): string
    {
        if (null === $filename) {
            return $fallback;
        }

        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $filename) ?? '';
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        $name = str_replace(['/', '\\', '"'], '', $name);
        $name = preg_replace('/\s+/u', ' ', $name) ?? '';
        $name = trim($name, " .\t");

        if ('' === $name || '.' === $name || '..' === $name) {
            return $fallback;
        }

        if (mb_strlen($name) > 200) {
            $extension = pathinfo($name, \PATHINFO_EXTENSION);
            $maxBaseLength = 200 - ('' !== $extension ? mb_strlen($extension) + 1 : 0);
            $base = mb_substr($name, 0, max(1, $maxBaseLength));
            $name = '' !== $extension ? $base.'.'.$extension : $base;
        }

        return $name;
    }

    public function asciiFallback(?string $filename, string $fallback = 'anhang'): string
    {
        $sanitized = $this->sanitize($filename, $fallback);
        $extension = pathinfo($sanitized, \PATHINFO_EXTENSION);
        $baseName = pathinfo($sanitized, \PATHINFO_FILENAME);
        $asciiBase = $this->toAscii($baseName);

        if ('' === $asciiBase) {
            $asciiBase = $fallback;
        }

        if (1 === preg_match('/^[A-Za-z0-9]{1,10}$/', $extension)) {
            return $asciiBase.'.'.$extension;
        }

        return $asciiBase;
    }

    private function toAscii(string $value): string
    {
        $ascii = \function_exists('transliterator_transliterate')
            ? transliterator_transliterate('Any-Latin; Latin-ASCII', $value)
            : $value;
        $ascii = \is_string($ascii) ? $ascii : $value;
        $ascii = preg_replace('/[^\x20-\x7E]/', '', $ascii) ?? '';
        $ascii = str_replace(['/', '\\', '%', '"'], '', $ascii);

        return trim($ascii, " .\t");
    }
}
