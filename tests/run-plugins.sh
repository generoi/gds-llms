#!/usr/bin/env bash
set -euo pipefail

for arg in "$@"; do
    case "$arg" in
        --require-free)
            export GDS_LLMS_REQUIRE_FREE_PLUGINS=1
            ;;
        --require-commercial)
            export GDS_LLMS_REQUIRE_COMMERCIAL_PLUGINS=1
            ;;
        *)
            echo "Unknown option: $arg" >&2
            exit 2
            ;;
    esac
done

# Run each real-plugin integration suite in its own isolated PHP/WordPress
# process so competing SEO plugins (Yoast, Rank Math, The SEO Framework) and
# routing plugins (Polylang) never collide with each other or with baseline
# integration tests.
suites=(
    "yoast:tests/Plugins/YoastPluginTest.php"
    "rank-math:tests/Plugins/RankMathPluginTest.php"
    "the-seo-framework:tests/Plugins/TheSeoFrameworkPluginTest.php"
    "relevanssi:tests/Plugins/RelevanssiPluginTest.php"
    "woocommerce:tests/Plugins/WooCommercePluginTest.php"
    "polylang:tests/Plugins/PolylangPluginTest.php"
    "gravityforms:tests/Plugins/GravityFormsPluginTest.php"
    "facetwp:tests/Plugins/FacetWPPluginTest.php"
)

failed=()

for entry in "${suites[@]}"; do
    plugin="${entry%%:*}"
    file="${entry#*:}"
    echo "==> Real-plugin suite: ${plugin} (${file})"
    if ! GDS_LLMS_REAL_PLUGIN="${plugin}" php -d memory_limit=1024M vendor/bin/phpunit --testsuite plugins "${file}"; then
        failed+=("${plugin}")
    fi
done

if [ "${#failed[@]}" -gt 0 ]; then
    echo "Failed real-plugin suites: ${failed[*]}" >&2
    exit 1
fi
