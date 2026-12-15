<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Twig;

use Twig\Compiler;
use Twig\Node\Expression\Binary\RangeBinary;

/**
 * The `..` operator, compiled to BoundedRange::range() instead of PHP's range().
 *
 * It extends RangeBinary so that the sandbox, which asks the `range` function to be allowed for `..`, still sees it.
 */
class BoundedRangeBinary extends RangeBinary
{
    public function compile(Compiler $compiler): void
    {
        $compiler
            ->raw('\\' . BoundedRange::class . '::range(')
            ->subcompile($this->getNode('left'))
            ->raw(', ')
            ->subcompile($this->getNode('right'))
            ->raw(')')
        ;
    }
}
