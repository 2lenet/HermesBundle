<?php

declare(strict_types=1);

namespace App\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\EntityFileBundle\Entity\EntityFile;
use Lle\EntityFileBundle\Service\EntityFileLoader;
use Lle\EntityFileBundle\Service\EntityFileManager;
use Lle\HermesBundle\Dto\StringAttachmentDto;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Model\MailDto;
use Lle\HermesBundle\Service\AttachmentService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * entity-file-bundle does not check the length of a name in save(): an attachment with a long name would give a path
 * that does not fit in the database.
 */
class AttachmentServiceTest extends TestCase
{
    private const int MAX = 222;

    public function testAShortNameIsKept(): void
    {
        $this->assertSame(['invoice.pdf'], $this->savedNames('invoice.pdf'));
    }

    public function testALongNameIsCutAndKeepsItsExtension(): void
    {
        $names = $this->savedNames(str_repeat('a', 300) . '.pdf');

        $this->assertSame(self::MAX, strlen($names[0]));
        $this->assertStringEndsWith('.pdf', $names[0]);
    }

    public function testAMultibyteCharacterIsNotCut(): void
    {
        $names = $this->savedNames(str_repeat('é', 200) . '.pdf');

        $this->assertLessThanOrEqual(self::MAX, strlen($names[0]));
        $this->assertTrue(mb_check_encoding($names[0], 'UTF-8'));
        $this->assertStringEndsWith('.pdf', $names[0]);
    }

    /**
     * @return string[] the names given to save()
     */
    private function savedNames(string $name): array
    {
        $names = [];
        $manager = $this->createMock(EntityFileManager::class);
        $manager->method('getMaxNameLength')->willReturn(self::MAX);
        $manager->method('save')->willReturnCallback(
            function (object $entity, mixed $data, string $name) use (&$names): EntityFile {
                $names[] = $name;

                return new EntityFile();
            }
        );
        $loader = $this->createMock(EntityFileLoader::class);
        $loader->method('get')->willReturn($manager);

        $service = new AttachmentService(
            new ParameterBag(['lle_hermes.root_dir' => '/root', 'lle_hermes.attachment_path' => '/attachments/']),
            $loader,
            $this->createStub(EntityManagerInterface::class),
        );

        $mailDto = (new MailDto())->addAttachment(new StringAttachmentDto('contents', $name, 'application/pdf'));
        $service->saveAttachments($mailDto, new Mail());

        return $names;
    }
}
