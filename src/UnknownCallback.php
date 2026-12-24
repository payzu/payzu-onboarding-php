<?php

declare(strict_types=1);

namespace PayZu\Onboarding;

/**
 * Evento que esta versão ainda não conhece (eventos novos podem chegar a qualquer momento): assinatura e envelope
 * conferidos, `event` como chegou e `data` sem tipo. Ignore-o e responda 2xx.
 */
final class UnknownCallback
{
    /**
     * @param array<string, mixed> $proposal
     * @param array<string, mixed> $data
     */
    public function __construct(
        public readonly string $id,
        public readonly string $event,
        public readonly string $occurredAt,
        public readonly int $attempt,
        public readonly array $proposal,
        public readonly array $data,
    ) {}
}
