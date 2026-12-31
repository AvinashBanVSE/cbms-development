<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Explicit non-numeric outcomes for 11.06. No sentinel integer represents infinity. */
enum CommercialEntitlementLimit
{
    case Missing;
    case NotApplicable;
    case Restricted;
    case Unlimited;
}
