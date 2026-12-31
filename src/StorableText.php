<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WebhooksDb;

/**
 * What the database behind the connection can hold in a text column.
 *
 * @internal
 */
final readonly class StorableText
{
    /** What a `text` column of MySQL and MariaDB holds. */
    private const int MYSQL_TEXT_BYTES = 65_535;

    public function __construct(
        private string $driver,
    ) {}

    /**
     * PostgreSQL has no NUL byte in a text value, and libpq takes a parameter
     * as a C string: what follows the byte would be dropped without an error,
     * and an id or a nonce would become another one.
     *
     * @throws \InvalidArgumentException when a value has a NUL byte and the database is PostgreSQL
     */
    public function refuseNul(string ...$values): void
    {
        if ($this->driver !== 'pgsql') {
            return;
        }

        foreach ($values as $value) {
            if (str_contains($value, "\0")) {
                throw new \InvalidArgumentException('PostgreSQL cannot hold a NUL byte in a text value');
            }
        }
    }

    /**
     * An error text made to fit its column. It often quotes what the receiver
     * answered, and refusing it would refuse the outcome: the attempt would
     * never count and the webhook go out for ever.
     */
    public function repair(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        return match ($this->driver) {
            'mysql' => $this->cut($this->validUtf8($text), self::MYSQL_TEXT_BYTES),
            'pgsql' => str_replace("\0", "\u{FFFD}", $this->validUtf8($text)),
            default => $text,
        };
    }

    /**
     * Every invalid sequence replaced with U+FFFD; valid text comes back as is.
     */
    private function validUtf8(string $text): string
    {
        return htmlspecialchars_decode(htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);
    }

    /**
     * At most $bytes bytes, never ending inside a character.
     */
    private function cut(string $text, int $bytes): string
    {
        // what is left of a character cut in half is dropped
        return htmlspecialchars_decode(
            htmlspecialchars(substr($text, 0, $bytes), ENT_NOQUOTES | ENT_IGNORE, 'UTF-8'),
            ENT_NOQUOTES,
        );
    }
}
