<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Twig;

use Twig\Error\RuntimeError;

/**
 * `range()` and `..` of the mail templates, with a limit on the number of items.
 *
 * Twig gives them to PHP's range(), which builds the whole array: `{% for i in range(1, 1000000000) %}` in a template
 * written from the back office fills the memory of the process that sends the mails.
 */
final class BoundedRange
{
    public const int DEFAULT_LIMIT = 10000;

    private static int $limit = self::DEFAULT_LIMIT;

    public static function setLimit(int $limit): void
    {
        self::$limit = max(1, $limit);
    }

    public static function getLimit(): int
    {
        return self::$limit;
    }

    /**
     * @return array<int|float|string>
     */
    public static function range(mixed $low, mixed $high, mixed $step = 1): array
    {
        if (!is_scalar($low) || !is_scalar($high) || !is_scalar($step)) {
            throw new RuntimeError('range() takes numbers or letters.');
        }

        // a boolean is the number it stands for; a step has to be a number
        $low = is_bool($low) ? (int)$low : $low;
        $high = is_bool($high) ? (int)$high : $high;
        $step = is_bool($step) ? (int)$step : $step;
        if (is_string($step)) {
            if (!is_numeric($step)) {
                throw new RuntimeError('range(): the step must be a number.');
            }
            $step += 0;
        }

        if (is_numeric($low) && is_numeric($high) && is_numeric($step)) {
            $stepSize = abs((float)$step);
            if ($stepSize === 0.0) {
                throw new RuntimeError('The step of range() cannot be 0.');
            }

            // as a float, so that a huge bound cannot overflow
            $count = floor(abs((float)$high - (float)$low) / $stepSize) + 1;
            if ($count > self::$limit) {
                throw new RuntimeError(sprintf('range() is limited to %d items.', self::$limit));
            }
        }

        try {
            $items = range($low, $high, $step);
        } catch (\ValueError $e) {
            throw new RuntimeError('range(): ' . $e->getMessage());
        }

        // letters: the limit is the length of the alphabet, but a template can mix a string with a number
        if (count($items) > self::$limit) {
            throw new RuntimeError(sprintf('range() is limited to %d items.', self::$limit));
        }

        return $items;
    }
}
