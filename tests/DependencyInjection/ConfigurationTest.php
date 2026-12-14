<?php

namespace App\Tests\DependencyInjection;

use Lle\HermesBundle\DependencyInjection\Configuration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

class ConfigurationTest extends TestCase
{
    private const REQUIRED = [
        'root_dir' => '/tmp',
        'app_secret' => 'secret',
        'app_domain' => 'example.test',
        'bounce_host' => 'host',
        'bounce_port' => '993',
        'bounce_user' => 'user',
        'bounce_password' => 'password',
    ];

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function process(array $extra = []): array
    {
        return (new Processor())->processConfiguration(new Configuration(), [self::REQUIRED + $extra]);
    }

    public function testMenuIconsAreOnAndImagesByDefault(): void
    {
        $config = $this->process();

        self::assertTrue($config['menu_icons']);
        self::assertSame('image', $config['menu_icon_style']);
    }

    public function testTheMenuSeparatorIsOffByDefault(): void
    {
        self::assertFalse($this->process()['menu_separator']);
        self::assertTrue($this->process(['menu_separator' => true])['menu_separator']);
    }

    public function testUnsignedTrackingUrlsAreAcceptedForeverByDefault(): void
    {
        self::assertNull($this->process()['tracking']['legacy_links_until']);
        self::assertSame(
            '2027-03-31',
            $this->process(['tracking' => ['legacy_links_until' => '2027-03-31']])['tracking']['legacy_links_until'],
        );
    }

    public function testTheLegacyDayMustBeADay(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['tracking' => ['legacy_links_until' => '31/03/2027']]);
    }

    public function testTheOldMd5TokensAreAcceptedForeverByDefault(): void
    {
        self::assertNull($this->process()['tokens']['legacy_md5_until']);
        self::assertSame(
            '2030-12-31',
            $this->process(['tokens' => ['legacy_md5_until' => '2030-12-31']])['tokens']['legacy_md5_until'],
        );
    }

    public function testTheLegacyDayOfTheTokensMustBeADay(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['tokens' => ['legacy_md5_until' => '2030/12/31']]);
    }

    public function testAMailDsnIsLimitedToSmtpByDefault(): void
    {
        self::assertSame(['smtp', 'smtps'], $this->process()['dsn_schemes']);
        self::assertSame([], $this->process()['transports']);
    }

    public function testTransportsAreNamedAndSchemesCanBeAdded(): void
    {
        $config = $this->process([
            'transports' => ['marketing' => 'smtp://u:p@news.example.test'],
            'dsn_schemes' => ['smtp', 'ses+smtp'],
        ]);

        self::assertSame(['marketing' => 'smtp://u:p@news.example.test'], $config['transports']);
        self::assertSame(['smtp', 'ses+smtp'], $config['dsn_schemes']);
    }

    public function testTheBounceMailboxIsEncryptedAndVerifiedByDefault(): void
    {
        $config = $this->process();

        self::assertSame('ssl', $config['bounce_encryption']);
        self::assertTrue($config['bounce_validate_cert']);
        self::assertFalse($config['bounce_verp']);
    }

    public function testTheBounceMailboxCanBeRelaxed(): void
    {
        $config = $this->process([
            'bounce_encryption' => 'tls',
            'bounce_validate_cert' => false,
            'bounce_verp' => true,
        ]);

        self::assertSame('tls', $config['bounce_encryption']);
        self::assertFalse($config['bounce_validate_cert']);
        self::assertTrue($config['bounce_verp']);
    }

    public function testTheBounceEncryptionIsOneOfThree(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['bounce_encryption' => 'starttls']);
    }

    public function testTheNumberOfHostedBase64Images(): void
    {
        self::assertSame(20, $this->process()['max_base64_images']);
        self::assertSame(100, $this->process(['max_base64_images' => 100])['max_base64_images']);
    }

    public function testTheMaxRangeOfMailTemplates(): void
    {
        self::assertSame(10000, $this->process()['mail_twig']['max_range']);
        self::assertSame(50, $this->process(['mail_twig' => ['max_range' => 50]])['mail_twig']['max_range']);
    }

    public function testTheMaxRangeCannotBeZero(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['mail_twig' => ['max_range' => 0]]);
    }

    public function testMenuIconsAcceptBooleans(): void
    {
        self::assertFalse($this->process(['menu_icons' => false])['menu_icons']);
        self::assertTrue($this->process(['menu_icons' => true])['menu_icons']);
    }

    /**
     * A quoted "false" used to be accepted by the scalar node and read as true.
     */
    public function testQuotedBooleansAreReadAsWhatTheySpell(): void
    {
        self::assertFalse($this->process(['menu_icons' => 'false'])['menu_icons']);
        self::assertFalse($this->process(['menu_icons' => '0'])['menu_icons']);
        self::assertTrue($this->process(['menu_icons' => 'true'])['menu_icons']);
    }

    /**
     * The scalar node accepted 0 and 1 too.
     */
    public function testZeroAndOneAreReadAsBooleans(): void
    {
        self::assertFalse($this->process(['menu_icons' => 0])['menu_icons']);
        self::assertTrue($this->process(['menu_icons' => 1])['menu_icons']);
    }

    public function testOtherIntegersAreRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['menu_icons' => 2]);
    }

    public function testAnythingElseIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['menu_icons' => 'maybe']);
    }

    public function testUnknownIconStyleIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['menu_icon_style' => 'emoji']);
    }
}
