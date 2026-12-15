<?php

namespace Lle\HermesBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\EntityFileBundle\Service\EntityFileLoader;
use Lle\HermesBundle\Crudit\Config\MailCrudConfig;
use Lle\HermesBundle\Entity\Consent;
use Lle\HermesBundle\Entity\Link;
use Lle\HermesBundle\Entity\Mail;
use Lle\HermesBundle\Entity\Recipient;
use Lle\HermesBundle\Entity\TypeTemplate;
use Lle\HermesBundle\Exception\NoRecipientException;
use Lle\HermesBundle\Service\MailError\BounceReturnPath;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\HtmlToTextConverter\HtmlToTextConverterInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;

class MailBuilder
{
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
    /** Length of Link::$url */
    public const MAX_LINK_LENGTH = 255;

    /** An opening `<a>` tag, whose attribute values may hold a `>`. */
    private const ANCHOR_PATTERN = '/<a\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i';

    public const DEFAULT_MAX_IMAGES = 20;

    protected readonly HtmlToTextConverterInterface $htmlToTextConverter;
    protected readonly TrackingUrlSigner $trackingUrlSigner;
    protected readonly BounceReturnPath $bounceReturnPath;

    /**
     * The Link ids of each mail built, by url: the links of a mail are looked for once, whatever the order of the
     * mails (a mail that is not saved yet has no id, and the key is the object itself, which cannot be mistaken for
     * another one).
     *
     * @var \WeakMap<Mail, array<string, int>>|null
     */
    private ?\WeakMap $linkIds = null;

    public function __construct(
        protected readonly EntityManagerInterface $em,
        protected readonly ParameterBagInterface $parameters,
        protected readonly RouterInterface $router,
        protected readonly Environment $twig,
        protected EntityFileLoader $entityFileLoader,
        protected readonly ConsentManager $consentManager,
        protected readonly ConsentTokenManager $consentTokenManager,
        protected readonly UnsubscribeManager $unsubscribeManager,
        ?HtmlToTextConverterInterface $htmlToTextConverter = null,
        ?TrackingUrlSigner $trackingUrlSigner = null,
        ?BounceReturnPath $bounceReturnPath = null,
    ) {
        $this->htmlToTextConverter = $htmlToTextConverter ?? new HtmlToTextConverter();
        $this->trackingUrlSigner = $trackingUrlSigner ?? new TrackingUrlSigner($parameters);
        $this->bounceReturnPath = $bounceReturnPath ?? new BounceReturnPath($parameters);
    }

    /**
     * @throws NoRecipientException
     */
    public function buildMail(Mail $mail, Recipient $recipient): Email
    {
        $templater = new MailTemplater($mail, $this->twig, $this->router);

        $templater->addData($mail->getData());
        $templater->addData($recipient->getData());

        /** @var string $domain */
        $domain = $this->parameters->get('lle_hermes.app_domain');
        /** @var string $returnPath */
        $returnPath = $this->parameters->get('lle_hermes.bounce_user');
        if ($mail->getTemplate()?->getCustomBounceEmail()) {
            $returnPath = $mail->getTemplate()->getCustomBounceEmail();
        }

        $context = $this->router->getContext();
        $context->setHost($domain);
        $context->setScheme('https');

        if ($mail->getTemplate()?->isUnsubscriptions()) {
            $typeTemplate = $mail->getTemplate()->getTypeTemplate();
            $templater->addData(['UNSUBSCRIBE_LINK' => $this->getUnsubscribeLink($recipient, $typeTemplate)]);
        }

        $hasConsent = null;
        if ($mail->getTemplate()?->hasStatistics()) {
            $hasConsent = $this->consentManager->hasConsent((string) $recipient->getToEmail(), Consent::TYPE_PIXEL);
            $templater->addData([
                'CONSENT_LINK' => $this->getConsentLink($recipient),
                'consent_value' => $hasConsent,
            ]);
        }

        $from = new Address((string)$mail->getTemplate()?->getSenderEmail(), $templater->getSenderName());
        $replyTo = $mail->getSenderEmail()
            ? new Address($mail->getSenderEmail(), (string)$mail->getSenderName())
            : $from;
        $email = new Email();

        if (!$recipient->getMail() && !$recipient->getCcMail()) {
            throw new NoRecipientException($mail->getId() ?? 0);
        }

        if ($recipient->getMail()) {
            $to = new Address((string)$recipient->getToEmail(), $recipient->getToName() ?? "");
            $email->to($to);
        }

        if ($recipient->getCcMail()) {
            $cc = new Address((string)$recipient->getToEmail(), $recipient->getToName() ?? "");
            $email->addCc($cc);
        }

        $email
            ->from($from)
            ->replyTo($replyTo)
            ->subject($templater->getSubject());

        if ($returnPath) {
            $email->returnPath($this->bounceReturnPath->forRecipient($returnPath, $recipient->getId()));
        }

        $html = $templater->getHtml();

        // The text version is generated from the rendered HTML, before the stats links are added.
        // The typed text is only kept for mails without HTML.
        $text = trim($html) !== ''
            ? $this->htmlToTextConverter->convert($html, 'utf-8')
            : $templater->getText();

        if ($mail->getTemplate()?->hasStatistics()) {
            // Only the opening pixel needs the consent of the recipient, not the links that count the clicks.
            if ($hasConsent) {
                $html = $this->generateReceiptConfirmationLink($html, $recipient);
            }

            $html = $this->generateStatsLinks($html, $mail, $recipient);
        }

        $email->text($text);

        $email->html($html);

        if (count($mail->getAttachement()) > 0) {
            foreach ($mail->getAttachement() as $attachment) {
                $email->attachFromPath($attachment['path'] . $attachment['name']);
            }
        }

        $manager = $this->entityFileLoader->get(MailCrudConfig::MAIL_ATTACHED_FILE_CONFIG);
        foreach ($manager->get($mail) as $file) {
            $email->attach($manager->read($file), $file->getName(), $file->getMimeType());
        }

        return $this->attachBase64Img($email, $domain);
    }

