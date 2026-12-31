<?php

declare(strict_types=1);

namespace App\Application\Support;

/** Implements the normative SUP.R018 default matrix; severity is independently assessed. */
final readonly class SupportTicketTriageAssessment
{
    private const MATRIX = [
        'high' => ['high' => SupportTicketPriority::P1, 'medium' => SupportTicketPriority::P2,
            'low' => SupportTicketPriority::P3],
        'medium' => ['high' => SupportTicketPriority::P2, 'medium' => SupportTicketPriority::P3,
            'low' => SupportTicketPriority::P4],
        'low' => ['high' => SupportTicketPriority::P3, 'medium' => SupportTicketPriority::P4,
            'low' => SupportTicketPriority::P4],
    ];

    public function __construct(
        public SupportTicketImpact $impact,
        public SupportTicketUrgency $urgency,
        public SupportTicketPriority $priority,
    ) {}

    public static function fromReported(SupportTicketImpact $impact, SupportTicketUrgency $urgency): self
    {
        return new self($impact, $urgency, self::MATRIX[$impact->value][$urgency->value]);
    }
}
