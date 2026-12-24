<?php

declare(strict_types=1);

namespace PayZu\Onboarding;

/**
 * O erro único do SDK: toda recusa da API, da troca de token, da rede ou de um pedido fora do contrato. Decida por
 * `errorCode` (estável, em snake_case), nunca pela mensagem; `problem` é o corpo como a API mandou.
 */
final class AccountOpeningException extends \RuntimeException
{
    /** @param array<string, mixed>|null $problem */
    public function __construct(
        string $message,
        public readonly ErrorKind $kind,
        public readonly ?int $status = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $requestId = null,
        public readonly ?array $problem = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function fromProblem(int $status, ?string $body, ?\Throwable $previous = null): self
    {
        $problem = self::objectOf($body);
        $code = self::stringOf($problem, 'code');
        $detail = self::stringOf($problem, 'detail');
        $message = $detail ?? sprintf('A API respondeu %d%s.', $status, $code !== null ? " ({$code})" : '');

        return new self($message, ErrorKind::Api, $status, $code, self::stringOf($problem, 'requestId'), $problem, $previous);
    }

    /** @return array<string, mixed>|null O corpo como objeto JSON, ou `null` quando não é um. */
    public static function objectOf(?string $body): ?array
    {
        if ($body === null || $body === '') {
            return null;
        }
        try {
            $parsed = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($parsed) || ($parsed !== [] && array_is_list($parsed))) {
            return null;
        }
        $object = [];
        foreach ($parsed as $key => $value) {
            $object[(string) $key] = $value;
        }

        return $object;
    }

    /** @param array<string, mixed>|null $object */
    private static function stringOf(?array $object, string $key): ?string
    {
        $value = $object[$key] ?? null;

        return is_string($value) ? $value : null;
    }
}
