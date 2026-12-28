# Upgrade to 1.15

## Why

Up to 1.14, mail templates (`subject`, `senderName`, `html`, `text`) were compiled with the **application** Twig
environment. Anyone allowed to edit a template — or to compose a mail whose body is compiled — could read the
application globals (`{{ app.request.server.get('DATABASE_URL') }}`, `APP_SECRET`…), include template files and call
every Twig function of the project, including those querying the database. The template validator even executed the
template when it was saved.

1.15 renders mail templates with a dedicated, sandboxed environment. See
[Mail templating](docs/templating.md#allowed-twig-sandbox) and
[Configuration](docs/configuration.md#mail-templates-twig-environment).

## Crudit ^1.24.2 required: new roles for the tabs of the pages

The bundle now requires `2lenet/crudit-bundle` ^1.24.2: the menu uses `LinkElement::setTranslationDomain()` (1.21.4), the
Crudit routes are protected by a CSRF token (1.23, see [Behaviour changes](#behaviour-changes)), and `get()` of the
datasources goes through the query builder only from 1.24, which the isolation of the tenants relies on.

Follow [UPGRADE-1.24](https://github.com/2lenet/CruditBundle/blob/main/UPGRADE-1.24.md) of Crudit. Hermes already gives a
role to its menu links and to its actions. **The bricks of the tabs of its pages, which had none, now have a role of
their own** (`ROLE_<CRUD>_<BRICK TYPE>_<TAB>`), and a tab is displayed when one of its bricks is granted. **Until a user
is given these roles, the tabs of the pages disappear for them.** Grant them to the users who must keep seeing these tabs
(with CruditPlatform, run the credentials warmup):

| Page | Tab | Role |
|---|---|---|
| mail | recipients | `ROLE_HERMES_MAIL_SUBLIST_RECIPIENTS` |
| mail | copy recipients | `ROLE_HERMES_MAIL_SUBLIST_CCRECIPIENTS` |
| mail | links (statistics) | `ROLE_HERMES_MAIL_SUBLIST_LINKS` |
| mail | attached files | `ROLE_HERMES_MAIL_ENTITYFILE_ATTACHEDFILES` |
| template | attached files | `ROLE_HERMES_TEMPLATE_ENTITYFILE_ATTACHEDFILES` |
| personalized template | attached files | `ROLE_HERMES_PERSONALIZED_TEMPLATE_ENTITYFILE_ATTACHEDFILES` |
| template type | templates | `ROLE_HERMES_TYPETEMPLATE_SUBLIST_TEMPLATES` |
| link | openings | `ROLE_HERMES_LINK_SUBLIST_LINKOPENING` |
| email in error | errors | `ROLE_HERMES_EMAIL_ERROR_SUBLIST_ERRORS` |

These are the roles of what is displayed, not of the files themselves: reading, adding and deleting a file keep their
own roles (`ROLE_HERMES_MAIL_ENTITYFILE_READ`, `_WRITE` and `_DELETE`, and the ones of the templates, see
[Files attached to mails and templates: roles](#files-attached-to-mails-and-templates-roles)). Your own tabs, actions and menu links, and the ones you add to the Hermes
crud configs, need a role too (`generate_default_role` no longer exists).

## Symfony ^7.2 required

Symfony 7.0 and 7.1 (end of life) are no longer supported: the bundle requires `symfony/*` `^7.2 || ^8.0` (the first
versions that run without deprecation on PHP 8.4), the Symfony contracts `^3.5`, and `psr/log` `^3.0` (declared, it is
used to log the unsigned links that are still accepted).

## Multi-tenant: the role `ROLE_HERMES_ALL_TENANTS` for the administrators of the whole application

With `tenant_class`, a user that has a tenant only reaches what belongs to it (lists, show, edit, delete, attachments of
mails, recipients and templates). A user reaches **every** tenant only if it has **no tenant** (`getTenantId()` is `null`)
**and** the role **`ROLE_HERMES_ALL_TENANTS`**: a missing tenant alone (account badly created, tenant not attached yet)
opens nothing: such a user only reaches what has no tenant (its lists show those only, not the tenants), and the role does nothing for a user that has a tenant.
**Give `ROLE_HERMES_ALL_TENANTS` to the administrators that used to see everything.**

A new personalized template needs a tenant: such an administrator chooses it in the form
(`lle_hermes.tenant_autocomplete_route` is the route of the autocomplete of the tenants, when Crudit's guess is wrong).
"Copy for a tenant" still needs a user that has a tenant.

## Mail status `partially_sent` renamed to `sent_with_errors`

The status of a mail sent with at least one recipient in error is now `sent_with_errors`
(displayed "Sent with errors"). The constant `Mail::STATUS_SENT_WITH_ERRORS` is added; `Mail::STATUS_PARTIALLY_SENT`
is kept as a deprecated alias of it (same value, `sent_with_errors`) and will be removed in 2.0. The translation key
`status.partially_sent` is replaced by `status.sent_with_errors`.

When deploying, update the mails already stored with the old status (before running `lle:hermes:check-templates`
below, which looks for `sent_with_errors` mails):

```sql
UPDATE lle_hermes_mail SET status = 'sent_with_errors' WHERE status = 'partially_sent';
```

In your own code, replace `Mail::STATUS_PARTIALLY_SENT` by `Mail::STATUS_SENT_WITH_ERRORS`, and the string
`'partially_sent'` (not covered by the alias) by `'sent_with_errors'`.

## Before upgrading: list what your templates use

1.15 is a minor version: a project requiring `^1.x` receives it with a plain `composer update`. Run the check below
**before** updating Hermes on a project, and complete the allow-list in the same deployment if needed.

Run this read-only query on each production database and look for tags, filters and functions that are not in the
default list ([Mail templating](docs/templating.md#allowed-twig-sandbox)), and for any `app.`, `include`, `source`.
The query is written for MySQL / MariaDB:

```sql
SELECT 'template' AS source, t.code AS ref, t.tenant_id,
       CONCAT_WS('\n', t.subject, t.sender_name, t.html, t.text) AS content
FROM lle_hermes_template t
WHERE CONCAT_WS('', t.subject, t.sender_name, t.html, t.text) LIKE '%{%'

UNION ALL

SELECT 'mail', MIN(m.id), MIN(m.tenant_id),
       MIN(CONCAT_WS('\n', m.subject, m.html, m.text))
FROM lle_hermes_mail m
LEFT JOIN lle_hermes_template t ON t.id = m.template_id
WHERE m.created_at >= NOW() - INTERVAL 6 MONTH
  AND CONCAT_WS('', m.subject, m.html, m.text) LIKE '%{%'
  AND (t.id IS NULL OR NOT (m.html <=> t.html AND m.subject <=> t.subject AND m.text <=> t.text))
GROUP BY MD5(CONCAT_WS('\n', m.subject, m.html, m.text));
```

The second part lists mails whose content differs from their template (mails composed or edited by hand). The result
may contain text typed by users: keep it local.

Once 1.15 is installed (on a copy of the production database, or right after deploying, before the sending workers
run), list exactly what the sandbox refuses:

```bash
bin/console lle:hermes:check-templates
```

It checks templates, template translations and mails that may still be sent (`draft`, `sending`, `error`,
`sent_with_errors`) without rendering them, prints the refused fields with the reason and exits with a failure code if
any. Mails sharing the same content (most of them reuse the content of their template) are reported once, with their
number of occurrences; mails are read by batches, so the command can run on a large `lle_hermes_mail` table. Fix them,
or allow the construct, until it succeeds.

Like the template validator, the command does not render templates: it reports syntax errors and constructs refused by
the sandbox, not what only fails at rendering — an unknown route given to `url()`, a method or property read on an
object. Mail data are stored as JSON, so objects only concern code calling `MailTemplater` directly.

## Behaviour changes

- **Templates are sandboxed by default.** A construct outside the allowed list is refused when the template is saved,
  and a mail using it puts its recipients in `error` (`Template error: …`) instead of being sent. Allow what your
  templates legitimately need with `lle_hermes.mail_twig.sandbox.allowed_*`.
- **No application globals, no template files, no project extensions.** `app`, `include`, `source`, `embed`, `extends`
  and the functions/filters of your own Twig extensions are gone from mail templates. Routing (`url`, `path`),
  translation (`trans`) and Intl (`format_*`) are kept when the application has them. Add other extensions with
  `lle_hermes.mail_twig.extensions` (and allow their functions/filters); extensions using a runtime class are
  supported (the application runtime loader is kept).
- **Objects are no longer readable.** Mail data are stored as JSON, so this only concerns code passing objects to
  `MailTemplater` directly: pass arrays instead.
- **Project extensions may depend on the application environment.** An extension listed in
  `lle_hermes.mail_twig.extensions` that receives `Twig\Environment` closes a cycle (twig → `HermesExtension` →
  `MailTwigEnvironment` → your extension → twig). TwigBundle adds extensions with `addExtension()` calls, so the
  container resolves it; do not inject `HermesExtension` or `MailTwigEnvironment` in the constructor of a service
  that `twig` needs to be built.
- **`MailBuilder`, `HermesExtension` and `TwigSyntaxValidator` receive `MailTwigEnvironment`.** If you decorate or
  extend them, inject `Lle\HermesBundle\Twig\MailTwigEnvironment` (service `lle_hermes.mail_twig`) rather than
  `Twig\Environment`.
- **Your own rendering of template strings must use `MailTwigEnvironment`.** A preview or a custom templater still
  built on the application `Twig\Environment` keeps the 1.x exposure.
- **`TwigSyntaxValidator` checks with the mail environment without rendering**: it no longer runs the template (no
  database query, no data needed). It now also applies to `subject` and `senderName` of templates, and to the
  `subject`, `html` and `text` of mails (a mail edited by hand from the back office is checked when saved). It reports a forbidden
  construct with its own message (`validator.twig_syntax.forbidden`). Errors that only happen at rendering — an
  unknown route given to `url()`, for instance — are no longer reported when saving, but on the recipient when sending.
  Its constructor now requires `MailTwigEnvironment`.
- **Back office screens show template errors** (`Template error: …`) instead of failing: `lle_hermes_get_templater`
  returns a `MailPreviewTemplater`. Do not use it to render a mail you send.
- **`MailTemplater` with another environment is deprecated**: it still works (without sandbox) and triggers a
  deprecation; 2.0 will require `MailTwigEnvironment`.
- **Template errors are not retried** and no longer put the whole mail in `error`: only the failing recipient is.
- **`twig/twig` ^3.28 is required** (strict sandbox policy).
- **`2lenet/crudit-bundle` ^1.24 is required.** Upgrade Crudit with Hermes and follow its
  [UPGRADE-1.23](https://github.com/2lenet/CruditBundle/blob/main/UPGRADE-1.23.md) (CSRF protection to enable…) and
  [UPGRADE-1.24](https://github.com/2lenet/CruditBundle/blob/main/UPGRADE-1.24.md) (default roles).
  The mail HTML fields use `MailHtmlType`: Crudit does not filter their HTML. A form of your own editing mail HTML
  with `CKEditorType` must use `MailHtmlType` (or `'sanitize' => false`), or Crudit will strip the template.
- **The mail delete only accepts POST with the `crudit` CSRF token**, as the other Crudit deletes. A link written by
  hand to `/mail/delete/{id}` must use `data-crudit-post`.
- **`PersonalizedTemplateType`**: `MultiTenantManager` stays its first constructor argument (and a `protected` property), and the new last one is
  the route of the autocomplete of the tenants. The hidden `tenantId` field is gone (the tenant is set from the user).
- **An unsigned `fallback` of a link whose mail was purged** gives a 404 (it used to redirect): an URL that is not
  signed is never followed, which closes the open redirect.
- **Logs**: while `tracking.legacy_links_until` or `tokens.legacy_md5_until` is not set (or not reached), each
  URL without signature and each md5 token that is accepted is logged at `info` level: use them to see
  when the old links are no longer used, and set the day.
- **The attachment directory of a mail is deleted with the mail** (`MailAttachmentListener`, once the flush is
  committed), for any `EntityManager::remove()` of a mail. A project which deleted it itself after removing a mail can
  drop that code. A purge of mails by a DQL or SQL `DELETE` does not trigger it: keep deleting the directories there.
  The `EntityFile` attachments (`mail_attached_file`) are deleted with the mail too, rows and contents (entity-file-bundle 1.4,
  `delete_with_entity`, see [below](#entity-file-bundle-14-required)); `lle:hermes:delete_attachments` still removes the ones of old mails that stay.
- **The HTML previews are in an `<iframe sandbox>`**: the scripts of a template do not run there. A project which
  overrides these templates should add the attribute.

## MJML editor: the source comes from the `data-mjml` attribute

The `lle_hermes_mjml` form widget (`@LleHermes/form/custom_types.html.twig`) no longer writes the MJML source inside
the `.lle_hermes_mjml_editor` element: it puts it, escaped, in its `data-mjml` attribute, and `assets/js/app.js` gives
it to GrapesJS with `components` (`fromElement: false`). A stored `<img onerror>` in an MJML source used to run when
the edit page opened.

If your project overrides this widget or initialises GrapesJS itself, do the same: read `element.dataset.mjml`, do not
put the source in the markup of the page. The compiled `src/Resources/public/app.js` of the bundle is updated: run
`bin/console assets:install` so that the editor reads the attribute.

`MjmlType` now takes a `TranslatorInterface` in its constructor (autowired). Subclasses must pass it.

## Tracking URLs are signed

The opening pixel (`mail_opened`) and the redirection of the links (`statistics`) were public routes whose only
parameters were database ids: anyone could walk through them and read the target of every link, including personal ones
(check-in, offers, password reset...). The mails now carry a signature (`s`, HMAC of the ids made with `app_secret`),
a link that does not belong to the mail of the recipient gives a 404. The `fallback` parameter (the target followed when
the link or the recipient no longer exists) is kept but covered by the signature: an unsigned `fallback` is never
followed, so the old mails (unsigned) give a 404 instead of a redirection when their link was purged.

The mails sent before the upgrade have no signature, so their URLs are still accepted. Once they are no longer opened,
refuse them:

```yaml
lle_hermes:
    tracking:
        legacy_links_until: '2027-03-31'
```

Until then, the unsigned URLs keep the old weakness. Changing `app_secret` invalidates the signed URLs already sent.
`MailBuilder` and `StatisticsController` take a `TrackingUrlSigner` (autowired); subclasses must pass it.

## Files attached to mails and templates: roles

The `attached_file` configuration (files of the templates) was readable by anyone, and the upload and the delete of
`attached_file` and `mail_attached_file` were open to every logged in user. Reading, uploading and deleting now have a
role of their own, to give to the users independently (as for the `lle_entity_file` configurations of a project):

| Files of | Read | Upload | Delete |
| --- | --- | --- | --- |
| a mail | `ROLE_HERMES_MAIL_ENTITYFILE_READ` | `ROLE_HERMES_MAIL_ENTITYFILE_WRITE` | `ROLE_HERMES_MAIL_ENTITYFILE_DELETE` |
| a global template | `ROLE_HERMES_TEMPLATE_ENTITYFILE_READ` | `ROLE_HERMES_TEMPLATE_ENTITYFILE_WRITE` | `ROLE_HERMES_TEMPLATE_ENTITYFILE_DELETE` |
| the template of a tenant | `ROLE_HERMES_PERSONALIZED_TEMPLATE_ENTITYFILE_READ` | `…_WRITE` | `…_DELETE` |

Give them to the profiles that had `ROLE_HERMES_MAIL_SHOW` / `_EDIT` and the template roles, otherwise the "Attached
files" tab is empty and the upload is refused. `ROLE_HERMES_MAIL_READATTACHMENT` is no longer used.

With `tenant_class`, the mail or the template of the file must belong to the tenant of the user, and a global
template is the business of the `TEMPLATE` roles only, the template of a tenant the one of the `PERSONALIZED_TEMPLATE`
roles. The configurations ask `HERMES_*_ENTITYFILE_*` attributes (without `ROLE_`), which `MailAttachmentVoter` and
`TemplateAttachmentVoter` turn into these roles: a role given as is would be granted without the tenant check.

If your project reads the template files from a public page, open that route in your own `access_control` and do not
rely on the bundle. You can still set other roles in `lle_entity_file.configurations.attached_file` and
`mail_attached_file` (`role`, `role_write`, `role_delete`).

## entity-file-bundle 1.4 required

Hermes stores its attachments (`mail_attached_file`, `attached_file`) with `2lenet/entity-file-bundle`, now `^1.4`
(Composer refuses an older one). Follow its [UPGRADE-1.4.md](https://github.com/2lenet/EntityFileBundle/blob/1.4.0/UPGRADE-1.4.md). What it means for Hermes:

- **Migration and duplicates, to deal with first**: the table `lle_entity_file` gets a unique index on `(config_name, path)`, and the stored paths
  of the new files start with a random prefix. Up to 1.3 the path was `time()_name`: **two mails sent within the same second with an attachment of the same name
  have the same path**, which is common in Hermes (a loop sending an `invoice.pdf` to each customer). Look for them in `mail_attached_file` (and `attached_file`):

  ```sql
  SELECT config_name, path, COUNT(*), GROUP_CONCAT(entity_id) AS mail_ids
  FROM lle_entity_file
  WHERE config_name IN ('mail_attached_file', 'attached_file')
  GROUP BY config_name, path HAVING COUNT(*) > 1;
  ```

  - The migration of the unique index **fails** while such rows exist.
  - These rows share **one stored file**: the second sending overwrote the first one, so the mails sent earlier may have left with the attachment of
    another recipient. It is an old bug, worth checking for the mails concerned.
  - **Delete the duplicate rows in SQL, before the `composer update`** (and before running `lle:hermes:delete_attachments` or deleting mails once 1.4 is installed):
    with 1.4, anything that goes through the ORM (`$em->remove()` of a row, the removal of a mail, `lle:hermes:delete_attachments`, which calls
    `EntityFileManager::delete()`) also deletes the stored file, which the other rows still point to. A SQL `DELETE` triggers no listener and leaves the file:

    ```sql
    -- keeps the newest row of each path: its upload is the one the stored file holds
    DELETE e FROM lle_entity_file e
    JOIN lle_entity_file k ON k.config_name = e.config_name AND k.path = e.path AND k.id > e.id
    WHERE e.config_name IN ('mail_attached_file', 'attached_file');
    ```

    The other mails of the `mail_ids` list lose their attachment row: the content they were sent with was already overwritten in 1.3.
    The two queries are written for MySQL and MariaDB (`GROUP_CONCAT`, `DELETE … JOIN`): adapt them to your database.
- **Voters**: nothing to do for the voters of Hermes, which accept the mail or the template and its file. A voter of your own on
  `HERMES_*_ENTITYFILE_*`, or on another `lle_entity_file` configuration of your project, must accept both subjects.
- **Files removed with their entity**: the attachments of a mail or of a template are removed, rows and stored contents, when the entity
  is removed with `EntityManager::remove()` (`delete_with_entity: true` is set by Hermes, you can turn it off in `lle_entity_file.configurations.<name>`).
  A DQL or SQL `DELETE` triggers nothing.
- **Refused extensions**: with the default exclusion mode, the files sent through the dropzone of the "Attached files" tab, **of the mails
  (`mail_attached_file`) as well as of the templates (`attached_file`)**, are refused (415) when their extension is
  an executable, a script (`js`, `sh`...), a Java archive or an Office document with macros (`xlsm`, `docm`...). Attachments built by the application
  (`MailDto::addAttachment()`) are not checked. If your users attach such files, switch the configuration concerned to
  `included_mime_types` as described in the guide of the bundle (an `.xlsm` needs two types, see its checklist).
- **Long names**: `save()` does not check the length of a name, only the upload route does: a name longer than 222 bytes gives a path that does not fit
  in the column. `AttachmentService` now cuts the name of the attachments it saves (the extension is kept).
- **Permissions**: the default storage now creates files in `0640` and directories in `0750`: change the ones already in `data/`.

## Unsubscription and consent tokens are HMAC

The token of the unsubscription and consent links was `md5(email . type . app_secret)`: fast to compute, so whoever
receives a mail can try secrets offline against the token of their own link, and `app_secret` is usually the one of
the whole application (CSRF, remember me...). The new links carry a HMAC-SHA256 made with a key derived from
`app_secret` for Hermes only, different for each purpose (unsubscription, consent, confirmation of a consent).

The links of the mails already sent keep working, as they must: the old tokens are accepted until the day set in

```yaml
lle_hermes:
    tokens:
        legacy_md5_until: '2032-12-31'
```

(always, without it). Leave it empty until the oldest mail whose link people can still use is gone. Whatever the
setting, the old tokens still expose `app_secret` to an offline attack while they are valid: use a secret of Hermes
that is not the one of the application, as long and random as possible (`lle_hermes.app_secret`), and change it if the
old one was weak, which invalidates the links already sent. `UnsubscribeManager` and `ConsentTokenManager` take a
`TokenSigner` (autowired); subclasses must pass it.

## State changing routes are POST only

These routes answer a GET with a 405 now:

| Route | Used to |
| --- | --- |
| `lle_hermes_crudit_mail_send`, `_send_testmail`, `_cancel` (`/mail/cancel/{id}`), `_resend`, `_batch_resend` | send, send a test, cancel, resend (a mail, a selection) |
| `lle_hermes_crudit_recipient_resend`, `_batch_resend` | resend (a recipient, a selection) |
| `lle_hermes_template_duplicate`, `lle_hermes_crudit_template_copyfortenant` | duplicate, copy for a tenant |
| `confirm_unsubscribe`, `confirm_consent` (public) | confirm an unsubscription, a consent |

The back office ones check the CSRF token `crudit` (field `_token`, or the `crudit-csrf-token` meta that Crudit's
JavaScript reads), as the Crudit delete does. If your project:

- links to one of these routes, in a template or a `ItemAction` of its own, send a POST instead: `->setMethod('POST')`
  on the Crudit action (the link becomes a form with the token), or a `<form method="post">` with
  `<input type="hidden" name="_token" value="{{ csrf_token('crudit') }}">`;
- overrides `@LleHermes/modal/_confirm_send_mail.html.twig`, `_confirm_resend_mail.html.twig`,
  `_confirm_resend_recipient.html.twig`, `crud/mail/_modal_send_testmail.html.twig`, `unsubscribe/index.html.twig` or
  `consent/index.html.twig`, port the change (a form instead of the link);
- overrides the controllers: `MailController::send()`, `cancel()` and `resend()`, `RecipientController::resend()`
  and `TemplateController::duplicate()` now take the `Request` (first argument), and `sendTestMail()` reads `email`
  from the body of the request, not the query string. The batch resends read their selection from the posted
  `BatchResendType` form (`lle_hermes_batch_resend[ids]`, `[all_page]`), no longer from `?ids=` and `?all_page=`.

The tokens of the public confirmations are the ones of the unsubscription and consent links (see above): they stay in
the URL, which a third party cannot build without them.

## Mail transport: DSN schemes and references

`MailDto::setDsn()` fills `lle_hermes_mail.dsn`, which holds the login and the password of the SMTP account in
the database, and Hermes gave the value to `Transport::fromDsn()` whatever its scheme: `sendmail://default?command=...`
ran a command. Now:

- a DSN is only accepted with a scheme of `lle_hermes.dsn_schemes` (`smtp` and `smtps` by default; add the ones you
  really use: `ses+smtp`...). A mail with another one is not sent (its recipients are in error, without the DSN in the
  message);
- a mail can name a transport of the configuration instead, which keeps the password out of the database:

```yaml
lle_hermes:
    transports:
        marketing: '%env(MAILER_DSN_MARKETING)%'
```

```php
$mailDto->setDsn('@marketing');
```

Existing rows keep their plaintext DSN: `UPDATE lle_hermes_mail SET dsn = NULL WHERE status IN (...)` for the mails that
are done removes the passwords that are no longer needed. A project that builds the DSN itself (from the
configuration of a tenant...) keeps working with `smtp` and `smtps`, but its credentials stay in the database: declare
the transports instead, or store only what identifies the account and build the DSN in your own `MailerInterface`.

## Mail templates: `range()` is limited

`{% for i in range(1, 1000000000) %}` in a template written from the back office filled the memory of the process
that sends the mails. `range()` and `..` are now limited to `lle_hermes.mail_twig.max_range` items (10000 by default);
a template that asks for more has its recipient in error ("range() is limited to N items"). The limit does not stop
every loop (nested loops, a string that doubles...): run `lle:hermes:send` with a `memory_limit` and
`timeout`, and keep the writing of mail templates for people you trust.

## Bounce mailbox

`lle:hermes:recover-errors` opened the mailbox with `{host:port/pop3/novalidate-cert}`: the password went through a
connection that was not required to be encrypted, and the certificate was never checked. Now:

- `bounce_encryption` is `ssl` by default (implicit TLS, usually port 995) and the certificate is verified
  (`bounce_validate_cert: true`). A server that only speaks plain POP3 on port 110 has to say it:
  `bounce_encryption: none` (or `tls` for STARTTLS). `MailRecoverer::recoverAll()` and `Pop3Manager::login()` lose their
  `$ssl` argument, which was not used;
- `bounce_verp: true` (off by default) signs the return path and refuses the bounces that are not signed, which is the
  only protection against a message written to the mailbox to block an address. It needs a mailbox that accepts
  `+tag` addresses. **With `bounce_verp`, a bounce that is not signed is deleted without being processed**
  (`bounce_rejected: delete`, the default; `keep` leaves it in the mailbox), so that forged messages cannot fill the
  head of the box: the bounces of the mails sent before you turn `bounce_verp` on are lost. Without `bounce_verp`
  nothing is deleted, and `Final-Recipient` is read when `Original-Recipient` is missing. Turn it on once those are bounced, or use
  `bounce_rejected: keep` during the transition. The mailbox is now read in full, not only its first 50 messages;
- the address in a bounce has to be valid (255 characters at most), and `Error::$content` is cut to 10 000 characters.

## Configuration is checked

A configuration that was wrong used to be accepted and failed later, or never. The container now refuses it when it is
built:

- `app_secret` needs 16 characters at least (a random string of its own: the signatures of the public links depend on
  it). Changing it invalidates the signed links of the mails already sent;
- `root_dir`, `app_secret`, `app_domain`, `bounce_host`, `bounce_user` and `bounce_password` cannot be empty;
- `bounce_port` (1 to 65535), `recipient_error_retry` and `recipient_max_retry` (0 or more) and
  `attachment_nb_days_before_deletion` (1 or more) are integers. `'993'` between quotes and `%env(int:...)%` still work.
  A `%env(...)%` without the `int:` processor gives a string: add it.

## Dependencies

`composer.json` no longer requires the `symfony/orm-pack` meta-package: it brought `doctrine/doctrine-bundle` (now
required), `doctrine/orm` (still required) and `doctrine/doctrine-migrations-bundle`, which Hermes does not use. A project
that relied on Hermes for the migrations bundle has to require it itself.

## Temporary escape hatch

```yaml
lle_hermes:
    mail_twig:
        sandbox:
            enabled: false
```

keeps the dedicated environment (still no globals nor file access) without the sandbox, while you fix templates. Do not
keep it.
