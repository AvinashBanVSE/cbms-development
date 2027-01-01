<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\Configuration\MainPortalBusinessPresentationSettingsGateway;
use App\Application\Configuration\MainPortalConfigurationOverviewGateway;
use App\Application\Configuration\MainPortalConfigurationGatewayContract;
use App\Application\Configuration\SecurityPolicyChange;
use App\Application\Configuration\SecurityPolicyOperation;
use App\Application\Configuration\SessionPolicyChange;
use App\Application\Configuration\SessionPolicyOperation;
use App\Application\Execution\TrustedIngressProvider;
use App\Application\Security\SessionAdministrationProof;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Protected Main Portal configuration adapter; canonical writers retain all gates. */
final class MainPortalConfigurationController extends Controller
{
    public function __construct(
        private readonly MainPortalConfigurationGatewayContract $configuration,
        private readonly TrustedIngressProvider $ingress,
    ) {}

    public function session(Request $request, string $target): JsonResponse
    {
        $data = $request->validate($this->rules());
        $change = new SessionPolicyChange(
            SessionPolicyOperation::from($this->string($data, 'operation')),
            $this->sessionValues($data),
            $this->revisions($data),
        );
        $attempt = $this->configuration->writeSessionPolicy(
            CanonicalIdentifier::fromString($target),
            $this->ingress->resolve($request),
            CanonicalIdentifier::fromString($this->string($data, 'account')),
            CanonicalIdentifier::fromString($this->string($data, 'session')),
            $this->string($data, 'secret'), $change, $this->string($data, 'request_key'),
            new SessionAdministrationProof($this->string($data, 'password'), $this->nullableString($data, 'mfa_code')),
            $this->boolean($data, 'controlled_retry'),
        );

        return response()->json(['attempt' => $attempt, 'serving' => false]);
    }

    public function security(Request $request, string $target): JsonResponse
    {
        $data = $request->validate($this->rules());
        $change = new SecurityPolicyChange(
            SecurityPolicyOperation::from($this->string($data, 'operation')),
            $this->securityValues($data),
            $this->revisions($data),
        );
        $attempt = $this->configuration->writeSecurityPolicy(
            CanonicalIdentifier::fromString($target),
            $this->ingress->resolve($request),
            CanonicalIdentifier::fromString($this->string($data, 'account')),
            CanonicalIdentifier::fromString($this->string($data, 'session')),
            $this->string($data, 'secret'), $change, $this->string($data, 'request_key'),
            new SessionAdministrationProof($this->string($data, 'password'), $this->nullableString($data, 'mfa_code')),
            $this->boolean($data, 'controlled_retry'),
        );

        return response()->json(['attempt' => $attempt, 'serving' => false]);
    }

    /** Writes an explicitly scoped business presentation override through current Main Portal authority. */
    public function businessPresentation(
        Request $request,
        string $target,
        MainPortalBusinessPresentationSettingsGateway $businessPresentation,
    ): JsonResponse {
        $data = $request->validate([
            'account' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D'],
            'session' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D'],
            'secret' => ['required', 'string', 'max:4096'],
            'scope_kind' => ['required', 'string', 'in:provider,organization,distributor,shop'],
            'scope_id' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D'],
            'key' => ['required', 'string', 'max:100'],
            'value' => ['required', 'string', 'max:100'],
            'expected_revision' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'request_key' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
        ]);
        $revision = $businessPresentation->set(
            CanonicalIdentifier::fromString($target),
            $this->ingress->resolve($request),
            CanonicalIdentifier::fromString($this->string($data, 'account')),
            CanonicalIdentifier::fromString($this->string($data, 'session')),
            $this->string($data, 'secret'),
            $this->string($data, 'scope_kind'),
            CanonicalIdentifier::fromString($this->string($data, 'scope_id')),
            $this->string($data, 'key'),
            $data['value'],
            (int) $data['expected_revision'],
            CanonicalIdentifier::fromString($this->string($data, 'request_key')),
            $this->string($data, 'reason'),
        );

        return response()->json(['revision' => $revision, 'serving' => false]);
    }

    /** Read the current source-linked inventory for the authenticated protected Owner. */
    public function overview(
        Request $request,
        string $target,
        MainPortalConfigurationOverviewGateway $overview,
    ): JsonResponse {
        $data = $request->validate([
            'account' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D'],
            'session' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D'],
            'secret' => ['required', 'string', 'max:4096'],
        ]);

        return response()->json($overview->read(
            CanonicalIdentifier::fromString($target),
            $this->ingress->resolve($request),
            CanonicalIdentifier::fromString($this->string($data, 'account')),
            CanonicalIdentifier::fromString($this->string($data, 'session')),
            $this->string($data, 'secret'),
        ));
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'account' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D'],
            'session' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D'],
            'secret' => ['required', 'string', 'max:4096'],
            'password' => ['required', 'string', 'max:4096'],
            'mfa_code' => ['nullable', 'string', 'regex:/^[0-9]{6}$/D'],
            'operation' => ['required', 'string', 'max:80'],
            'values' => ['required', 'array', 'min:1', 'max:32'],
            'expected_revisions' => ['required', 'array'],
            'request_key' => ['required', 'string', 'max:255'],
            'controlled_retry' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<array-key,mixed>  $data
     * @return array<string, int|bool|null>
     */
    private function sessionValues(array $data): array
    {
        $values = $data['values'] ?? null;
        if (! is_array($values) || $values === []) {
            throw new InvalidArgumentException('The request is invalid.');
        }
        foreach ($values as $key => $value) {
            if (! is_string($key) || (! is_bool($value) && ! is_int($value) && $value !== null)) {
                throw new InvalidArgumentException('The request is invalid.');
            }
        }

        $result = [];
        foreach ($values as $key => $value) {
            $result[$key] = $value;
        }

        return $result;
    }

    /**
     * @param  array<array-key,mixed>  $data
     * @return array<string, bool|int|string|null>
     */
    private function securityValues(array $data): array
    {
        $values = $data['values'] ?? null;
        if (! is_array($values) || $values === []) {
            throw new InvalidArgumentException('The request is invalid.');
        }
        foreach ($values as $key => $value) {
            if (! is_string($key) || (! is_bool($value) && ! is_int($value) && ! is_string($value) && $value !== null)) {
                throw new InvalidArgumentException('The request is invalid.');
            }
        }

        $result = [];
        foreach ($values as $key => $value) {
            $result[$key] = $value;
        }

        return $result;
    }

    /**
     * @param  array<array-key,mixed>  $data
     * @return array<string, int>
     */
    private function revisions(array $data): array
    {
        $revisions = $data['expected_revisions'] ?? null;
        if (! is_array($revisions)) {
            throw new InvalidArgumentException('The request is invalid.');
        }
        foreach ($revisions as $key => $revision) {
            if (! is_string($key) || ! is_int($revision) || $revision < 0) {
                throw new InvalidArgumentException('The request is invalid.');
            }
        }

        $result = [];
        foreach ($revisions as $key => $revision) {
            $result[$key] = $revision;
        }

        return $result;
    }

    /** @param array<mixed> $data */
    private function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value)) {
            throw new InvalidArgumentException('The request is invalid.');
        }

        return $value;
    }

    /** @param array<mixed> $data */
    private function nullableString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException('The request is invalid.');
        }

        return $value;
    }

    /** @param array<mixed> $data */
    private function boolean(array $data, string $key): bool
    {
        return ($data[$key] ?? false) === true;
    }
}
