<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\Configuration\BusinessAccountPresentationSettingsGateway;
use App\Application\Execution\TrustedIngressProvider;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Validates business presentation requests before the binding and authorization gateway. */
final class BusinessPresentationSettingsController extends Controller
{
    public function __construct(private readonly TrustedIngressProvider $ingress) {}

    public function update(Request $request, string $scopeKind, string $scopeId,
        BusinessAccountPresentationSettingsGateway $settings): JsonResponse
    {
        if (! in_array($scopeKind, ['provider', 'organization', 'distributor', 'shop'], true)) {
            throw new InvalidArgumentException('Business presentation setting scope is unavailable.');
        }
        $data = $request->validate([
            'account' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D'],
            'session' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D'],
            'secret' => ['required', 'string', 'max:4096'],
            'key' => ['required', 'string', 'max:100'],
            'value' => ['present'],
            'expected_revision' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'request_key' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
        ]);
        $revision = $settings->set(
            $this->ingress->resolve($request),
            CanonicalIdentifier::fromString($this->string($data, 'account')),
            CanonicalIdentifier::fromString($this->string($data, 'session')),
            $this->string($data, 'secret'),
            $scopeKind,
            CanonicalIdentifier::fromString($scopeId),
            $this->string($data, 'key'),
            $data['value'],
            (int) $data['expected_revision'],
            CanonicalIdentifier::fromString($this->string($data, 'request_key')),
            $this->string($data, 'reason'),
        );

        return response()->json(['revision' => $revision, 'serving' => false]);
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
}
