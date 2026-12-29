<?php

namespace Lle\HermesBundle\DependencyInjection;

use Lle\HermesBundle\Crudit\CrudMenu\HermesMenuProvider;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

/**
 * Class Configuration
 * @package Lle\HermesBundle\DependencyInjection
 *
 * @author 2LE <2le@2le.net>
 */
class Configuration implements ConfigurationInterface
{
    /**
     * An environment placeholder is resolved later, so it cannot be checked here.
     */
    private static function isDay(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        if (str_starts_with($value, '%')) {
            return true;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /**
     * These nodes used to be scalar ones: a number written between quotes (`'993'`) was accepted, and still is.
     */
    private static function isNumericString(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d+$/', $value) === 1;
    }

    private static function isShortSecret(mixed $value): bool
    {
        return is_string($value) && $value !== '' && strlen($value) < 16;
    }

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('lle_hermes');
        $rootNode = $treeBuilder->getRootNode();
        $children = $rootNode->children();
        $children
            ->scalarNode('root_dir')
                ->isRequired()
                ->cannotBeEmpty()
            ->end()
            ->scalarNode('attachment_path')
                ->defaultValue('/data/hermes/attachments/')
            ->end()
            ->integerNode('max_base64_images')
                ->info('Most images written as `data:image/...;base64,` that are hosted for one mail; the others '
                    . 'stay in the HTML.')
                ->defaultValue(20)
                ->min(0)
            ->end()
            ->scalarNode('upload_path')
                ->defaultValue('/upload/images/')
            ->end()
            ->scalarNode('app_secret')
                ->info('Key of the signatures of the public links. Its own, at least 16 characters.')
                ->isRequired()
                ->cannotBeEmpty()
                // Not validate(): with cannotBeEmpty(), it refuses an environment variable. Symfony also checks the
                // node with an empty string instead of the variable: a literal one is left to cannotBeEmpty().
                ->beforeNormalization()
                    ->ifTrue(self::isShortSecret(...))
                    ->then(static fn (): never => throw new InvalidConfigurationException(
                        'The app_secret of Hermes needs at least 16 characters (a random string of its own).',
                    ))
                ->end()
            ->end()
            ->scalarNode('app_domain')
                ->isRequired()
                ->cannotBeEmpty()
            ->end()
            ->scalarNode('bounce_host')
                ->isRequired()
                ->cannotBeEmpty()
            ->end()
            ->integerNode('bounce_port')
                ->isRequired()
                ->min(1)
                ->max(65535)
                ->beforeNormalization()
                    ->ifTrue(self::isNumericString(...))
                    ->then(static fn (string $value): int => (int)$value)
                ->end()
            ->end()
            ->scalarNode('bounce_user')
                ->isRequired()
                ->cannotBeEmpty()
            ->end()
            ->scalarNode('bounce_password')
                ->isRequired()
                ->cannotBeEmpty()
            ->end()
            ->enumNode('bounce_encryption')
                ->info('Connection to the bounce mailbox: `ssl` (implicit TLS, port 995), `tls` (STARTTLS) or `none`.')
                ->values(['ssl', 'tls', 'none'])
                ->defaultValue('ssl')
            ->end()
            ->booleanNode('bounce_validate_cert')
                ->info('Verify the certificate of the bounce mailbox. Only turn it off for a server you control.')
                ->defaultTrue()
            ->end()
            ->enumNode('bounce_rejected')
                ->info('What becomes of a message that looks like a bounce but names nobody that Hermes sent to '
                    . '(forged, or not signed with bounce_verp): `delete` or `keep` it in the mailbox.')
                ->values(['delete', 'keep'])
                ->defaultValue('delete')
            ->end()
            ->booleanNode('bounce_verp')
                ->info('Sign the return path of the mails (bounce+r<id>.<signature>@domain) and only accept the '
                    . 'bounces that carry it. Needs a mailbox that accepts +tag addresses.')
                ->defaultFalse()
            ->end()
            ->booleanNode('menu_icons')
                ->defaultTrue()
                // Used to be a scalar node, so a quoted `'false'` or `0`/`1` were accepted (the quoted string was read
                // as true). Such values are now read as the boolean they spell; anything else (an env placeholder, a
                // real boolean) is untouched.
                ->beforeNormalization()
                    ->ifTrue(static fn (mixed $value): bool => is_string($value) || is_int($value))
                    ->then(static function (string|int $value): bool|string|int {
                        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

                        return $parsed ?? $value;
                    })
                ->end()
            ->end()
            ->enumNode('menu_icon_style')
                ->values([HermesMenuProvider::ICON_STYLE_IMAGE, HermesMenuProvider::ICON_STYLE_FONTAWESOME])
                ->defaultValue(HermesMenuProvider::ICON_STYLE_IMAGE)
            ->end()
            ->booleanNode('menu_separator')
                ->defaultFalse()
            ->end()
            ->integerNode('recipient_error_retry')
                ->defaultValue(3)
                ->min(0)
                ->beforeNormalization()
                    ->ifTrue(self::isNumericString(...))
                    ->then(static fn (string $value): int => (int)$value)
                ->end()
            ->end()
            ->integerNode('recipient_max_retry')
                ->defaultValue(3)
                ->min(0)
                ->beforeNormalization()
                    ->ifTrue(self::isNumericString(...))
                    ->then(static fn (string $value): int => (int)$value)
                ->end()
            ->end()
            ->scalarNode('tenant_class')
                ->defaultNull()
            ->end()
            ->scalarNode('tenant_autocomplete_route')
                ->info('Route of the autocomplete of the tenants, used to choose the tenant of a new personalized '
                    . 'template by a user without tenant. Null: the one Crudit guesses from tenant_class '
                    . '(app_crudit_<entity>_autocomplete).')
                ->defaultNull()
            ->end()
            ->integerNode('attachment_nb_days_before_deletion')
                ->defaultValue(365)
                ->min(1)
                ->beforeNormalization()
                    ->ifTrue(self::isNumericString(...))
                    ->then(static fn (string $value): int => (int)$value)
                ->end()
            ->end()
            ->booleanNode('translatable_mail')
                ->defaultTrue()
            ->end()
            ->arrayNode('tracking')
                ->info('Public tracking URLs of the mails (opening pixel, link redirection).')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('legacy_links_until')
                        ->info('Last day (Y-m-d) the URLs of the mails sent before the signature existed are accepted. '
                            . 'Null: always. Such a URL has no signature: whoever finds it can read the other links '
                            . 'of the mail.')
                        ->defaultNull()
                        ->validate()
                            ->ifTrue(static fn (mixed $value): bool => $value !== null && !self::isDay($value))
                            ->thenInvalid('"%s" is not a day: use the Y-m-d format, or null.')
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('transports')
                ->info('Mail transports a mail can name (`Mail::setDsn(\'@name\')`), name => DSN. The DSN stays here '
                    . '(an environment variable), not in the database. Any scheme.')
                ->useAttributeAsKey('name')
                ->scalarPrototype()->end()
                ->defaultValue([])
            ->end()
            ->arrayNode('dsn_schemes')
                ->info('Schemes accepted for a DSN stored on a mail (`Mail::setDsn()`). `sendmail` runs a command: '
                    . 'do not add it.')
                ->scalarPrototype()->end()
                ->defaultValue(['smtp', 'smtps'])
            ->end()
            ->arrayNode('tokens')
                ->info('Tokens of the public links of the mails (unsubscription, consent).')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('legacy_md5_until')
                        ->info('Last day (Y-m-d) the tokens of the mails sent before the HMAC (md5 of the email and '
                            . 'the secret) are accepted. Null: always. An unsubscription link must keep working: '
                            . 'set it far enough.')
                        ->defaultNull()
                        ->validate()
                            ->ifTrue(static fn (mixed $value): bool => $value !== null && !self::isDay($value))
                            ->thenInvalid('"%s" is not a day: use the Y-m-d format, or null.')
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('mail_twig')
                ->info('Twig environment used to render mail templates written from the back office.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->arrayNode('extensions')
                        ->info('Service ids of the project Twig extensions mail templates may use.')
                        ->scalarPrototype()->end()
                        ->defaultValue([])
                    ->end()
                    ->integerNode('max_range')
                        ->info('Most items `range()` and `..` may build in a mail template (the memory of the process '
                            . 'that sends the mails is not unlimited).')
                        ->defaultValue(10000)
                        ->min(1)
                    ->end()
                    ->arrayNode('sandbox')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->booleanNode('enabled')
                                ->defaultTrue()
                            ->end()
                            ->arrayNode('allowed_tags')
                                ->info('Added to MailSecurityPolicyFactory::DEFAULT_TAGS.')
                                ->scalarPrototype()->end()
                                ->defaultValue([])
                            ->end()
                            ->arrayNode('allowed_filters')
                                ->info('Added to MailSecurityPolicyFactory::DEFAULT_FILTERS.')
                                ->scalarPrototype()->end()
                                ->defaultValue([])
                            ->end()
                            ->arrayNode('allowed_functions')
                                ->info('Added to MailSecurityPolicyFactory::DEFAULT_FUNCTIONS.')
                                ->scalarPrototype()->end()
                                ->defaultValue([])
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $treeBuilder;
    }
}
