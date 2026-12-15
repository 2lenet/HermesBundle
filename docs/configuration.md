# Configuration

## Environment variables

You must configure somme environment variables in `.env`:

```dotenv
LLE_HERMES_DOMAIN=domain.of.app # Used for generating links (unsubscription, tracking, statistics)
LLE_HERMES_BOUNCE_HOST=host.bounce.com
LLE_HERMES_BOUNCE_PORT=110
LLE_HERMES_BOUNCE_USER=user@bounce.com
LLE_HERMES_BOUNCE_PASSWORD=pass
```
Don't put any protocol in the app_domain.

## Locales

You must configure locales for [Crudit](https://github.com/2lenet/CruditBundle) dependency. For that, add the following lines in `config/services.yaml`:

```yaml
# config/services.yaml
parameters:
    locales: ['en', 'fr']
    default_locale: 'en'
```

## Layout

By default, the bundle automatically add icons in the menu, you can remove them by adding this line in `config/packages/lle_hermes.yaml`:

```yaml
# config/packages/lle_hermes.yaml
lle_hermes:
    menu_icons: false
```

Icons are images by default (the Hermes logo on every entry). To get a Font Awesome icon on each sub-entry and the
Hermes logo on the main one, set the style:

```yaml
# config/packages/lle_hermes.yaml
lle_hermes:
    menu_icon_style: fontawesome   # 'image' (default) or 'fontawesome'
```

`menu_icon_style` has no effect when `menu_icons` is `false`.

To draw a separator above the Hermes menu (shown only to the users who can see the menu), set:

```yaml
# config/packages/lle_hermes.yaml
lle_hermes:
    menu_separator: true   # false by default
```

## File storage

### Images converted from base64

You can configure the path for the images converted from base64. By default, path is `/upload/images/`:

```yaml
# config/packages/lle_hermes.yaml
lle_hermes:
    upload_path: '/uploads/
```

### Attachments

You can configure the path for the attachments. By default, path is `/data/hermes/attachments/`:

```yaml
# config/packages/lle_hermes.yaml
lle_hermes:
    upload_path: '/data/attachments/
```

Make sure that those repositories exist and have the correct rights !

## Template entity

Regardless of the `translatable_mail` setting, the bundle exposes a single contract for the template entity: `Lle\HermesBundle\Contracts\TemplateInterface`. Doctrine resolves it to the correct concrete class at runtime.

Always use `TemplateInterface` when type-hinting in your application code — never import `Template` or `TranslatableTemplate` directly:

```php
use Lle\HermesBundle\Contracts\TemplateInterface;
use Lle\HermesBundle\Contracts\TemplateRepositoryInterface;

class MyService
{
    public function __construct(
        private TemplateRepositoryInterface $templateRepository,
    ) {}

    public function doSomething(TemplateInterface $template): void
    {
        // ...
    }
}
```

## Translatable templates

By default, the bundle uses [Gedmo Translatable](https://github.com/doctrine-extensions/DoctrineExtensions/blob/main/doc/translatable.md) to make the `Template` translatable fields (`libelle`, `senderName`, `senderEmail`, `subject`, `html`, `mjml`, `text`) editable per locale. When enabled, the bundle automatically prepends the required `doctrine` (mapping for `Gedmo\Translatable\Entity`) and `stof_doctrine_extensions` (translatable listener) configurations.

If you don't want translatable templates, disable the feature:

```yaml
# config/packages/lle_hermes.yaml
lle_hermes:
    translatable_mail: false
```

When `translatable_mail` is `false`:
- `TemplateType` and `PersonalizedTemplateType` render their translatable fields as plain inputs instead of the `GedmoTranslatableType` widget.
- The bundle does **not** prepend the Gedmo / Stof translatable configuration — your project is free to leave them out entirely.

## Mail templates Twig environment

Mail templates are rendered by a dedicated, sandboxed Twig environment (service `lle_hermes.mail_twig`, autowirable as
`Lle\HermesBundle\Twig\MailTwigEnvironment`). See [Mail templating](templating.md "Allowed Twig (sandbox)") for what
templates may use by default.

It contains the Twig core, `HermesConsentExtension` and, when your application has them, the routing
(`twig.extension.routing`), translation (`twig.extension.trans`) and Intl (`twig.extension.intl`) extensions. To let
templates use a function or filter of your project, add its extension **and** allow the function or filter:

```yaml
# config/packages/lle_hermes.yaml
lle_hermes:
    mail_twig:
        extensions:
            - Lle\ConfigBundle\Twig\ConfigExtension   # service id of the Twig extension
        sandbox:
            allowed_functions: ['get_config_value']
            allowed_filters: []
            allowed_tags: []
```

Extensions declaring runtime callables (`new TwigFilter('foo', [FooRuntime::class, 'foo'])`) work as in the
application: the application runtime loader is kept.

To check the templates and the mails not sent yet against the current configuration (after adding or tightening an
allow-list, before deploying), run `bin/console lle:hermes:check-templates`.

The `allowed_*` lists are added to the bundle defaults, which are always kept. Only allow functions that cannot reveal
more than the template data: a function reading the database, the configuration or the environment is readable by
anyone who can edit a template.

Code of your project that renders a template string itself (preview, custom templater…) must use this environment, not
the application one:

```php
public function __construct(protected MailTwigEnvironment $mailTwig) {}

$templater = new MailTemplater($mail, $this->mailTwig, $this->router);
```

`sandbox.enabled: false` keeps the dedicated environment (no globals, no file access) without the sandbox. It is meant
as a temporary escape hatch while fixing existing templates, not as a setting to keep.

## Retention of recipients in error

When sending fails for an email address, an `EmailError` row is incremented. Past a threshold (default `3`), templates that do not allow `sendToErrors` will skip that recipient. You can change the threshold:

```yaml
# config/packages/lle_hermes.yaml
lle_hermes:
    recipient_error_retry: 5
```

## Multi-tenant

If your project is multi-tenant, declare the tenant entity class so Hermes can scope its entities. It must implement the project's tenant contract.

```yaml
# config/packages/lle_hermes.yaml
lle_hermes:
    tenant_class: App\Entity\Tenant
```

See [multitenant.md](multitenant.md) for the full setup.

## Attachment lifetime

Mail attachments are kept for `365` days by default and then purged by the `lle:hermes:delete-attachments` command. Tune this for your retention policy:

```yaml
# config/packages/lle_hermes.yaml
lle_hermes:
    attachment_nb_days_before_deletion: 90
```

## Full reference

All keys live under the `lle_hermes` root in `config/packages/lle_hermes.yaml`:

| Key | Type | Required | Default | Purpose |
| --- | --- | --- | --- | --- |
| `root_dir` | string | yes | — | Project root directory (typically `%kernel.project_dir%`). |
| `app_secret` | string (16 characters at least) | yes | — | Secret used to sign unsubscribe, consent and tracking links. Do not reuse the one of the application: give Hermes its own. |
| `app_domain` | string | yes | — | Public domain used to build links. No protocol. |
| `bounce_host` | string | yes | — | POP/IMAP host that collects bounces. |
| `bounce_port` | int (1-65535) | yes | — | Port for the bounce mailbox. |
| `bounce_user` | string | yes | — | Username for the bounce mailbox. |
| `bounce_password` | string | yes | — | Password for the bounce mailbox. |
| `bounce_encryption` | `ssl`\|`tls`\|`none` | no | `ssl` | Connection to the bounce mailbox: `ssl` (implicit TLS, usually port 995), `tls` (STARTTLS) or `none`. |
| `bounce_validate_cert` | bool | no | `true` | Verify the certificate of the bounce mailbox. Only turn it off for a server you control. |
| `bounce_rejected` | string | no | `delete` | What becomes of a message that looks like a bounce but names nobody that Hermes sent to (forged, or sent before `bounce_verp`): `delete` or `keep` it in the mailbox. |
| `bounce_verp` | bool | no | `false` | Sign the return path of the mails (`bounce+r<id>.<signature>@domain`) and only accept the bounces that carry it. Needs a mailbox that accepts `+tag` addresses. See [bounce.md](bounce.md). |
| `attachment_path` | string | no | `/data/hermes/attachments/` | Filesystem path where attachments are stored. |
| `upload_path` | string | no | `/upload/images/` | Path where images decoded from base64 are written. |
| `max_base64_images` | int | no | `20` | Most base64 images hosted for one mail (each one at most 5 MB, png, jpeg or gif). The others stay in the HTML, where some mail clients do not show them. `0` hosts none. |
| `menu_icons` | bool | no | `true` | Show icons in the Crudit menu entries. |
| `menu_icon_style` | `image`\|`fontawesome` | no | `image` | Icon shown when `menu_icons` is on: the Hermes logo on every entry (default, unchanged), or the Hermes logo (PNG) on the main entry and one Font Awesome icon per sub-entry. |
| `menu_separator` | bool | no | `false` | Add a separator above the Hermes entry in the Crudit menu, displayed only when the menu is (same role). |
| `recipient_error_retry` | int | no | `3` | Max `EmailError.nbError` value before a recipient is skipped by templates with `sendToErrors=false`. |
| `tenant_class` | string\|null | no | `null` | FQCN of the tenant entity when multi-tenant is enabled. |
| `tenant_autocomplete_route` | string\|null | no | `null` | Route of the autocomplete of the tenants, used by a user without tenant to choose the tenant of a new personalized template. `null`: the route Crudit guesses from `tenant_class` (`app_crudit_<entity>_autocomplete`). |
| `attachment_nb_days_before_deletion` | int (1 at least) | no | `365` | Retention of mail attachments before cleanup. |
| `tracking.legacy_links_until` | string (`Y-m-d`)\|null | no | `null` | Last day the tracking URLs of mails sent before they were signed (no `s` parameter) are accepted. `null`: always. Set it once those mails are no longer opened: an unsigned URL lets anyone read the other links of the mail. |
| `tokens.legacy_md5_until` | string (`Y-m-d`)\|null | no | `null` | Last day the unsubscription and consent links of mails sent before the HMAC tokens (`md5(email . app_secret)`) are accepted. `null`: always. An unsubscription link must keep working: set it far enough. |
| `transports` | map name => DSN | no | `[]` | Mail transports a mail can name: `Mail::setDsn('@name')`. The DSN stays in the configuration (use an environment variable), never in the database. Any scheme. |
| `dsn_schemes` | string[] | no | `['smtp', 'smtps']` | Schemes accepted for a DSN stored on a mail (`Mail::setDsn()`). `sendmail` runs a command: do not add it. |
| `mail_twig.max_range` | int | no | `10000` | Most items `range()` and `..` may build in a mail template. |
| `translatable_mail` | bool | no | `true` | Enable Gedmo translatable fields on `Template`. See above. |
| `mail_twig.extensions` | string[] | no | `[]` | Service ids of project Twig extensions added to the mail environment. |
| `mail_twig.sandbox.enabled` | bool | no | `true` | Sandbox mail templates. See [Mail templates Twig environment](#mail-templates-twig-environment). |
| `mail_twig.sandbox.allowed_tags` | string[] | no | `[]` | Tags allowed on top of the defaults. |
| `mail_twig.sandbox.allowed_filters` | string[] | no | `[]` | Filters allowed on top of the defaults. |
| `mail_twig.sandbox.allowed_functions` | string[] | no | `[]` | Functions allowed on top of the defaults. |

## Retry on send failure

When sending fails with a transport error, the recipient is put in `retry` status and the mail's `sendAtDate` is pushed back instead of the recipient being immediately marked as `error`. Delays are progressive: 1 minute for the first retry, 1 hour for the second, then 1 day for every subsequent attempt (capped). The maximum number of retries (default `3`) can be configured:

```yaml
# config/packages/lle_hermes.yaml
lle_hermes:
    recipient_max_retry: 3
```

An address with an invalid format (`RfcComplianceException`) is not retried: the recipient is marked as `error` immediately.

A template error (construct refused by the sandbox, invalid Twig, rendering failing on the recipient data) is not
retried either: the recipient is marked as `error` with `Template error: <reason>` as error message, and the other
recipients of the mail are still sent.

Once the recipient has been retried this many times without success, it is set to the final `error` status.
