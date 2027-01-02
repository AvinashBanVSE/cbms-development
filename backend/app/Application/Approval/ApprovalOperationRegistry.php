<?php

declare(strict_types=1);

namespace App\Application\Approval;

use App\Application\Execution\OperationRegistry;
use InvalidArgumentException;

/** Development-owned integration inventory; registration does not create Permission or approval requirements. */
final class ApprovalOperationRegistry
{
    public function __construct(private readonly ?OperationRegistry $authoritative = null) {}

    /** @var array<string,ApprovalOperationContract> */
    private array $operations = [];

    /** @var array<string,ReviewerAuthorityBinding> Exact reviewer bindings captured at registration. */
    private array $reviewerBindings = [];

    /** @var array<string,array<string,ApprovalConditionParameter>> Frozen development registration metadata. */
    private array $conditionParameters = [];

    public function register(ApprovalOperationContract $operation): void
    {
        if (isset($this->operations[$operation->identity()]) || $operation->identity() === '' || $operation->permissionReference() === '') {
            throw new InvalidArgumentException('Duplicate or incomplete approval operation.');
        }
        if ($operation->version() < 1) {
            throw new InvalidArgumentException('Invalid approval operation version.');
        }
        $parameters = $this->validatedConditionParameters($operation->conditionParameters());
        $this->operations[$operation->identity()] = $operation;
        $this->reviewerBindings[$operation->identity()] = $operation->reviewerBinding();
        $this->conditionParameters[$operation->identity()] = $parameters;
    }

    /** @return array<string,ApprovalConditionParameter> */
    private function validatedConditionParameters(mixed $parameters): array
    {
        if (! is_array($parameters)) {
            throw new InvalidArgumentException('Invalid registered approval condition parameter.');
        }
        foreach ($parameters as $key => $definition) {
            if (! is_string($key) || trim($key) === '' || ! $definition instanceof ApprovalConditionParameter) {
                throw new InvalidArgumentException('Invalid registered approval condition parameter.');
            }
        }

        return $parameters;
    }

    public function hasAuthoritativeBinding(): bool
    {
        return $this->authoritative !== null;
    }

    /** @return array<string,ApprovalConditionParameter> */
    public function conditionParameters(string $identity): array
    {
        return $this->conditionParameters[$identity] ?? [];
    }

    public function get(string $identity): ApprovalOperationContract
    {
        return $this->operations[$identity] ?? throw new InvalidArgumentException('Unregistered approval operation.');
    }

    /** Require the supplied runtime binding to match the development-registered contract. */
    public function assertRegistered(ApprovalOperationContract $operation, ?ApprovalResolutionContext $context = null): void
    {
        $registered = $this->get($operation->identity());
        if ($registered::class !== $operation::class
            || $registered->version() !== $operation->version()
            || $registered->permissionReference() !== $operation->permissionReference()
            || $this->reviewerBindings[$operation->identity()] !== $operation->reviewerBinding()
            || $this->conditionParameters($operation->identity()) != $operation->conditionParameters()) {
            throw new InvalidArgumentException('Approval operation registration is unavailable.');
        }
        if ($this->authoritative === null) {
            return;
        }
        if ($context === null) {
            throw new InvalidArgumentException('Authoritative operation registration is unavailable.');
        }
        $catalogue = $this->authoritative->get($operation->identity(), $context->accountContext);
        if ($catalogue->key !== $operation->identity()) {
            throw new InvalidArgumentException('Authoritative operation registration is unavailable.');
        }
    }
}
