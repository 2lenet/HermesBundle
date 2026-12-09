# Changelog

## 1.15.0 (unreleased)

Security release: mail templates can no longer reach the application through Twig. See [UPGRADE-1.15.md](UPGRADE-1.15.md).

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
- Require `2lenet/crudit-bundle` 1.21.4 or later.
