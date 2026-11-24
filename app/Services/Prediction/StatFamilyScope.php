<?php

namespace App\Services\Prediction;

/**
 * Competition scope of the experimental statistical families (CORNER, SoT, FALLI, GIALLI).
 *
 * The artifacts were fitted on the five core leagues only (2024/25 + 2025/26). Step 141 verified that the same artifacts can be
 * applied, UNCHANGED, to the three UEFA club competitions:
 *  - every feature is either the team's own last-5/10 history in ANY competition (cup matches already included) or the
 *    competition-season mean of the family (lg_*), whose fitted coefficients are tiny (|beta| <= 0.025 per SD): for a UEFA match
 *    the lg_* features keep their literal definition (mean of THAT competition-season, null -> artifact median when no earlier match),
 *    no league mean of another competition is ever substituted;
 *  - the historical check on ~1,000 UEFA matches per family showed no macroscopic bias or calibration failure, but a lower
 *    discrimination than in the leagues (see tools/ notes in the Step 141 commit).
 * UEFA results are therefore tagged scope = 'uefa_extended' so the page can state that they are outside the training sample.
 */
final class StatFamilyScope
{
    public const CORE = 'core';
    public const UEFA_EXTENDED = 'uefa_extended';

    /** UEFA club competitions covered by the extension (slugs as stored in `competitions.slug`). */
    public const UEFA_CLUB = ['uefa-champions-league', 'uefa-europa-league', 'uefa-conference-league'];

    /** @return string|null self::CORE, self::UEFA_EXTENDED, or null when the competition is not covered. */
    public static function resolve(?string $slug): ?string
    {
        $slug = (string) $slug;
        if (in_array($slug, array_values((array) config('api-football.core_leagues', [])), true)) {
            return self::CORE;
        }

        return in_array($slug, self::UEFA_CLUB, true) ? self::UEFA_EXTENDED : null;
    }

    /**
     * Marks a model result produced outside the original training sample; core results are returned untouched.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    public static function tag(array $result, ?string $scope): array
    {
        if ($scope === self::UEFA_EXTENDED) {
            $result['scope'] = self::UEFA_EXTENDED;
        }

        return $result;
    }
}
