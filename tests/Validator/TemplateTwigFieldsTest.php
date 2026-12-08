<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Tests\Validator;

use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Template;
use Lle\HermesBundle\Translatable\TranslatableTemplate;
use Lle\HermesBundle\Twig\MailSecurityPolicyFactory;
use Lle\HermesBundle\Twig\MailTwigEnvironment;
use Lle\HermesBundle\Validator\TwigSyntax;
use Lle\HermesBundle\Validator\TwigSyntaxValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;

/**
 * Every field rendered by `MailTemplater` carries the Twig constraint.
 */
class TemplateTwigFieldsTest extends TestCase
{
    private const FORBIDDEN = "{{ source('base.html.twig') }}";

    /**
     * The mail is rendered from its own copy of the template, which can be edited by hand.
     */
    private const RENDERED_FIELDS = [
        Template::class => ['subject', 'senderName', 'html', 'text'],
        TranslatableTemplate::class => ['subject', 'senderName', 'html', 'text'],
        Mail::class => ['subject', 'html', 'text'],
    ];

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function renderedFields(): iterable
    {
        foreach (self::RENDERED_FIELDS as $entityClass => $fields) {
            foreach ($fields as $field) {
                yield $entityClass . '::' . $field => [$entityClass, $field];
            }
        }
    }

    /**
     * @param class-string $entityClass
     */
    #[DataProvider('renderedFields')]
    public function testForbiddenConstructIsReportedOnTheField(string $entityClass, string $field): void
    {
        $validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([
                TwigSyntaxValidator::class => new TwigSyntaxValidator(
                    new MailTwigEnvironment([], MailSecurityPolicyFactory::create()),
                ),
            ]))
            ->getValidator();
        $entity = new $entityClass();

        $violations = $validator->validatePropertyValue($entity, $field, self::FORBIDDEN);

        self::assertCount(1, $violations);
        self::assertSame((new TwigSyntax())->forbiddenMessage, $violations->get(0)->getMessageTemplate());
    }
}
