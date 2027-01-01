<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Hostname\NormalizedHostname;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Throwable;

final class NormalizedHostnameTest extends TestCase
{
    public function test_ascii_case_and_one_terminal_dot_have_one_canonical_identity(): void
    {
        $first = NormalizedHostname::fromInput("  Example.COM. \t");
        $second = NormalizedHostname::fromInput('example.com');

        self::assertSame('example.com', $first->ascii);
        self::assertTrue($first->equals($second));
    }

    public function test_unicode_hostname_is_converted_to_canonical_idna_ascii(): void
    {
        $hostname = NormalizedHostname::fromInput('BÜCHER.example');

        self::assertSame('xn--bcher-kva.example', $hostname->ascii);
    }

    public function test_url_components_addresses_wildcards_and_controls_are_rejected(): void
    {
        foreach ([
            'https://example.com',
            'user@example.com',
            'example.com:443',
            'example.com/path',
            'example.com?tenant=1',
            '*.example.com',
            '127.0.0.1',
            '[2001:db8::1]',
            "example.\ncom",
            "\0example.com",
            "example.com\0",
            "\nexample.com",
            "example.com\r",
        ] as $input) {
            try {
                NormalizedHostname::fromInput($input);
                self::fail('Invalid hostname input was accepted.');
            } catch (Throwable $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception);
            }
        }
    }

    public function test_malformed_labels_empty_labels_and_single_label_names_are_rejected(): void
    {
        foreach (['', '.example.com', 'example..com', '-bad.example', 'bad-.example', 'localhost', 'example.com..'] as $input) {
            try {
                NormalizedHostname::fromInput($input);
                self::fail('Malformed hostname input was accepted.');
            } catch (Throwable $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception);
            }
        }
    }

    public function test_dns_name_and_label_length_boundaries_are_enforced(): void
    {
        $maximumLength = implode('.', [str_repeat('a', 63), str_repeat('b', 63), str_repeat('c', 63), str_repeat('d', 61)]);
        self::assertSame(253, strlen($maximumLength));
        self::assertSame($maximumLength, NormalizedHostname::fromInput($maximumLength)->ascii);

        foreach ([
            implode('.', [str_repeat('a', 63), str_repeat('b', 63), str_repeat('c', 63), str_repeat('d', 62)]),
            str_repeat('a', 64).'.example',
        ] as $input) {
            try {
                NormalizedHostname::fromInput($input);
                self::fail('An overlong DNS name or label was accepted.');
            } catch (Throwable $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception);
            }
        }
    }
}
