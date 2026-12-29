# Changelog

## 1.15.2 (unreleased)

- Fix `app_secret: '%env(APP_SECRET)%'`, refused when the container is built since 1.15.0: the check of its length now
  accepts an environment variable (the length of its value is not checked then).

## 1.15.0 (unreleased)

Security release: mail templates can no longer reach the application through Twig. See [UPGRADE-1.15.md](UPGRADE-1.15.md).

**To read before upgrading**

- **The tracking URLs without signature are still accepted by default** (`lle_hermes.tracking.legacy_links_until: null`):
  until you set a date, the guessing of ids (audit S1) stays possible on the mails sent before 1.15. Set the day from
  which they are refused (the time your recipients need to click: a few weeks), `tokens.legacy_md5_until` likewise for
  the unsubscription and consent links, which may stay open longer.
- **Breaking: `bounce_port`, `recipient_*_retry` and `attachment_nb_days_before_deletion` are integers.** A
  `%env(BOUNCE_PORT)%` without `int:` no longer compiles: write `%env(int:BOUNCE_PORT)%`.
- **Breaking: `bounce_encryption` is `ssl` by default** (verified TLS): a POP3 mailbox in clear text on port 110 no
  longer connects (`none` or `tls` with `bounce_validate_cert: false` to keep it, knowing the risk).
- The bounce mailbox is read in full (not only its first 50 messages), and a message that looks like a bounce but names
  nobody that Hermes sent to is deleted when `bounce_verp` is on (`bounce_rejected: keep` to leave it); without
  `bounce_verp` nothing is deleted. A bounce without `Original-Recipient` is read through its `Final-Recipient`.
