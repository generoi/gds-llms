<?php

namespace Automattic\WooCommerce\Utilities;

class FeaturesUtil
{
    public static bool $ucpEnabled = false;

    public static function feature_is_enabled(string $feature): bool
    {
        return $feature === 'ucp' && self::$ucpEnabled;
    }
}
