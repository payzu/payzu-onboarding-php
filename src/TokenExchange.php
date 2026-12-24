<?php

declare(strict_types=1);

namespace PayZu\Onboarding;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Troca o ID token pelo token da API e o guarda até perto de vencer.
 *
 * @internal
 */
final class TokenExchange
{
    private const PATH = '/oauth/token';
    private const GRANT_TYPE = 'urn:ietf:params:oauth:grant-type:token-exchange';
    private const ID_TOKEN_TYPE = 'urn:ietf:params:oauth:token-type:id_token';
    private const DEFAULT_EXPIRES_IN = 900.0;
    // Renova um minuto antes de vencer; um token que vive menos de dois minutos, na metade da vida.
    private const RENEWAL_MARGIN = 60.0;

    private ?string $value = null;
    private float $renewAt = 0.0;

    /**
     * @param \Closure(): string $idToken
     * @param list<string> $scopes
     * @param \Closure(): float $clock
     */
    public function __construct(
        private readonly ClientInterface $http,
        private readonly string $baseUrl,
        private readonly string $audience,
        private readonly \Closure $idToken,
        private readonly array $scopes,
        private readonly \Closure $clock,
    ) {}

    public function token(): string
    {
        $cached = $this->value;
        if ($cached !== null && ($this->clock)() < $this->renewAt) {
            return $cached;
        }
        [$value, $lifetime] = $this->exchange();
        $this->value = $value;
        $this->renewAt = ($this->clock)() + $lifetime - min(self::RENEWAL_MARGIN, $lifetime / 2);

        return $value;
    }

    /** @return array{0: string, 1: float} */
    private function exchange(): array
    {
        $payload = [
            'grant_type' => self::GRANT_TYPE,
            'subject_token_type' => self::ID_TOKEN_TYPE,
            'subject_token' => ($this->idToken)(),
            'audience' => $this->audience,
        ];
        if ($this->scopes !== []) {
            $payload['scope'] = implode(' ', $this->scopes);
        }
        try {
            $response = $this->http->request('POST', $this->baseUrl . self::PATH, [
                'json' => $payload,
                'headers' => ['accept' => 'application/json'],
                'http_errors' => false,
            ]);
        } catch (GuzzleException $error) {
            throw new AccountOpeningException('A troca de token não chegou à API.', ErrorKind::Network, previous: $error);
        }
        $status = $response->getStatusCode();
        $body = AccountOpeningException::objectOf((string) $response->getBody());
        $token = $body['access_token'] ?? null;
        if ($status >= 300 || !is_string($token) || $token === '') {
            $code = $body['error'] ?? null;
            $code = is_string($code) ? $code : null;

            throw new AccountOpeningException(
                sprintf('A troca de token falhou (%d%s).', $status, $code !== null ? ", {$code}" : ''),
                ErrorKind::Auth,
                $status,
                $code,
                null,
                $body,
            );
        }
        $expiresIn = $body['expires_in'] ?? null;
        $lifetime = is_int($expiresIn) || is_float($expiresIn) ? (float) $expiresIn : self::DEFAULT_EXPIRES_IN;

        return [$token, max(0.0, $lifetime)];
    }
}
