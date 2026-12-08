<?php

namespace App;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * @invariant The id lives as long as one run of the entry script: a kernel reboot keeps it, and
 *            Rapira re-running the script after an escaped crash makes a new one. Workers share one pid.
 */
#[Exclude]
class AppInstance
{
    private static ?string $id = null;

    public static function getId(): string
    {
        self::$id ??= bin2hex(random_bytes(4));

        return self::$id;
    }
}
