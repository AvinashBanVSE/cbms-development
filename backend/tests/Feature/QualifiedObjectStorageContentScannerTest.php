<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Storage\ObjectStorageContentInspection;
use App\Application\Storage\ObjectStorageContentInspector;
use App\Application\Storage\ObjectStorageContentScanResult;
use App\Application\Storage\ObjectStorageContentScanState;
use App\Application\Storage\ObjectStorageFileName;
use App\Application\Storage\ObjectStorageInspectionOutcome;
use App\Application\Storage\ObjectStoragePutContent;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageScannerQualification;
use App\Application\Storage\ObjectStorageScannerQualificationReader;
use App\Application\Storage\QualifiedObjectStorageContentScanner;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class QualifiedObjectStorageContentScannerTest extends TestCase
{
    public function test_qualified_inspection_returns_request_bound_evidence_and_scanner_identity(): void
    {
        $content = ObjectStoragePutContent::fromBytes('payload');
        $scanner = new QualifiedObjectStorageContentScanner(
            new class implements ObjectStorageScannerQualificationReader {
                public function current(): ?ObjectStorageScannerQualification
                {
                    return new ObjectStorageScannerQualification('scanner:reviewed', 'version-3');
                }
            },
            new class($content) implements ObjectStorageContentInspector {
                public function __construct(private readonly ObjectStoragePutContent $content) {}

                public function inspect(ObjectStorageReference $reference, ObjectStorageFileName $requestedFileName, string $declaredMediaType, ObjectStoragePutContent $content): ObjectStorageContentInspection
                {
                    return new ObjectStorageContentInspection(
                        ObjectStorageInspectionOutcome::Clear, 'scan:evidence-1', 'clean',
                        $requestedFileName->value, 'text/plain', $this->content->contentLength, $this->content->sha256,
                    );
                }
            },
        );
        $reference = ObjectStorageReference::fromStrings('support.ticket', 'attachment:01JTEST');
        $fileName = ObjectStorageFileName::fromString('trace.txt');

        $result = $scanner->scan($reference, $fileName, 'text/plain', $content->contentLength, $content->sha256, $content);

        self::assertSame(ObjectStorageContentScanState::Passed, $result->state);
        self::assertSame('scanner:reviewed', $result->scannerReference);
        self::assertSame('version-3', $result->scannerVersion);
        self::assertSame('trace.txt', $result->actualFileName);
        self::assertTrue($result->matchesRequest($reference, $fileName, 'text/plain', $content->contentLength, $content->sha256));
    }

    public function test_missing_current_qualification_fails_closed_without_inspecting_content(): void
    {
        $scanner = new QualifiedObjectStorageContentScanner(
            new class implements ObjectStorageScannerQualificationReader {
                public function current(): ?ObjectStorageScannerQualification { return null; }
            },
            new class implements ObjectStorageContentInspector {
                public function inspect(ObjectStorageReference $reference, ObjectStorageFileName $requestedFileName, string $declaredMediaType, ObjectStoragePutContent $content): ObjectStorageContentInspection
                {
                    throw new \RuntimeException('Unqualified scanner must not inspect or accept content.');
                }
            },
        );
        $content = ObjectStoragePutContent::fromBytes('payload');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Object storage content validation unavailable.');
        $scanner->scan(
            ObjectStorageReference::fromStrings('support.ticket', 'attachment:01JTEST'),
            ObjectStorageFileName::fromString('trace.txt'), 'text/plain',
            $content->contentLength, $content->sha256, $content,
        );
    }

    public function test_qualification_revoked_during_inspection_rejects_scan_evidence(): void
    {
        $content = ObjectStoragePutContent::fromBytes('payload');
        $state = (object) ['revoked' => false];
        $qualifications = new class($state) implements ObjectStorageScannerQualificationReader
        {
            public function __construct(private readonly \stdClass $state) {}

            public function current(): ?ObjectStorageScannerQualification
            {
                return $this->state->revoked
                    ? null
                    : new ObjectStorageScannerQualification('scanner:reviewed', 'version-3');
            }
        };
        $scanner = new QualifiedObjectStorageContentScanner(
            $qualifications,
            new class($state, $content) implements ObjectStorageContentInspector {
                public function __construct(
                    private readonly \stdClass $qualifications,
                    private readonly ObjectStoragePutContent $content,
                ) {}

                public function inspect(ObjectStorageReference $reference, ObjectStorageFileName $requestedFileName,
                    string $declaredMediaType, ObjectStoragePutContent $content): ObjectStorageContentInspection
                {
                    $this->qualifications->revoked = true;

                    return new ObjectStorageContentInspection(
                        ObjectStorageInspectionOutcome::Clear, 'scan:evidence-revoked', 'clean',
                        $requestedFileName->value, $declaredMediaType,
                        $this->content->contentLength, $this->content->sha256,
                    );
                }
            },
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Object storage scanner qualification changed during inspection.');
        $scanner->scan(
            ObjectStorageReference::fromStrings('support.ticket', 'attachment:01JTEST'),
            ObjectStorageFileName::fromString('trace.txt'), 'text/plain',
            $content->contentLength, $content->sha256, $content,
        );
    }

    public function test_inspector_evidence_for_different_bytes_is_rejected(): void
    {
        $content = ObjectStoragePutContent::fromBytes('payload');
        $scanner = new QualifiedObjectStorageContentScanner(
            new class implements ObjectStorageScannerQualificationReader {
                public function current(): ?ObjectStorageScannerQualification { return new ObjectStorageScannerQualification('scanner:reviewed', 'version-3'); }
            },
            new class implements ObjectStorageContentInspector {
                public function inspect(ObjectStorageReference $reference, ObjectStorageFileName $requestedFileName, string $declaredMediaType, ObjectStoragePutContent $content): ObjectStorageContentInspection
                {
                    return new ObjectStorageContentInspection(
                        ObjectStorageInspectionOutcome::Clear, 'scan:evidence-2', 'clean',
                        'trace.txt', 'text/plain', $content->contentLength, str_repeat('0', 64),
                    );
                }
            },
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Object storage inspection does not match the supplied content.');
        $scanner->scan(
            ObjectStorageReference::fromStrings('support.ticket', 'attachment:01JTEST'),
            ObjectStorageFileName::fromString('trace.txt'), 'text/plain',
            $content->contentLength, $content->sha256, $content,
        );
    }

    public function test_malformed_declared_media_type_is_rejected_before_qualification_or_inspection(): void
    {
        $scanner = new QualifiedObjectStorageContentScanner(
            new class implements ObjectStorageScannerQualificationReader {
                public function current(): ?ObjectStorageScannerQualification
                {
                    throw new \RuntimeException('Malformed metadata must be rejected first.');
                }
            },
            new class implements ObjectStorageContentInspector {
                public function inspect(ObjectStorageReference $reference, ObjectStorageFileName $requestedFileName, string $declaredMediaType, ObjectStoragePutContent $content): ObjectStorageContentInspection
                {
                    throw new \RuntimeException('Malformed metadata must not reach inspection.');
                }
            },
        );
        $content = ObjectStoragePutContent::fromBytes('payload');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Object storage media type unavailable.');
        $scanner->scan(
            ObjectStorageReference::fromStrings('support.ticket', 'attachment:01JTEST'),
            ObjectStorageFileName::fromString('trace.txt'), "text/plain\n",
            $content->contentLength, $content->sha256, $content,
        );
    }

    public function test_inspector_media_type_with_non_line_control_characters_is_rejected(): void
    {
        $content = ObjectStoragePutContent::fromBytes('payload');
        $scanner = new QualifiedObjectStorageContentScanner(
            new class implements ObjectStorageScannerQualificationReader {
                public function current(): ?ObjectStorageScannerQualification
                {
                    return new ObjectStorageScannerQualification('scanner:reviewed', 'version-3');
                }
            },
            new class($content) implements ObjectStorageContentInspector {
                public function __construct(private readonly ObjectStoragePutContent $content) {}

                public function inspect(ObjectStorageReference $reference, ObjectStorageFileName $requestedFileName,
                    string $declaredMediaType, ObjectStoragePutContent $content): ObjectStorageContentInspection
                {
                    return new ObjectStorageContentInspection(
                        ObjectStorageInspectionOutcome::Clear, 'scan:evidence-control', 'clean',
                        $requestedFileName->value, "text/plain\t",
                        $this->content->contentLength, $this->content->sha256,
                    );
                }
            },
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Object storage content inspection is unavailable.');
        $scanner->scan(
            ObjectStorageReference::fromStrings('support.ticket', 'attachment:01JTEST'),
            ObjectStorageFileName::fromString('trace.txt'), 'text/plain',
            $content->contentLength, $content->sha256, $content,
        );
    }

    public function test_scan_result_rejects_control_characters_in_actual_media_type(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Object storage scan result unavailable.');
        new ObjectStorageContentScanResult(
            ObjectStorageContentScanState::Passed, 'scan:evidence-control-result', 'clean',
            scannerReference: 'scanner:synthetic', scannerVersion: 'v1',
            actualMediaType: "text/plain\x7f",
        );
    }

    public function test_content_inspection_rejects_control_bytes_in_evidence_reference(): void
    {
        foreach (["scan:bad\x01reference", "scan:bad\x7Freference"] as $evidenceReference) {
            try {
                new ObjectStorageContentInspection(
                    ObjectStorageInspectionOutcome::Clear, $evidenceReference, 'clean',
                    'trace.txt', 'text/plain', 7, hash('sha256', 'payload'),
                );
                self::fail('A control byte was accepted in scanner evidence reference.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Object storage content inspection is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_non_clear_inspection_outcomes_never_become_passed_scan_evidence(): void
    {
        $content = ObjectStoragePutContent::fromBytes('payload');
        $reference = ObjectStorageReference::fromStrings('support.ticket', 'attachment:01JTEST');
        $fileName = ObjectStorageFileName::fromString('trace.txt');
        foreach ([
            [ObjectStorageInspectionOutcome::Malicious, ObjectStorageContentScanState::Rejected],
            [ObjectStorageInspectionOutcome::Unavailable, ObjectStorageContentScanState::Unavailable],
        ] as [$outcome, $expected]) {
            $scanner = new QualifiedObjectStorageContentScanner(
                new class implements ObjectStorageScannerQualificationReader {
                    public function current(): ?ObjectStorageScannerQualification
                    {
                        return new ObjectStorageScannerQualification('scanner:reviewed', 'version-3');
                    }
                },
                new class($outcome, $content) implements ObjectStorageContentInspector {
                    public function __construct(
                        private readonly ObjectStorageInspectionOutcome $outcome,
                        private readonly ObjectStoragePutContent $content,
                    ) {}

                    public function inspect(ObjectStorageReference $reference, ObjectStorageFileName $requestedFileName, string $declaredMediaType, ObjectStoragePutContent $content): ObjectStorageContentInspection
                    {
                        return new ObjectStorageContentInspection(
                            $this->outcome, 'scan:evidence-outcome', 'inspection_result',
                            $requestedFileName->value, $declaredMediaType,
                            $this->content->contentLength, $this->content->sha256,
                        );
                    }
                },
            );

            $result = $scanner->scan(
                $reference, $fileName, 'text/plain', $content->contentLength, $content->sha256, $content,
            );
            self::assertSame($expected, $result->state);
            self::assertNotSame(ObjectStorageContentScanState::Passed, $result->state);
        }
    }
}
