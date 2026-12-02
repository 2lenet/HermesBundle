# Upgrade

## Unreleased

### Crudit 1.21.4 or later required

The bundle now requires `2lenet/crudit-bundle` 1.21.4 or later (the menu uses `LinkElement::setTranslationDomain()`).

### Mail status `partially_sent` renamed to `sent_with_errors`

The status of a mail sent with at least one recipient in error is now `sent_with_errors`
(displayed "Sent with errors"). The constant `Mail::STATUS_PARTIALLY_SENT` is replaced by
`Mail::STATUS_SENT_WITH_ERRORS`, and the translation key `status.partially_sent` by `status.sent_with_errors`.

Update the mails already stored with the old status:

```sql
UPDATE lle_hermes_mail SET status = 'sent_with_errors' WHERE status = 'partially_sent';
```

Replace `Mail::STATUS_PARTIALLY_SENT` and `'partially_sent'` in your own code, if you use them.