    private function getUnsubscribeLink(Recipient $recipient, ?TypeTemplate $typeTemplate): string
    {
        $email = (string)$recipient->getToEmail();

        // The type preselects the type of the received email on the unsubscribe page
        return $this->router->generate(
            'unsubscribe',
            [
                'email' => $email,
                'token' => $this->unsubscribeManager->getToken($email, $typeTemplate),
                'type' => $typeTemplate?->getCode(),
            ],
            UrlGeneratorInterface::ABSOLUTE_URL
        );
    }

    private function getConsentLink(Recipient $recipient): string
    {
        $email = (string) $recipient->getToEmail();
        $token = $this->consentTokenManager->getToken($email);

        return $this->router->generate(
            'consent_manage',
            ['email' => $email, 'token' => $token],
            UrlGeneratorInterface::ABSOLUTE_URL
        );
    }

    private function generateReceiptConfirmationLink(string $html, Recipient $recipient): string
    {
        $route = $this->router->generate(
            'mail_opened',
            [
                'recipient' => $recipient->getId(),
                TrackingUrlSigner::PARAMETER => $this->trackingUrlSigner->signOpening((int)$recipient->getId()),
            ],
            UrlGeneratorInterface::ABSOLUTE_URL
        );

        return str_replace(
            '</body>',
            '<img src="' . $route . '" alt="" /></body>',
            $html
        );
    }

    /**
     * Replaces the target of the web links by the URL that counts the click.
     *
     * The HTML is not parsed as a whole (what is not an `href` is left as it is, byte for byte): each `<a ...>` tag is
     * read attribute by attribute, so that quotes of both kinds, no quotes, line breaks and a `>` in a value are
     * understood. The links of one mail are looked for in the database once, and the new ones are saved with one
     * flush (not one query and one flush per link and per recipient).
     */
    private function generateStatsLinks(string $html, Mail $mail, Recipient $recipient): string
    {
        $tags = [];
        preg_match_all(self::ANCHOR_PATTERN, $html, $found);
        foreach ($found[0] as $tag) {
            $href = $this->findHref($tag);
            if ($href !== null && $this->isTrackable($href['target'])) {
                $tags[$href['target']] = true;
            }
        }
        if ($tags === []) {
            return $html;
        }

        $ids = $this->getLinkIds($mail, array_keys($tags));

        $result = preg_replace_callback(
            self::ANCHOR_PATTERN,
            function (array $matches) use ($recipient, $ids): string {
                $href = $this->findHref($matches[0]);
                if ($href === null || !isset($ids[$href['target']])) {
                    return $matches[0];
                }

                $route = $this->router->generate(
                    'statistics',
                    [
                        'recipient' => $recipient->getId(),
                        'link' => $ids[$href['target']],
                        'fallback' => $href['target'],
                        TrackingUrlSigner::PARAMETER => $this->trackingUrlSigner->signLink(
                            (int)$recipient->getId(),
                            $ids[$href['target']],
                            $href['target'],
                        ),
                    ],
                    UrlGeneratorInterface::ABSOLUTE_URL
                );

                return substr($matches[0], 0, $href['offset'])
                    . '"' . htmlspecialchars($route, ENT_QUOTES | ENT_SUBSTITUTE) . '"'
                    . substr($matches[0], $href['offset'] + $href['length']);
            },
            $html
        );

        // preg gives null when PCRE gives up: the mail is sent without the counting rather than without its HTML.
        return $result ?? $html;
    }

