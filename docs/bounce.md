# Errors management

This bundle includes an error management.

## Principle

If a mail can't be delivered into a mailbox for some reason, this mail is sent back to the bounce server in the `bounce_user` mailbox.
A command will recover mails in this mailbox, check that it's an error email, and save it in database.

When a mail is sent, if the template defines it, the mail will not be sent to the recipient if the email address has already 3 errors. This number of retries can be configured.

## Configuration

Add the configuration to the `config/packages/lle_hermes.yaml` file of your project:

```yaml
lle_hermes:
    bounce_host: '%env(LLE_HERMES_BOUNCE_HOST)%'
    bounce_port: '%env(LLE_HERMES_BOUNCE_PORT)%'
    bounce_user: '%env(LLE_HERMES_BOUNCE_USER)%'
    bounce_password: '%env(LLE_HERMES_BOUNCE_PASSWORD)%'
    recipient_error_retry: 3
```
The connection to the mailbox is encrypted (`bounce_encryption: ssl`, so the port is usually 995) and its certificate
is verified. For a server on `tls` (STARTTLS), set `bounce_encryption: tls`; `bounce_validate_cert: false` and
`bounce_encryption: none` exist for a server you control, not for the Internet.

## Forged bounces

The mailbox is a public address: anyone can write to it a message whose subject looks like a bounce and whose
`Original-Recipient` is the address of their choice, to have it blocked. With `bounce_verp: true`, Hermes signs the
return path of each mail (`bounce+r<recipient id>.<signature>@domain`, from `bounce_user` or the custom bounce address
of the template) and only a bounce that carries that address is saved, for the recipient the signature names. It needs
a mailbox that accepts `+tag` addresses, and a server that keeps the address in the bounce (`Delivered-To`,
`X-Original-To`, or quoted in the report). With this option, a bounce that is not signed is deleted without being processed (`bounce_rejected: delete`, the default; `keep` leaves
it in the mailbox): the bounces of the mails sent before `bounce_verp` was turned on are lost, so turn it on once they
are processed, or keep them during the transition. The whole mailbox is read, so forged messages do not hide the real
bounces.

Without it, the address claimed by the message is only checked (valid address, 255 characters at most), and the
content that is kept is cut to 10 000 characters.

To properly configure the .env variables, See : [Configuration](configuration.md "Environment variables").

You need to have **php-imap** on your project for Hermes to work.

## Ignore errors

If you want to send a mail to a recipient who has already exceeded the maximum number of errors, you can activate option "Send to email addresses in error" in the template options:
![Templates activate errors](./img/template-activate-errors.png)
