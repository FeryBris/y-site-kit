<?php

namespace YSiteKit\Tests\Fixtures;

/** The site's languages for UiTextsTest (ui_texts.locales). */
class TestLocales
{
    /** @var list<string> */
    public static array $active = ['sk', 'cs'];

    public static function default(): string
    {
        return 'sk';
    }

    /** @return list<string> */
    public static function active(): array
    {
        return self::$active;
    }
}
