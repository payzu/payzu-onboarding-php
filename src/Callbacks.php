<?php

declare(strict_types=1);

namespace PayZu\Onboarding;

use PayZu\Onboarding\Generated\Model\CallbackAccountOpeningDelivered;
use PayZu\Onboarding\Generated\Model\CallbackFaceAuthenticationUpdated;
use PayZu\Onboarding\Generated\Model\CallbackProposalClosed;
use PayZu\Onboarding\Generated\Model\CallbackProposalDecided;
use PayZu\Onboarding\Generated\Model\CallbackProposalKycRevoked;
use PayZu\Onboarding\Generated\Model\CallbackProposalSubmitted;
use PayZu\Onboarding\Generated\Model\CallbackProposalWaitingData;
use PayZu\Onboarding\Generated\ObjectSerializer;

/** Verifica os callbacks que a API manda ao seu backend: assinatura, janela de tempo e formato de cada evento. */
final class Callbacks
{
    public const SIGNATURE_HEADER = 'X-Callback-Signature';
    public const TIMESTAMP_HEADER = 'X-Callback-Timestamp';
    public const EVENT_HEADER = 'X-Callback-Event';
    public const ID_HEADER = 'X-Callback-Id';
    public const DEFAULT_TOLERANCE_SECONDS = 300;

    private const SIGNATURE_PREFIX = 'sha256=';
    private const MALFORMED = 'Corpo do callback fora do formato.';
    /** The contract's format for `occurredAt`: an RFC 3339 date and time. */
    private const DATE_TIME = '/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d+)?(Z|[+-]([01]\d|2[0-3]):[0-5]\d)$/D';
    private const EVENTS = [
        'proposal.submitted' => CallbackProposalSubmitted::class,
        'proposal.waiting_data' => CallbackProposalWaitingData::class,
        'proposal.decided' => CallbackProposalDecided::class,
        'proposal.kyc_revoked' => CallbackProposalKycRevoked::class,
        'proposal.closed' => CallbackProposalClosed::class,
        'account_opening.delivered' => CallbackAccountOpeningDelivered::class,
        'face_authentication.updated' => CallbackFaceAuthenticationUpdated::class,
    ];

    /** `sha256=` + HMAC-SHA256 de `<timestamp>.<corpo>`: o que a API manda em `X-Callback-Signature`. */
    public static function sign(string $secret, string $timestamp, string $body): string
    {
        return self::SIGNATURE_PREFIX . hash_hmac('sha256', "{$timestamp}.{$body}", $secret);
    }

    /**
     * Confere a assinatura sobre o corpo cru (antes de qualquer parse), recusa timestamp fora da janela e devolve o
     * evento no tipo dele; o que esta versão não conhece volta como `UnknownCallback`. Qualquer recusa é `AccountOpeningException` com `ErrorKind::InvalidRequest`.
     *
     * @param array<string, string|list<string>> $headers Os cabeçalhos da entrega, com qualquer caixa no nome.
     */
    public static function verify(
        array $headers,
        string $body,
        string $secret,
        int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
        ?int $now = null,
    ): CallbackProposalSubmitted|CallbackProposalWaitingData|CallbackProposalDecided|CallbackProposalKycRevoked|CallbackProposalClosed|CallbackAccountOpeningDelivered|CallbackFaceAuthenticationUpdated|UnknownCallback {
        if ($secret === '') {
            throw self::refusal('Informe o segredo do callback.');
        }
        $timestamp = self::header($headers, self::TIMESTAMP_HEADER);
        $signature = self::header($headers, self::SIGNATURE_HEADER);
        if ($timestamp === null || $signature === null) {
            throw self::refusal('Callback sem assinatura ou sem timestamp.');
        }
        if (preg_match('/^\d{1,18}$/', $timestamp) !== 1 || abs(($now ?? time()) - (int) $timestamp) > $toleranceSeconds) {
            throw self::refusal('Callback com timestamp fora da janela aceita.');
        }
        if (!hash_equals(self::sign($secret, $timestamp, $body), $signature)) {
            throw self::refusal('Assinatura do callback não confere.');
        }

        return self::eventOf($body);
    }

