<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\AuthenticatedProviderCallbackEvidence;
use App\Application\Communication\NotificationDeliveryEvidenceType;
use App\Application\Communication\NotificationDeliveryLedger;
use App\Application\Communication\NotificationProviderEmailCallbackWorker;
use App\Application\Communication\ProviderAdapterCapability;
use App\Application\Communication\ProviderAdapterDefinition;
use App\Application\Communication\ProviderAdapterRegistry;
use App\Application\Communication\ProviderChannel;
use App\Application\Communication\ProviderEmailCallbackAdapter;
use App\Application\Communication\ProviderEmailCallbackRequest;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ProviderAdapterRegistryTest extends TestCase
{
    public function test_only_development_registered_adapter_capabilities_can_be_resolved(): void
    {
        $registry = new ProviderAdapterRegistry;
        $definition = new ProviderAdapterDefinition('adapter.fixture', 1,
            ['email' => [ProviderAdapterCapability::Dispatch]]);
        $registry->register($definition);

        self::assertSame($definition, $registry->get('adapter.fixture', 1));
        self::assertSame([
            'identity' => 'adapter.fixture',
            'version' => 1,
            'channel_capabilities' => ['email' => ['dispatch']],
            'external_registration_not_applicable_for' => [],
        ], $definition->snapshot());

        $this->expectException(InvalidArgumentException::class);
        $registry->get('adapter.fixture', 2);
    }

    public function test_non_positive_adapter_versions_are_rejected_before_lookup(): void
    {
        $registry = new ProviderAdapterRegistry;

        $this->expectException(InvalidArgumentException::class);
        $registry->get('adapter.fixture', 0);
    }

    public function test_duplicate_adapter_versions_cannot_change_registered_semantics(): void
    {
        $registry = new ProviderAdapterRegistry;
        $registry->register(new ProviderAdapterDefinition('adapter.fixture', 1,
            ['email' => [ProviderAdapterCapability::Dispatch]]));

        $this->expectException(InvalidArgumentException::class);
        $registry->register(new ProviderAdapterDefinition('adapter.fixture', 1,
            ['sms' => [ProviderAdapterCapability::Dispatch]]));
    }

    public function test_capabilities_cannot_be_inferred_across_channels_or_versions(): void
    {
        $registry = new ProviderAdapterRegistry;
        $registry->register(new ProviderAdapterDefinition('adapter.fixture', 1, [
            'email' => [ProviderAdapterCapability::Dispatch, ProviderAdapterCapability::DeliveryEvidence],
            'sms' => [ProviderAdapterCapability::Dispatch],
        ]));
        $registry->register(new ProviderAdapterDefinition('adapter.fixture', 2, [
            'sms' => [ProviderAdapterCapability::StatusInquiry],
        ]));
        $first = $registry->get('adapter.fixture', 1);
        self::assertTrue($first->supports(ProviderChannel::Email, ProviderAdapterCapability::DeliveryEvidence));
        self::assertTrue($first->supports(ProviderChannel::Sms, ProviderAdapterCapability::Dispatch));
        self::assertFalse($first->supports(ProviderChannel::Sms, ProviderAdapterCapability::DeliveryEvidence));
        self::assertFalse($first->supports(ProviderChannel::WhatsApp, ProviderAdapterCapability::Dispatch));
        self::assertFalse($first->supports(ProviderChannel::Sms, ProviderAdapterCapability::StatusInquiry));
        self::assertTrue($registry->get('adapter.fixture', 2)->supports(ProviderChannel::Sms, ProviderAdapterCapability::StatusInquiry));
        self::assertFalse($registry->get('adapter.fixture', 2)->supports(ProviderChannel::Sms, ProviderAdapterCapability::Dispatch));
    }

    public function test_registry_rejects_unsupported_channel_capability_without_using_another_version(): void
    {
        $registry = new ProviderAdapterRegistry;
        $definition = new ProviderAdapterDefinition('adapter.fixture', 1, ['sms' => [ProviderAdapterCapability::Dispatch]]);
        $registry->register($definition);
        $registry->register(new ProviderAdapterDefinition('adapter.fixture', 2, ['sms' => [ProviderAdapterCapability::DeliveryEvidence]]));
        self::assertSame($definition, $registry->requireCapability('adapter.fixture', 1, ProviderChannel::Sms, ProviderAdapterCapability::Dispatch));

        $this->expectException(InvalidArgumentException::class);
        $registry->requireCapability('adapter.fixture', 1, ProviderChannel::Sms, ProviderAdapterCapability::DeliveryEvidence);
    }

    public function test_adapter_definition_rejects_invalid_channel_capability_contracts(): void
    {
        foreach ([
            [],
            ['unknown' => [ProviderAdapterCapability::Dispatch]],
            ['in_app' => [ProviderAdapterCapability::Dispatch]],
            [[ProviderAdapterCapability::Dispatch]],
            ['email' => []],
            ['email' => 'dispatch'],
            ['email' => ['dispatch']],
            ['email' => ['named' => ProviderAdapterCapability::Dispatch]],
            ['email' => [ProviderAdapterCapability::Dispatch, ProviderAdapterCapability::Dispatch]],
        ] as $capabilities) {
            try {
                new ProviderAdapterDefinition('adapter.fixture', 1, $capabilities);
                self::fail('Invalid channel capability registration was accepted.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_external_registration_non_applicability_is_exact_and_development_registered(): void
    {
        $definition = new ProviderAdapterDefinition('adapter.fixture', 1,
            ['email' => [ProviderAdapterCapability::Dispatch]],
            externalRegistrationNotApplicableFor: [
                ['channel' => 'email', 'purpose' => 'credential-proof'],
            ]);

        self::assertTrue($definition->externalRegistrationIsNotApplicable(ProviderChannel::Email, 'credential-proof'));
        self::assertFalse($definition->externalRegistrationIsNotApplicable(ProviderChannel::Email, 'security-alert'));
        self::assertSame([
            'identity' => 'adapter.fixture',
            'version' => 1,
            'channel_capabilities' => ['email' => ['dispatch']],
            'external_registration_not_applicable_for' => [
                ['channel' => 'email', 'purpose' => 'credential-proof'],
            ],
        ], $definition->snapshot());

        foreach ([
            [['channel' => 'sms', 'purpose' => 'credential-proof']],
            [['channel' => 'email', 'purpose' => '']],
            [['channel' => 'email', 'purpose' => 'credential-proof'], ['channel' => 'email', 'purpose' => 'credential-proof']],
            ['email' => ['purpose' => 'credential-proof']],
        ] as $applicability) {
            try {
                new ProviderAdapterDefinition('adapter.fixture', 1,
                    ['email' => [ProviderAdapterCapability::Dispatch]],
                    externalRegistrationNotApplicableFor: $applicability);
                self::fail('Invalid external registration applicability was accepted.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_email_callback_capability_requires_and_resolves_its_exact_authenticator(): void
    {
        $authenticator = new class implements ProviderEmailCallbackAdapter
        {
            public function identity(): string
            {
                return 'callback.fixture';
            }

            public function version(): int
            {
                return 2;
            }

            public function authenticateAndInterpret(ProviderEmailCallbackRequest $request): AuthenticatedProviderCallbackEvidence
            {
                return new AuthenticatedProviderCallbackEvidence(
                    $request->connectionReference, $request->connectionVersion,
                    'event.fixture', 'attempt.fixture', hash('sha256', $request->rawBody),
                    NotificationDeliveryEvidenceType::ConfirmedDelivered, 'provider-message.fixture',
                    CarbonImmutable::now(),
                );
            }
        };
        $registry = new ProviderAdapterRegistry;
        $definition = new ProviderAdapterDefinition(
            'callback.fixture', 2,
            ['email' => [ProviderAdapterCapability::AuthenticatedCallback]],
            emailCallbackAdapter: $authenticator,
        );
        $registry->register($definition);

        self::assertSame($authenticator, $registry->requireEmailCallbackAdapter('callback.fixture', 2));
        self::assertTrue($definition->supports(ProviderChannel::Email, ProviderAdapterCapability::AuthenticatedCallback));
        $this->expectException(InvalidArgumentException::class);
        $registry->requireEmailCallbackAdapter('callback.fixture', 1);
    }

    public function test_email_callback_headers_reject_forbidden_control_bytes_but_allow_horizontal_tab(): void
    {
        $request = new ProviderEmailCallbackRequest('connection.fixture', 1, '{}', ['x-signature' => "sig\tvalue"]);
        self::assertSame("sig\tvalue", $request->headers['x-signature']);

        foreach (["bad\x01value", "bad\x0Bvalue", "bad\x7Fvalue"] as $headerValue) {
            try {
                new ProviderEmailCallbackRequest('connection.fixture', 1, '{}', ['x-signature' => $headerValue]);
                self::fail('A forbidden control byte was accepted in an Email callback header.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Provider Email callback request is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_callback_worker_rejects_adapter_output_not_bound_to_the_raw_payload(): void
    {
        $authenticator = new class implements ProviderEmailCallbackAdapter
        {
            public function identity(): string
            {
                return 'callback.fixture';
            }

            public function version(): int
            {
                return 1;
            }

            public function authenticateAndInterpret(ProviderEmailCallbackRequest $request): AuthenticatedProviderCallbackEvidence
            {
                return new AuthenticatedProviderCallbackEvidence(
                    $request->connectionReference, $request->connectionVersion,
                    'event.fixture', 'attempt.fixture', hash('sha256', 'different body'),
                    NotificationDeliveryEvidenceType::ConfirmedDelivered, 'provider-message.fixture',
                    CarbonImmutable::now(),
                );
            }
        };
        $registry = new ProviderAdapterRegistry;
        $registry->register(new ProviderAdapterDefinition(
            'callback.fixture', 1,
            ['email' => [ProviderAdapterCapability::AuthenticatedCallback]],
            emailCallbackAdapter: $authenticator,
        ));
        $worker = new NotificationProviderEmailCallbackWorker(
            $registry, new NotificationDeliveryLedger, CanonicalIdentifier::generate(),
        );
        $request = new ProviderEmailCallbackRequest('connection.fixture', 1, '{"status":"delivered"}', []);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Provider Email callback authentication binding is unavailable.');
        $worker->accept('callback.fixture', 1, $request, 'reject payload mismatch');
    }
}
