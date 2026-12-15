<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Twig;

use Lle\HermesBundle\Twig\BoundedRange;
use Lle\HermesBundle\Twig\MailRangeExtension;
use Lle\HermesBundle\Twig\MailSecurityPolicyFactory;
use Lle\HermesBundle\Twig\MailTwigEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Error\RuntimeError;
use Twig\Loader\ArrayLoader;

/**
 * Audit S11: `range()` and `..` of a mail template build their whole array in memory.
 */
class BoundedRangeTest extends TestCase
{
    protected function tearDown(): void
    {
        BoundedRange::setLimit(BoundedRange::DEFAULT_LIMIT);
    }

    public function testARangeUnderTheLimitIsTheOneOfTwig(): void
    {
        $this->assertSame('1,2,3,4,5', $this->render('{{ range(1, 5)|join(",") }}'));
        $this->assertSame('1,2,3,4,5', $this->render('{{ (1..5)|join(",") }}'));
        $this->assertSame('0,2,4', $this->render('{{ range(0, 4, 2)|join(",") }}'));
        $this->assertSame('5,4,3', $this->render('{{ range(5, 3)|join(",") }}'));
        $this->assertSame('a,b,c', $this->render('{{ range("a", "c")|join(",") }}'));
        $this->assertSame('123', $this->render('{% for i in 1..3 %}{{ i }}{% endfor %}'));
    }

    public function testTheLimitIsKept(): void
    {
        BoundedRange::setLimit(100);

        $this->assertCount(100, BoundedRange::range(1, 100));
        $this->expectException(RuntimeError::class);

        BoundedRange::range(1, 101);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function oversizedRanges(): iterable
    {
        yield 'function' => ['{% for i in range(1, 1000000000) %}{% endfor %}'];
        yield 'operator' => ['{% for i in 1..1000000000 %}{% endfor %}'];
        yield 'operator on variables' => ['{% for i in 1..n %}{% endfor %}'];
        yield 'step' => ['{% for i in range(1, 1000000000, 2) %}{% endfor %}'];
        yield 'decreasing' => ['{% for i in range(1000000000, 1) %}{% endfor %}'];
        yield 'float' => ['{% for i in range(0, 1e12) %}{% endfor %}'];
        yield 'huge number' => ['{% for i in range(0, 9223372036854775807) %}{% endfor %}'];
        yield 'small step' => ['{% for i in range(0, 1, 0.000001) %}{% endfor %}'];
    }

    #[DataProvider('oversizedRanges')]
    public function testAnOversizedRangeIsAnErrorOfTheTemplateNotOfThePhpProcess(string $template): void
    {
        BoundedRange::setLimit(1000);

        try {
            $this->render($template, ['n' => 1000000000]);
            $this->fail('The range must be refused.');
        } catch (RuntimeError $e) {
            $this->assertStringContainsString('limited to 1000 items', $e->getRawMessage());
        }
    }

    public function testAStepOfZeroIsAnErrorOfTheTemplate(): void
    {
        $this->expectException(RuntimeError::class);

        $this->render('{% for i in range(1, 5, 0) %}{% endfor %}');
    }

    public function testTheExtensionSetsTheLimit(): void
    {
        new MailRangeExtension(5);

        $this->assertSame(5, BoundedRange::getLimit());
        $this->assertSame('123', $this->render('{% for i in 1..3 %}{{ i }}{% endfor %}'));
        $this->expectException(RuntimeError::class);

        $this->render('{% for i in 1..6 %}{% endfor %}');
    }

    public function testTheApplicationKeepsTheRangeOfTwig(): void
    {
        $twig = new Environment(new ArrayLoader(['t' => '{{ (1..20000)|length }}']));

        $this->assertSame('20000', $twig->render('t'));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $template, array $context = []): string
    {
        $twig = new MailTwigEnvironment(
            [new MailRangeExtension(BoundedRange::getLimit())],
            MailSecurityPolicyFactory::create(),
        );

        return $twig->createTemplate($template)->render($context);
    }
}
