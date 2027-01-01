<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Execution\CanonicalIngress;
use App\Application\Installation\InstallationInput;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class InstallationInputTest extends TestCase
{
    public function test_bounded_installation_identity_fields_reject_control_bytes_and_malformed_utf8(): void
    {
        foreach ([
            ['operatorAuthorization', "operator\nreference"],
            ['operatorAuthorization', "operator\xFFreference"],
            ['legalName', "Legal\x00Name"],
            ['legalForm', "Private\tLimited"],
            ['professionalName', "Trading\rName"],
            ['professionalName', "Trading\xFFName"],
            ['professionalAssociationReference', "association\x7Freference"],
        ] as [$field, $value]) {
            try {
                $this->input([$field => $value]);
                self::fail('Unsafe bytes in a bounded installation identity field were accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Incomplete installation input.', $exception->getMessage());
            }
        }
    }

    public function test_bounded_installation_identity_fields_accept_valid_unicode(): void
    {
        $input = $this->input([
            'legalName' => 'Société Exemple',
            'professionalName' => 'Édition CBMS',
        ]);

        self::assertSame('Société Exemple', $input->legalName);
        self::assertSame('Édition CBMS', $input->professionalName);
    }

    public function test_owner_references_must_be_a_nonempty_list_of_canonical_identifiers(): void
    {
        foreach ([
            ['not-an-identifier'],
            ['owner' => CanonicalIdentifier::generate()],
            [],
        ] as $owners) {
            try {
                $this->input([], $owners);
                self::fail('Malformed owner references were accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Incomplete installation input.', $exception->getMessage());
            }
        }
    }

    /** @param array<string,string> $overrides */
    private function input(array $overrides = [], ?array $owners = null): InstallationInput
    {
        $values = array_replace([
            'operatorAuthorization' => 'qualified-console-authorization',
            'legalName' => 'Example Legal Entity',
            'legalForm' => 'Private Limited',
            'professionalName' => 'Example Trading',
            'professionalAssociationReference' => 'association-reference-1',
        ], $overrides);

        return new InstallationInput(
            CanonicalIdentifier::generate(),
            CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 1),
            $values['operatorAuthorization'],
            $values['legalName'],
            $values['legalForm'],
            $values['professionalName'],
            $values['professionalAssociationReference'],
            $owners ?? [CanonicalIdentifier::generate()],
            CanonicalIdentifier::generate(),
            'owner@example.test',
            'both_required',
        );
    }
}
