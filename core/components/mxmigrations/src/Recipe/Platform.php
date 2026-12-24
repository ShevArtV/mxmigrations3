<?php

/**
 * То, чем миграции двух линий MODX отличаются друг от друга.
 */

namespace MxMigrations\Recipe;

/**
 * @author Arthur Shevchenko (https://t.me/ShevArtV)
 */
class Platform
{
    public const MODX_TYPE = '\\MODX\\Revolution\\modX';
    public const SETTING_CLASS = '\\MODX\\Revolution\\modSystemSetting';
    public const ELEMENT_CLASS = '\\MODX\\Revolution\\modPlugin';
}
