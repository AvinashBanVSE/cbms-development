<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\Configuration\ReferenceData\MainPortalReferenceDataAdministrationGatewayContract;
use App\Application\Configuration\ReferenceData\ReferenceDataImportBatch;
use App\Application\Execution\TrustedIngressProvider;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Validates and delegates protected reference-data lifecycle operations. */
final class MainPortalReferenceDataController extends Controller
{
    public function __construct(private readonly TrustedIngressProvider $ingress) {}

    public function stage(Request $request, string $target,
        MainPortalReferenceDataAdministrationGatewayContract $referenceData): JsonResponse
    {
        $data = $request->validate($this->commonRules() + [
            'dataset' => ['required', 'string', 'regex:/^[a-z][a-z0-9_.-]{0,99}$/D'],
            'version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'source_reference' => ['required', 'string', 'min:1', 'max:250'],
            'contents' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && strlen($value) > ReferenceDataImportBatch::MAX_SOURCE_BYTES) {
                    $fail('The reference-data source exceeds the permitted byte limit.');
                }
            }],
        ]);
        $batch = $referenceData->stageCsv(
            CanonicalIdentifier::fromString($target),
            $this->ingress->resolve($request),
            CanonicalIdentifier::fromString($data['account']),
            CanonicalIdentifier::fromString($data['session']),
            $data['secret'], $data['dataset'], (int) $data['version'], $data['source_reference'],
            $data['contents'], $data['reason'],
        );

        return response()->json(['batch_reference' => $batch, 'serving' => false]);
    }

    public function activate(Request $request, string $target,
        MainPortalReferenceDataAdministrationGatewayContract $referenceData): JsonResponse
    {
        $data = $request->validate($this->commonRules() + [
            'batch_reference' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D'],
            'request_key' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D'],
        ]);
        $snapshot = $referenceData->activate(
            CanonicalIdentifier::fromString($target),
            $this->ingress->resolve($request),
            CanonicalIdentifier::fromString($data['account']),
            CanonicalIdentifier::fromString($data['session']),
            $data['secret'],
            CanonicalIdentifier::fromString($data['batch_reference']),
            CanonicalIdentifier::fromString($data['request_key']),
            $data['reason'],
        );

        return response()->json([
            'activation_reference' => $snapshot->activationReference,
            'dataset' => $snapshot->batch->dataset,
            'version' => $snapshot->batch->version,
            'serving' => false,
        ]);
    }

    /** @return array<string, list<string>> */
    private function commonRules(): array
    {
        return [
            'account' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D'],
            'session' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D'],
            'secret' => ['required', 'string', 'max:4096'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
        ];
    }
}
