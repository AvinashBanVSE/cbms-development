<?php

declare(strict_types=1);

namespace App\Application\Storage;

/**
 * Provider-neutral object-storage boundary. A put result must retain the
 * request operation identity, and implementations must reconcile uncertain
 * outcomes against the exact request before reporting a completed mutation.
 */
interface ObjectStorageAdapter
{
    public function definition(): ObjectStorageAdapterDefinition;

    public function put(ObjectStoragePutRequest $request, ObjectStoragePutContent $content): ObjectStorageOperationResult;

    public function inspect(ObjectStorageReference $reference): ObjectStorageOperationResult;

    public function reconcile(ObjectStorageReference $reference): ObjectStorageOperationResult;

    public function remove(ObjectStorageReference $reference): ObjectStorageOperationResult;
}
