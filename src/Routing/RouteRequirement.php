<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Routing;

final class RouteRequirement
{
    /**
     * An `@` between two segments: the public routes taking an email then never catch a word of
     * another path (`show`, `edit`, `confirm`, `cancel`...), whatever the order the routes are
     * loaded in. The matcher decodes the path first, so links sent with `%40` still match.
     */
    public const EMAIL = '[^/]+@[^/]+';
}