    private static function eventOf(
        string $body,
    ): CallbackProposalSubmitted|CallbackProposalWaitingData|CallbackProposalDecided|CallbackProposalKycRevoked|CallbackProposalClosed|CallbackAccountOpeningDelivered|CallbackFaceAuthenticationUpdated|UnknownCallback {
        try {
            $data = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw self::refusal(self::MALFORMED, $error);
        }
        $event = $data instanceof \stdClass && isset($data->event) && is_string($data->event) ? $data->event : null;
        if ($data instanceof \stdClass && $event !== null && !isset(self::EVENTS[$event])) {
            return self::unknownOf($data, $body) ?? throw self::refusal(self::MALFORMED);
        }
        $type = $event === null ? null : self::EVENTS[$event];
        if ($type === null || !self::keepsItems($data->data ?? null)) {
            throw self::refusal(self::MALFORMED);
        }
        try {
            $model = ObjectSerializer::deserialize($data, $type);
        } catch (\Throwable $error) {
            throw self::refusal(self::MALFORMED, $error);
        }
        $known = $model instanceof CallbackProposalSubmitted
            || $model instanceof CallbackProposalWaitingData
            || $model instanceof CallbackProposalDecided
            || $model instanceof CallbackProposalKycRevoked
            || $model instanceof CallbackProposalClosed
            || $model instanceof CallbackAccountOpeningDelivered
            || $model instanceof CallbackFaceAuthenticationUpdated;
        if (!$known || Contract::problemsOf($model) !== []) {
            throw self::refusal(self::MALFORMED);
        }

        return $model;
    }

    /**
     * The lists of a known event, read before the generated models convert them (a number becomes text, a null element
     * an empty model): every reason carries its code in text and its description, text or null; every step is text.
     */
    private static function keepsItems(mixed $data): bool
    {
        $reasons = $data instanceof \stdClass && is_array($data->reasons ?? null) ? $data->reasons : [];
        $steps = $data instanceof \stdClass && is_array($data->steps ?? null) ? $data->steps : [];
        foreach ($reasons as $reason) {
            if (!$reason instanceof \stdClass || !is_string($reason->code ?? null) || !property_exists($reason, 'description')) {
                return false;
            }
            if ($reason->description !== null && !is_string($reason->description)) {
                return false;
            }
        }

        return array_filter($steps, static fn(mixed $step): bool => !is_string($step)) === [];
    }

    /** The envelope of an event this version does not know, checked as for any other; null when it does not keep it. */
    private static function unknownOf(\stdClass $envelope, string $body): ?UnknownCallback
    {
        $id = $envelope->id ?? null;
        $event = $envelope->event ?? null;
        $occurredAt = $envelope->occurredAt ?? null;
        $attempt = $envelope->attempt ?? null;
        $proposal = $envelope->proposal ?? null;
        $data = $envelope->data ?? null;
        if (!is_string($id) || !is_string($event) || !is_string($occurredAt) || !is_int($attempt)) {
            return null;
        }
        // The generated models parse the date and time of a known event; the unknown one is held to the format too.
        if (preg_match(self::DATE_TIME, $occurredAt) !== 1) {
            return null;
        }
        if (!$proposal instanceof \stdClass || !is_string($proposal->id ?? null) || !$data instanceof \stdClass) {
            return null;
        }
        /** @var array{proposal: array<string, mixed>, data: array<string, mixed>} $raw */
        $raw = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        return new UnknownCallback($id, $event, $occurredAt, $attempt, $raw['proposal'], $raw['data']);
    }

    /** @param array<string, string|list<string>> $headers */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                $first = is_array($value) ? ($value[0] ?? null) : $value;

                return is_string($first) && $first !== '' ? $first : null;
            }
        }

        return null;
    }

    private static function refusal(string $message, ?\Throwable $cause = null): AccountOpeningException
    {
        return new AccountOpeningException($message, ErrorKind::InvalidRequest, previous: $cause);
    }
}
