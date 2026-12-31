<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WebhooksDb\Tests;

use Rasuvaeff\Yii3WebhooksDb\StorableText;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(StorableText::class)]
final class StorableTextTest
{
    #[DataProvider('repairProvider')]
    public function repairsWhatTheDatabaseWouldRefuse(string $driver, ?string $text, ?string $expected): void
    {
        Assert::same((new StorableText($driver))->repair($text), $expected);
    }

    /**
     * @return iterable<string, array{string, ?string, ?string}>
     */
    public static function repairProvider(): iterable
    {
        $markup = '<b a="1" b=\'2\'>&amp; &lt; &quot; &#039; &</b> aя€😀';

        yield 'mysql: no error' => ['mysql', null, null];
        yield 'mysql: an empty one' => ['mysql', '', ''];
        yield 'mysql: valid text' => ['mysql', $markup, $markup];
        yield 'mysql: a character cut in half' => ['mysql', "при\xD0", "при\u{FFFD}"];
        yield 'mysql: a NUL byte' => ['mysql', "a\0b", "a\0b"];
        yield 'mysql: as long as the column' => ['mysql', str_repeat('x', 65_535), str_repeat('x', 65_535)];
        yield 'mysql: a byte longer' => ['mysql', str_repeat('x', 65_536), str_repeat('x', 65_535)];
        yield 'mysql: the end inside a character' => ['mysql', str_repeat('x', 65_533) . '😀', str_repeat('x', 65_533)];
        yield 'pgsql: no error' => ['pgsql', null, null];
        yield 'pgsql: valid text' => ['pgsql', $markup, $markup];
        yield 'pgsql: another encoding' => ['pgsql', "a\xE8b<", "a\u{FFFD}b<"];
        yield 'pgsql: a NUL byte' => ['pgsql', "a\0b", "a\u{FFFD}b"];
        yield 'pgsql: long' => ['pgsql', str_repeat('x', 70_000), str_repeat('x', 70_000)];
        yield 'sqlite: kept as it is' => ['sqlite', "a\0\xD0", "a\0\xD0"];
    }

    public function postgresqlRefusesANulByteInAnyOfTheValues(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('PostgreSQL cannot hold a NUL byte in a text value');

        (new StorableText('pgsql'))->refuseNul('a', "b\0");
    }

    public function aNulByteIsRefusedOnPostgresqlOnly(): void
    {
        (new StorableText('mysql'))->refuseNul("a\0");
        (new StorableText('sqlite'))->refuseNul("a\0");
        (new StorableText('pgsql'))->refuseNul('a', '');

        Assert::true(actual: true);
    }
}
