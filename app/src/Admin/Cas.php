<?php
declare(strict_types=1);

namespace Cergovrun\Admin;

use Closure;
use DateTimeImmutable;
use DateTimeZone;

/** Hodiny v UTC; testy podstrčia vlastnú funkciu, aby nemuseli čakať 15 minút. */
final class Cas
{
    public const FORMAT = 'Y-m-d H:i:s';

    /** @return Closure(): DateTimeImmutable */
    public static function systemove(): Closure
    {
        return static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public static function sql(DateTimeImmutable $cas): string
    {
        return $cas->setTimezone(new DateTimeZone('UTC'))->format(self::FORMAT);
    }

    public static function zoSql(string $cas): DateTimeImmutable
    {
        return new DateTimeImmutable($cas, new DateTimeZone('UTC'));
    }
}
