<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Twig;

use Twig\Environment;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Node;
use Twig\NodeVisitor\NodeVisitorInterface;
use Twig\Node\Expression\Binary\RangeBinary;

/**
 * Replaces the `..` operators of a template by BoundedRangeBinary.
 */
class BoundedRangeNodeVisitor implements NodeVisitorInterface
{
    public function enterNode(Node $node, Environment $env): Node
    {
        return $node;
    }

    public function leaveNode(Node $node, Environment $env): ?Node
    {
        if ($node instanceof RangeBinary && !$node instanceof BoundedRangeBinary) {
            $left = $node->getNode('left');
            $right = $node->getNode('right');
            if ($left instanceof AbstractExpression && $right instanceof AbstractExpression) {
                return new BoundedRangeBinary($left, $right, $node->getTemplateLine());
            }
        }

        return $node;
    }

    public function getPriority(): int
    {
        return 0;
    }
}
