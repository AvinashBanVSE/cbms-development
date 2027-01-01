<?php

declare(strict_types=1);

namespace App\Application\Security;

use App\Application\Execution\CanonicalIngress;
use App\Application\Execution\RequestAttributeTrustedIngressProvider;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The qualified request adapter supplies the exact Web ingress or Mobile
 * instance identifier. A mobile identifier only selects an exact active
 * persisted activation; it never authenticates or grants authority.
 */
final class RequestAttributeSessionBindingProvider implements SessionBindingProvider
{
    public const ATTRIBUTE = 'cbms.session_binding';

    public const MOBILE_INSTANCE_ATTRIBUTE = 'cbms.mobile_instance_key';

    public function __construct(private readonly Request $request) {}

    public function current(CanonicalIdentifier $account, string $kind, string $business): ?SessionBinding
    {
        $mobileInstance = $this->request->attributes->get(self::MOBILE_INSTANCE_ATTRIBUTE);
        if (is_string($mobileInstance) && $mobileInstance !== '' && strlen($mobileInstance) <= 150) {
            try {
                $context = SecurityAccounts::binding($account->value);
            } catch (\InvalidArgumentException) {
                return null;
            }
            if ($context['kind'] !== $kind || $context['business'] !== $business) {
                return null;
            }
            $activation = DB::table('user_mobile_activations')->where('user_id', $account->value)
                ->where('instance_key', $mobileInstance)->where('state', 'Active')->first(['generation']);
            $generation = DB::table('credential_identities')->where('user_id', $account->value)
                ->value('user_activation_generation');
            if ($activation === null || ! is_numeric($activation->generation) || ! is_numeric($generation) ||
                (int) $activation->generation !== (int) $generation) {
                return null;
            }

            return new SessionBinding('mobile', $mobileInstance, (int) $activation->generation, null, (int) $generation);
        }

        $binding = $this->request->attributes->get(self::ATTRIBUTE);
        $ingress = $this->request->attributes->get(RequestAttributeTrustedIngressProvider::ATTRIBUTE);
        if ($kind !== 'main') {
            return null;
        }
        if (! $binding instanceof SessionBinding || ! $ingress instanceof CanonicalIngress
            || $binding->client !== 'web' || $binding->ingress === null
            || $binding->ingress->host !== $ingress->host
            || $binding->ingress->kind !== $ingress->kind
            || $binding->ingress->generation !== $ingress->generation
            || $ingress->kind !== 'platform') {
            return null;
        }

        return $binding;
    }
}
