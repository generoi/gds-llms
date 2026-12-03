<?php

/**
 * The slice of Rank Math that Integrations\RankMath reads: posts and terms
 * indexable but for those in $GLOBALS['rank_math_noindex'].
 */

namespace {
    class RankMath {}
}

namespace RankMath {
    class Helper
    {
        public static function is_post_indexable(int $id, bool $checkExcluded = true): bool
        {
            return ! in_array($id, $GLOBALS['rank_math_noindex'] ?? [], true);
        }

        public static function is_term_indexable(\WP_Term $term): bool
        {
            return ! in_array($term->term_id, $GLOBALS['rank_math_noindex'] ?? [], true);
        }

        public static function replace_vars(string $string, mixed $args = []): string
        {
            return $string;
        }
    }
}
