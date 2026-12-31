<?php

declare(strict_types=1);

namespace App\Application\Storage;

/** Reconciles one uncertain write against its exact immutable request. */
interface ObjectStoragePutReconciler
{
    public function reconcilePut(ObjectStoragePutRequest $request): ObjectStorageOperationResult;
}