    /**
     * The `href` of an `<a>` tag: its decoded value, and where its value (with its quotes) is in the tag.
     *
     * @return array{target: string, offset: int, length: int}|null
     */
    private function findHref(string $tag): ?array
    {
        $attributes = substr($tag, 2);
        preg_match_all(
            '/[\s\/]([^\s=\/>"\']+)(?:\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>"\']+)))?/',
            $attributes,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE
        );

        foreach ($matches as $match) {
            if (strtolower($match[1][0]) !== 'href' || !isset($match[2])) {
                continue;
            }

            $value = match (true) {
                ($match[3][1] ?? -1) >= 0 => $match[3][0],
                ($match[4][1] ?? -1) >= 0 => $match[4][0],
                default => $match[5][0] ?? '',
            };

            return [
                'target' => htmlspecialchars_decode(trim($value)),
                'offset' => $match[2][1] + 2,
                'length' => strlen($match[2][0]),
            ];
        }

        return null;
    }

    /**
     * Only the web links are counted (not mailto:, tel:, #anchors...), not the unsubscription and consent ones, and
     * not a URL that does not fit in `Link::$url` (it would make the whole sending fail): it works, uncounted.
     */
    private function isTrackable(string $target): bool
    {
        return preg_match('#^https?://#i', $target) === 1
            && !str_contains($target, '/hermes/unsubscribe')
            && !str_contains($target, '/hermes/consent')
            && strlen($target) <= self::MAX_LINK_LENGTH;
    }

    /**
     * @param string[] $targets
     *
     * @return array<string, int> the id of the Link of each target, which are created when they are new
     */
    private function getLinkIds(Mail $mail, array $targets): array
    {
        $this->linkIds ??= new \WeakMap();
        if (!isset($this->linkIds[$mail])) {
            $ids = [];
            foreach ($this->em->getRepository(Link::class)->findBy(['mail' => $mail]) as $link) {
                $ids[(string)$link->getUrl()] ??= (int)$link->getId();
            }
            $this->linkIds[$mail] = $ids;
        }
        $ids = $this->linkIds[$mail];

        $created = [];
        foreach ($targets as $target) {
            if (isset($ids[$target])) {
                continue;
            }

            $link = (new Link())->setMail($mail)->setUrl($target);
            $this->em->persist($link);
            $created[$target] = $link;
        }
        if ($created !== []) {
            $this->em->flush();
            foreach ($created as $target => $link) {
                $ids[$target] = (int)$link->getId();
            }
            $this->linkIds[$mail] = $ids;
        }

        return array_intersect_key($ids, array_flip($targets));
    }

    /**
     * The images written in the HTML as `data:image/...;base64,` are hosted under the upload path of the application,
     * so that the mail does not carry them.
     *
     * What is written is only what is an image of the type it says (png, jpeg, gif), of {@see MAX_IMAGE_BYTES} at the
     * most, and at most `lle_hermes.max_base64_images` per mail ({@see DEFAULT_MAX_IMAGES}): the author of a
     * template is not trusted to fill the disk or to host anything else under the domain. An image that does not
     * pass, or that cannot be written, is left in the HTML.
     */
    public function attachBase64Img(Email $email, string $domain): Email
    {
        $count = 0;
        $maxImages = $this->parameters->has('lle_hermes.max_base64_images')
            ? (int)$this->parameters->get('lle_hermes.max_base64_images')
            : self::DEFAULT_MAX_IMAGES;
        $html = preg_replace_callback(
            '/src\s*=\s*"data:image\/(png|jpg|jpeg|gif);base64,([^"]*+)"/i',
            function ($matches) use ($domain, &$count, $maxImages) {
                if (++$count > $maxImages) {
                    return $matches[0];
                }

                $filename = $this->writeBase64Image($matches[2]);
                if ($filename === null) {
                    return $matches[0];
                }

                /** @var string $uploadPath */
                $uploadPath = $this->parameters->get('lle_hermes.upload_path');

                return 'src="https://' . $domain . $uploadPath . $filename . '"';
            },
            (string)$email->getHtmlBody()
        );

        // preg_replace_callback() gives null when PCRE gives up: the HTML must not be lost for that.
        if ($html !== null) {
            $email->html($html);
        }

        return $email;
    }

    /**
     * @return string|null the name of the file, null when nothing was written
     */
    private function writeBase64Image(string $base64): ?string
    {
        // 4 characters of base64 are 3 bytes: refuse before decoding what is too big.
        if (strlen($base64) > self::MAX_IMAGE_BYTES * 4 / 3 + 4) {
            return null;
        }

        $content = base64_decode($base64, true);
        if ($content === false || $content === '' || strlen($content) > self::MAX_IMAGE_BYTES) {
            return null;
        }

        $info = @getimagesizefromstring($content);
        $extension = match ($info[2] ?? null) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_GIF => 'gif',
            default => null,
        };
        if ($extension === null) {
            return null;
        }

        /** @var string $rootDir */
        $rootDir = $this->parameters->get('lle_hermes.root_dir');
        /** @var string $uploadPath */
        $uploadPath = $this->parameters->get('lle_hermes.upload_path');
        $directory = $rootDir . '/public' . $uploadPath;
        $filename = hash('sha256', $content) . '.' . $extension;

        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            return null;
        }
        $path = $directory . $filename;
        if (!file_exists($path) && @file_put_contents($path, $content, LOCK_EX) === false) {
            return null;
        }

        return $filename;
    }
}
