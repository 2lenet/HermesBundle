<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Twig;

use Twig\Extension\AbstractExtension;
use Twig\NodeVisitor\NodeVisitorInterface;
use Twig\TwigFunction;

/**
 * Bounds `range()` and `..` in the mail templates (see BoundedRange).
 *
 * It is only given to MailTwigEnvironment: the service has no `twig.extension` tag (see services.yaml), the
 * application keeps the `range` of Twig.
 */
class MailRangeExtension extends AbstractExtension
{
    public function __construct(int $limit = BoundedRange::DEFAULT_LIMIT)
    {
        BoundedRange::setLimit($limit);
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('range', BoundedRange::range(...)),
        ];
    }

    /**
     * @return array<NodeVisitorInterface>
     */
    public function getNodeVisitors(): array
    {
        return [new BoundedRangeNodeVisitor()];
    }
}
