<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Stored preference values; these are configuration values, not lifecycle states. */
enum NotificationPreferenceValue: string
{
    case Inherit = 'inherit';
    case Allow = 'allow';
    case Disable = 'disable';
}
