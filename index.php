<?php

/**
 * email-validation.org for Kirby: checks the email address of your own forms, on your server, before they are accepted.
 *
 * - the rule `evemail`, for `invalid()` beside Kirby's own rules: 'email' => ['required', 'email', 'evemail'];
 * - the function email_validation_org($email), for a controller that wants the answer itself.
 *
 * Settings: `email-validation-org.forms.*` in site/config/config.php (see classes/Settings.php).
 */

declare(strict_types=1);

use EmailValidationOrg\Kirby\Plugin;
use EmailValidationOrg\Kirby\Settings;
use Kirby\Cms\App as Kirby;

require_once __DIR__ . '/classes/autoload.php';

Kirby::plugin(
    name: Settings::PLUGIN,
    extends: [
        // the plugin's own cache: answers for an hour and the hourly counts, under keyed hashes
        'options' => ['cache' => true],
        'validators' => [Plugin::RULE => static fn (mixed $value): bool => Plugin::accepts($value)],
    ]
);

if (!function_exists('email_validation_org')) {
    /**
     * The whole answer for one address. The same address is checked once an hour at most.
     *
     * @return array{refused: bool, status: ?string, action: ?string, reason: ?string, checked_at: ?string, error: ?string}
     */
    function email_validation_org(#[\SensitiveParameter] string $email): array
    {
        return Plugin::check($email)->toArray();
    }
}
