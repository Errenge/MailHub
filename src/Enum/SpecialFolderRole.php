<?php

declare(strict_types=1);

namespace App\Enum;

enum SpecialFolderRole: string
{
    case Inbox = 'inbox';
    case Sent = 'sent';
    case Drafts = 'drafts';
    case Trash = 'trash';
    case Archive = 'archive';
    case Spam = 'spam';
    case Other = 'other';

    /**
     * Detect the role from RFC 6154 SPECIAL-USE flags with a name-based fallback.
     *
     * @param list<string> $flags
     */
    public static function detect(array $flags, string $path): self
    {
        $normalizedFlags = array_map(static fn (string $flag): string => strtolower($flag), $flags);

        $flagMap = [
            '\inbox' => self::Inbox,
            '\sent' => self::Sent,
            '\drafts' => self::Drafts,
            '\trash' => self::Trash,
            '\archive' => self::Archive,
            '\junk' => self::Spam,
        ];

        foreach ($flagMap as $flag => $role) {
            if (\in_array($flag, $normalizedFlags, true)) {
                return $role;
            }
        }

        $segments = preg_split('#[./\\\\]#', trim($path, './\\')) ?: [];
        $leaf = strtolower(trim((string) end($segments)));

        return match ($leaf) {
            'inbox' => self::Inbox,
            'sent', 'sent items', 'sent messages', 'sent mail', 'gesendet', 'gesendete elemente' => self::Sent,
            'drafts', 'draft', 'entwürfe', 'entwurf' => self::Drafts,
            'trash', 'deleted items', 'deleted messages', 'bin', 'papierkorb', 'gelöschte elemente' => self::Trash,
            'archive', 'archiv', 'archives' => self::Archive,
            'spam', 'junk', 'junk e-mail', 'bulk mail' => self::Spam,
            default => self::Other,
        };
    }
}