- **Multi-tenant: `ROLE_HERMES_ALL_TENANTS`** (`MultiTenantManager::ALL_TENANTS_ROLE`): a user with no tenant and this
  role reaches every tenant (administrator of the whole application); a user with a tenant only its own, and a user
  without tenant nor the role only what has none. Give the role to the administrators that need it. See
  [UPGRADE-1.15.md](UPGRADE-1.15.md#multi-tenant-the-role-role_hermes_all_tenants-for-the-administrators-of-the-whole-application).

- Render mail templates with a dedicated Twig environment (`MailTwigEnvironment`, service `lle_hermes.mail_twig`):
  no globals, no template files, only Twig core, Hermes consent and — when present — routing, translation and Intl
  extensions, plus the extensions listed in `lle_hermes.mail_twig.extensions`.
- Sandbox mail templates by default (`lle_hermes.mail_twig.sandbox`), with an allow-list completed per project.
- `MailTwigEnvironment`: keep the application runtime loader, so that project extensions using a runtime class work;
  `checkTemplate()` checks a template against the sandbox without running it.
- `TwigSyntaxValidator`: check with the mail environment without running the template, report forbidden constructs,
  validate `subject` and `senderName` too, and the `subject`, `html` and `text` of mails.
- `MailTwigEnvironment::checkTemplate()`: skip content without Twig delimiter, so that the audit of a large mail table
  does not compile (and keep in memory) every plain text.
- Back office: a template that cannot be rendered shows `Template error: …` instead of a server error
  (`MailPreviewTemplater`, returned by `lle_hermes_get_templater`).
- Add the `lle:hermes:check-templates` command: lists templates, template translations and mails not sent yet that
  the sandbox refuses (mails read by batches, mails sharing the same content reported once).
- Deprecate passing an environment other than `MailTwigEnvironment` to `MailTemplater`.
- `Sender`: a template error puts the recipient in `error` with its reason, without retry and without failing the
  other recipients of the mail.
- `MailTemplater`: restore the strictness of the given environment after rendering instead of forcing it on in debug.
- Require `twig/twig` ^3.28.
- Mails: the status of a mail sent with at least one recipient in error is renamed from `partially_sent` to
  `sent_with_errors` ("Sent with errors"); add `Mail::STATUS_SENT_WITH_ERRORS` and deprecate
  `Mail::STATUS_PARTIALLY_SENT`, kept as its alias.
  See [UPGRADE-1.15.md](UPGRADE-1.15.md#mail-status-partially_sent-renamed-to-sent_with_errors).
- Back office: "Sent" column (sent / to send), tooltip on the "Sent with errors" badge, confirmation modals before a
  resend.
- Require `2lenet/crudit-bundle` ^1.23 (CSRF on the Crudit routes, HTML of CKEditor filtered by HTMLPurifier).
- Require `2lenet/entity-file-bundle` ^1.4 (roles checked on the mail or the template and on the file, files removed with their entity,
  unique stored path, more extensions refused). It needs a migration, and the duplicates of `mail_attached_file` must be deleted in SQL first: see [UPGRADE-1.15.md](UPGRADE-1.15.md#entity-file-bundle-14-required).
- Mail HTML edited with CKEditor (templates, personalized templates, mails): new `MailHtmlType`, which keeps the HTML
  as written (`sanitize: false`), also for translatable templates. Crudit 1.23 would otherwise remove the `<style>`,
  the Twig between table rows and the `href="{{ link }}"` of the templates.
- Mail delete (`MailController::delete()`): POST only, with the CSRF token checked by Crudit (an expired token gives
  a message, not a 403 page).
- Mail attachment directory (`mail-<id>/`, `AttachmentService::deleteAttachements()`): deleted by
  `MailAttachmentListener` once the mail is deleted through `EntityManager::remove()` and the flush is committed, no
  longer by the controller before the delete. A refused delete (mail being sent, voter...) or a failed flush keeps
  it. A DQL or SQL `DELETE` of mails does not trigger it. The attachments stored by entity-file-bundle (`EntityFile`
  of `mail_attached_file`) are deleted with the mail too since entity-file-bundle 1.4 (`delete_with_entity`). `AttachmentService::getAttachmentPath()`
  is public.
- Back-office previews of the mail HTML (`crud/_html.html.twig`, `crud/_template_html.html.twig`): the iframe is
  `sandbox`, the scripts of a template no longer run with the origin of the back-office.
- MJML editor: the MJML source no longer runs as markup of the edit page (stored XSS), and `MjmlType` validates what the
  editor posts. See [UPGRADE-1.15.md](UPGRADE-1.15.md#mjml-editor-the-source-comes-from-the-data-mjml-attribute).
- Tracking URLs (`statistics`, `mail_opened`): signed with a HMAC of the ids (`TrackingUrlSigner`, `s` parameter, made
  with `app_secret`). The link must belong to the mail of the recipient and a refused request is a 404. The `fallback`
  parameter (target followed when the link no longer exists) was an open redirect: it is now covered by the signature,
  an unsigned one is never followed. The URLs of the mails already sent have no signature and stay valid until the
  day set in `lle_hermes.tracking.legacy_links_until` (always, by default).
  See [UPGRADE-1.15.md](UPGRADE-1.15.md#tracking-urls-are-signed).
- Multi-tenant (`tenant_class`): the routes that load a resource by id no longer ignore the tenant. `get()`, which the
  show, edit and delete of Crudit go through, did not apply the filter of `buildQueryBuilder()`: the datasources of
  mails, recipients and personalized templates now answer "not found" for a resource of another tenant, and the one of
  the global templates for a template that belongs to a tenant. `MailController` refuses `edit` and
  `showAttachement` (404), `TemplateController` refuses `duplicate` and `copyForTenant` for the template of another
  tenant (a global template stays copyable). The missing `flash.not_owner.mail` and `flash.not_owner.template`
  translations are added.
- Files attached to mails and templates (entity-file-bundle): read, upload and delete have a role of their own, checked
  by `MailAttachmentVoter` and the new `TemplateAttachmentVoter`. The `attached_file` configuration was `PUBLIC_ACCESS`
  (readable by anyone), and the upload and the delete of `attached_file` and `mail_attached_file` were open to every
  logged in user. The roles to give are `ROLE_HERMES_MAIL_ENTITYFILE_{READ,WRITE,DELETE}`,
  `ROLE_HERMES_TEMPLATE_ENTITYFILE_{READ,WRITE,DELETE}` and
  `ROLE_HERMES_PERSONALIZED_TEMPLATE_ENTITYFILE_{READ,WRITE,DELETE}` (template of a tenant); with `tenant_class`, the
  mail or the template of the file must belong to the tenant of the user. A file whose mail or template no longer
  exists is refused with a tenant. `ROLE_HERMES_MAIL_READATTACHMENT` is no longer used.
  See [UPGRADE-1.15.md](UPGRADE-1.15.md#files-attached-to-mails-and-templates-roles).
- Unsubscription and consent links: the token is a HMAC-SHA256 (`TokenSigner`) made with a key derived from `app_secret`
  for Hermes only, for each purpose and with an unambiguous encoding of what it protects, instead of
  `md5(email . type . secret)`. The tokens of the mails already sent still work, until the day set in
  `lle_hermes.tokens.legacy_md5_until` (always, by default): an unsubscription link must not die.
  See [UPGRADE-1.15.md](UPGRADE-1.15.md#unsubscription-and-consent-tokens-are-hmac).
- What changes data is no longer reachable by a GET. Back office: mail `send`, `send_testmail`, `cancel`, `resend` and
  `batch-resend`, recipient `resend` and `batch-resend`, template `duplicate` and `copy-for-tenant` are POST only and
  check the CSRF token `crudit` (a refused token gives a message and a redirection, as for the delete). The "send",
  "resend" and "test mail" modals post a form with the token, the "cancel", "duplicate" and "copy for tenant" actions
  are `POST` Crudit actions, and the batch resends are Crudit batch forms (`BatchResendType`, `ids` and `all_page` in
  the body). Public: the confirmation of an unsubscription (`confirm_unsubscribe`) and of a consent (`confirm_consent`)
  are POST, from a form of their page; their signed token stays in the URL. A prefetch, a link checker or an image tag
  no longer cancels a mail or unsubscribes someone.
  See [UPGRADE-1.15.md](UPGRADE-1.15.md#state-changing-routes-are-post-only).
- Sending: `Sender::send()` catches `\Throwable`, not only `\Exception`. A template that raises an `Error` (a type
  error, a value PHP refuses) puts its recipient in error, with the message, and the other recipients of the mail are
  sent; it used to stop the command with the recipient still "sending", which the next run took again first.
  `RecipientRepository::findRecipientsSending()` orders by `id` (oldest first), and its conditions are grouped.
- Mail templates: `range()` and `..` are limited to `lle_hermes.mail_twig.max_range` items (10000 by default), above
  which the recipient is in error with a template error, instead of filling the memory of the process. The
  application keeps the `range` of Twig (`MailRangeExtension` is only given to `MailTwigEnvironment`).
- Mail transport (`Mail::getDsn()`): `MailTransportFactory` accepts a DSN of a scheme of `lle_hermes.dsn_schemes`
  (`smtp` and `smtps`; `sendmail://default?command=...` ran a command) or the reference `@name` of a transport of
  `lle_hermes.transports`, whose DSN stays in the configuration and not in the database. A refused transport gives
  an error without the DSN. The mailer of a DSN is kept during the run, not rebuilt for each recipient.
  See [UPGRADE-1.15.md](UPGRADE-1.15.md#mail-transport-dsn-schemes-and-references).
- Bounce mailbox: the connection is `/pop3/ssl` with a verified certificate by default (`bounce_encryption`,
  `bounce_validate_cert`; it was `/pop3/novalidate-cert`, and the `$ssl` argument of `recoverAll()` did nothing and is
  removed). `bounce_verp` signs the return path of the mails (`BounceReturnPath`) and only accepts signed bounces. The
  claimed `Original-Recipient` is cleaned and validated, the stored content is cut to 10 000 characters, and the
  subject is tested before it is read.
  See [UPGRADE-1.15.md](UPGRADE-1.15.md#bounce-mailbox).
- Statistics: only the `http(s)` links are rewritten to count the clicks, not `mailto:`, `tel:` or `#anchors`. The
  consent still only commands the opening pixel.
- Images in base64 (`MailBuilder::attachBase64Img()`): only a real png, jpeg or gif of 5 MB at most is written (name:
  sha-256 of the content, extension of the real type), `max_base64_images` (20 by default) images per mail at most, the upload directory is created
  and a write that fails is no longer ignored. What does not pass stays in the HTML. A huge image no longer empties
  the HTML of the mail.
- Back-office previews: the `<iframe>` of the mail and template HTML has `csp` (no remote resource) and
  `referrerpolicy="no-referrer"`: the remote images of a mail are not shown in the preview.
- Configuration: `bounce_port`, `recipient_error_retry`, `recipient_max_retry` and
  `attachment_nb_days_before_deletion` are integers with a minimum (a number between quotes is still accepted); the
  required values cannot be empty and `app_secret` needs 16 characters at least. See
  [UPGRADE-1.15.md](UPGRADE-1.15.md#configuration-is-checked).
- `composer.json`: the packages the code uses are declared (`symfony/console`, `form`, `routing`, `security-bundle`,
  `doctrine/doctrine-bundle`... and `ext-ctype`, `ext-json`, `ext-mbstring`) and the `symfony/orm-pack` meta-package is
  gone. CI: workflows with read-only permissions and pinned actions, a PHPUnit matrix (Symfony 7 and 8, newest and
  oldest dependencies), `composer audit`, Dependabot.
- Statistics links (`MailBuilder`): each `<a>` tag is read attribute by attribute instead of one regular expression
  over the whole HTML (single quotes, no quotes, line breaks, a `>` in a value, upper case are understood; the rest of
  the HTML is left as it is). The `Link` of an address with an entity (`&amp;`) is found again instead of being created
  for each recipient, the links of a mail are looked for once and the new ones saved with one flush (it was one query
  and one flush per link and per recipient), the URL in the attribute is escaped, and a URL of more than 255
  characters (the size of `Link::$url`, which made the whole sending fail) is left uncounted.
- Sending loop (`Sender::sendAllRecipients()`): one flush per recipient (it is saved as soon as it is done, so that it
  is not sent again if the process stops) instead of two, and the totals and the status of the mail are computed once
  per mail when the loop ends, in one pass over its recipients, instead of four passes after each recipient (and
  also when the loop stops on an exception). The emails in error are looked up in a set.
- Attachment voters (`MailAttachmentVoter`, `TemplateAttachmentVoter`): a user that does not implement
  `MultiTenantInterface` is treated as a user without tenant instead of raising an `Error`, and the file of a mail must
  be of the `mail_attached_file` configuration (a file of a template with the same id is not read as the file of the
  mail). The administrators of the whole application (no tenant and `ROLE_HERMES_ALL_TENANTS`) still reach every mail and template.
- Require Symfony `^7.2 || ^8.0` (7.0 and 7.1 are no longer supported: first versions without deprecation on PHP 8.4),
  the Symfony contracts `^3.5` and `psr/log` `^3.0`.
- Require `2lenet/crudit-bundle` ^1.24.2 (the `get()` of the datasources goes through the query builder, which the
  isolation of the tenants relies on). Crudit gives the bricks of the tabs a role of their own, and a tab is displayed
  when one of its bricks is granted: the tabs of the mail, template, link, type and email error pages need new roles
  (`ROLE_HERMES_MAIL_SUBLIST_RECIPIENTS`...), listed in
  [UPGRADE-1.15.md](UPGRADE-1.15.md#crudit-1242-required-new-roles-for-the-tabs-of-the-pages).
- Bounce mailbox: `MailRecoverer` walks the whole mailbox (`limit` is the number of bounces read per run) and deletes
  the bounces it refuses (`lle_hermes.bounce_rejected`, `delete` by default): 50 forged messages at the head of the box
  can no longer hide the real ones. `TrackingUrlSigner` uses a key derived for tracking only,
  `TemplateAttachmentVoter` checks the configuration of the file like `MailAttachmentVoter`, and `Sender` does not run
  `updateMail()` when the entity manager is closed (it would hide the first error).
- Personalized templates: the tenant of a new template is set by `PersonalizedTemplateDatasource::newInstance()`, no
  longer by a hidden `tenantId` field of the form, which could be changed to create a template for another tenant.
  The constructor of `PersonalizedTemplateType` loses its `MultiTenantManager` argument (and a template edited keeps
  its tenant).
- Multi-tenant: a user that has a tenant only reaches what belongs to it, in the lists and on the routes alike; a user
  with no tenant and the role `ROLE_HERMES_ALL_TENANTS` reaches everything (`MultiTenantManager::canSeeAllTenants()`,
  `isOwner()`, `mustFilterByTenant()`: the datasources of mails, recipients and personalized templates filter on the
  tenant of every other user). A new personalized template needs a tenant: the form asks an administrator of all the
  tenants to choose it (field `tenant`, new templates only). A mail created by such an administrator has none either.
  "Copy for a tenant" still needs a user that has a tenant.
  The route of the autocomplete of that field is `lle_hermes.tenant_autocomplete_route` (Crudit's guess by default).
- Dashboard (`MailController::dashboard()`): the mails and types are restricted with `MultiTenantManager::filterByTenant()`,
  like the lists: a user without tenant nor `ROLE_HERMES_ALL_TENANTS` no longer sees the mails of every tenant on it
  (`MailRepository::getDashboardMails()` and `TypeTemplateRepository::findWithMails()` take that filter as a closure).
