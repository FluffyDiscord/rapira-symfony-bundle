<?php

namespace App;

class AppInstance
{
    private static ?string $id = null;

    public static function getId(): string
    {
        self::$id ??= bin2hex(random_bytes(4));

        return self::$id;
    }
}
