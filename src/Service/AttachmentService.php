<?php

namespace Lle\HermesBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\EntityFileBundle\Service\EntityFileLoader;
use Lle\EntityFileBundle\Service\EntityFileManager;
use Lle\HermesBundle\Crudit\Config\MailCrudConfig;
use Lle\HermesBundle\Crudit\Config\TemplateCrudConfig;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Model\MailDto;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

class AttachmentService
{
    public const ATTACHMENTS_DIR = 'mail-%s/';

    protected string $attachmentsPath;
    protected string $rootDir;

    public function __construct(
        ParameterBagInterface $parameters,
        protected EntityFileLoader $entityFileLoader,
        protected EntityManagerInterface $em,
    ) {
        /** @var string $rootDir */
        $rootDir = $parameters->get('lle_hermes.root_dir');
        $this->rootDir = $rootDir;

        /** @var string $attachmentsPath */
        $attachmentsPath = $parameters->get('lle_hermes.attachment_path');
        $this->attachmentsPath = $attachmentsPath;
    }

    public function saveAttachments(MailDto $mailDto, Mail $mail): Mail
    {
        $mailManager = $this->entityFileLoader->get(MailCrudConfig::MAIL_ATTACHED_FILE_CONFIG);
        foreach ($mailDto->getAttachments() as $attachment) {
            $entityFile = $mailManager->save(
                $mail,
                (string)$attachment->getData(),
                $this->fitName($mailManager, $attachment->getName()),
            );

            $this->em->persist($entityFile);
        }
        if ($mail->getTemplate()) {
            $manager = $this->entityFileLoader->get(TemplateCrudConfig::ATTACHED_FILE_CONFIG);
            foreach ($manager->get($mail->getTemplate()) as $file) {
                $entityFile = $mailManager->save(
                    $mail,
                    $manager->read($file),
                    $this->fitName($mailManager, (string)$file->getName()),
                );

                $this->em->persist($entityFile);
            }
        }

        return $mail;
    }

    /**
     * save() does not check the length of the name (only the upload route does): a name that is too long gives a stored
     * path that does not fit in the column, and an error when the mail is flushed. The extension is kept.
     */
    protected function fitName(EntityFileManager $manager, string $name): string
    {
        $max = $manager->getMaxNameLength();
        if (strlen($name) <= $max) {
            return $name;
        }

        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $suffix = $extension !== '' && strlen($extension) <= 20 ? '.' . $extension : '';

        // by bytes, without cutting a multibyte character
        return mb_strcut($name, 0, $max - strlen($suffix), 'UTF-8') . $suffix;
    }

    public function deleteAttachements(Mail $mail): void
    {
        $path = $this->getAttachmentPath($mail);
        $this->delete($path);
    }

    public function getAttachmentPath(Mail $mail): string
    {
        $attachmentsDir = $this->rootDir . $this->attachmentsPath . self::ATTACHMENTS_DIR;
        $path = sprintf($attachmentsDir, $mail->getId());

        return $path;
    }

    public function delete(string $path): bool
    {
        if (file_exists($path)) {
            /** @var string[] $files */
            $files = scandir($path);
            $files = array_diff($files, ['.', '..']);
            foreach ($files as $file) {
                if (is_dir($path . '/' . $file)) {
                    $this->delete($path . '/' . $file);
                } else {
                    unlink($path . '/' . $file);
                }
            }

            return rmdir($path);
        }

        return false;
    }
}
