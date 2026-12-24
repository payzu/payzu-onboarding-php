<?php

declare(strict_types=1);

namespace PayZu\Onboarding;

use GuzzleHttp\ClientInterface;

/** Como o cliente prova quem é: o ID token Google da conta de serviço trocado pelo token da API (RFC 8693). */
final class Auth
{
    private const GOOGLE = 'google';
    private const ID_TOKEN = 'id_token';
    private const STATIC_TOKEN = 'static_token';

    /** @param (\Closure(): string)|null $source */
    private function __construct(
        private readonly string $type,
        private readonly ?\Closure $source,
        private readonly ?string $googleAudience,
    ) {}

    /** O ID token da conta de serviço em que o processo roda (precisa de `google/auth`); a audiência padrão é a baseUrl. */
    public static function google(?string $audience = null): self
    {
        return new self(self::GOOGLE, null, $audience);
    }

    /** @param string|\Closure(): string $token Um ID token Google, ou uma função que devolve um a cada troca. */
    public static function idToken(string|\Closure $token): self
    {
        return new self(self::ID_TOKEN, self::sourceOf($token), null);
    }

    /** @param string|\Closure(): string $token Um token da própria API, obtido por fora, usado como está. */
    public static function staticToken(string|\Closure $token): self
    {
        return new self(self::STATIC_TOKEN, self::sourceOf($token), null);
    }

    /**
     * O que cada chamada usa para obter o token da API, conforme a forma de autenticação escolhida.
     *
     * @internal
     *
     * @param list<string> $scopes
     *
     * @return \Closure(): string
     */
    public function accessTokens(
        ClientInterface $http,
        string $baseUrl,
        string $audience,
        array $scopes,
    ): \Closure {
        if ($this->type === self::STATIC_TOKEN && $this->source !== null) {
            return $this->source;
        }
        $idToken = $this->source ?? GoogleIdTokens::of($this->googleAudience ?? $baseUrl);
        $exchange = new TokenExchange(
            $http,
            $baseUrl,
            $audience,
            $idToken,
            $scopes,
            static fn(): float => hrtime(true) / 1e9,
        );

        return $exchange->token(...);
    }

    /**
     * @param string|\Closure(): string $token
     *
     * @return \Closure(): string
     */
    private static function sourceOf(string|\Closure $token): \Closure
    {
        return is_string($token) ? static fn(): string => $token : $token;
    }
}
