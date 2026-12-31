<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Revalidates the persisted provider route and its current qualified dependencies before dispatch. */
interface NotificationProviderRouteDispatchAdmission
{
    /**
     * @param array{
     *     channel:string,purpose:string,route_reference:string,route_version:int,route_context_kind:string,
     *     route_context_id:string,connection_reference:string,connection_version:int,credential_reference:string,
     *     credential_generation:int,sender_identity_reference:string,adapter_identity:string,adapter_version:int
     * } $snapshot
     * @param ProviderEmailSubmission|null $submission Exact outbound sender projection at dispatch.
     */
    public function assertCurrent(array $snapshot, ?ProviderEmailSubmission $submission = null): void;
}
