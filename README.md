# Email Validation for Kirby

A Kirby plugin for the forms you validate in your own controllers. It asks
[email-validation.org](https://email-validation.org/) on your server whether an address can receive mail, before your form
mails or saves anything. It adds:

- the validation rule `evemail`, for `invalid()`;
- the function `email_validation_org($email)`, which gives your controller the whole answer.

The plugin is free (MIT). Checks are a paid service: each definite result uses one credit of your account.

## What you need

- Kirby 5 on PHP 8.2 or newer, or Kirby 6 on PHP 8.3 or newer, with PHP's `curl` extension. Tested in Kirby 5.6.4 and 6.0.4.
- An [API key](https://email-validation.org/app/api-keys/) with **Validate addresses** and a daily credit cap.

## Install

In your site's folder:

```bash
git clone --depth 1 --branch 1.0.0 https://github.com/email-validation-dev/email-validation-kirby.git site/plugins/email-validation-org
rm -rf site/plugins/email-validation-org/.git
```

Or download the source code of the release and unpack it as `site/plugins/email-validation-org/`.

## Set it up

1. Set `EMAIL_VALIDATION_ORG_API_KEY` in the environment of your web server or PHP-FPM.
2. Add this line to the array in `site/config/config.php`. It also refuses known spam traps and complainers:

   ```php
   'email-validation-org.forms.stop_on_remove' => true,
   ```

3. In your form's controller, add `evemail` as the last rule of the email field:

   ```php
   $rules = [
       'email' => ['required', 'email', 'evemail'],
   ];
   ```

Send the form with `no_mailbox@sandbox.email-validation.org`: it comes back with your own message, at no cost.

All settings, the limits and how to take it out again: https://email-validation.org/docs/guides/kirby/

## Good to know

- **Sent to us:** the address, and nothing else.
- **No answer, no harm:** without credits, or without an answer in 7 seconds, the form goes through, unless you set `fail_closed`.
- **Kept for an hour** in Kirby's cache, under a hash and never as an address. A new API key starts these answers and the
  hourly counts anew.
- The Panel's fields are not checked.

Questions: support@email-validation.org
