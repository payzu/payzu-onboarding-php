<?php

declare(strict_types=1);

namespace PayZu\Onboarding;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use PayZu\Onboarding\Generated\Api\FaceAuthenticationsApi;
use PayZu\Onboarding\Generated\Api\ProposalsApi;
use PayZu\Onboarding\Generated\Api\TenantSettingsApi;
use PayZu\Onboarding\Generated\Configuration;

/** O cliente da API de abertura de conta: crie um por processo; os recursos dividem o mesmo token. */
final class AccountOpening
{
    public const DEFAULT_TIMEOUT_SECONDS = 30.0;

    public readonly ProposalsResource $proposals;
    public readonly FaceAuthenticationsResource $faceAuthentications;
    public readonly SettingsResource $settings;

    /** @var \Closure(): string */
    private readonly \Closure $token;

    /**
     * @param list<string> $scopes Escopos pedidos na troca; vazio pede todos os do grant.
     * @param ClientInterface|null $http Cliente HTTP próprio (proxy, testes); o padrão espera até `$timeout` segundos.
     */
    public function __construct(
        string $baseUrl,
        string $audience,
        Auth $auth,
        array $scopes = [],
        float $timeout = self::DEFAULT_TIMEOUT_SECONDS,
        ?ClientInterface $http = null,
    ) {
        $host = self::ensureSecureUrl(rtrim(self::required($baseUrl, 'baseUrl'), '/'));
        $http ??= new Client(['timeout' => $timeout]);
        $this->token = $auth->accessTokens($http, $host, self::required($audience, 'audience'), $scopes);
        $config = (new Configuration())->setHost($host);
        $this->proposals = new ProposalsResource($config, $this->token, new ProposalsApi($http, $config));
        $this->faceAuthentications = new FaceAuthenticationsResource($config, $this->token, new FaceAuthenticationsApi($http, $config));
        $this->settings = new SettingsResource($config, $this->token, new TenantSettingsApi($http, $config));
    }

    /** O token da API em uso (renovado quando vence), para uma rota que os recursos não embrulham. */
    public function token(): string
    {
        return ($this->token)();
    }

    /** A URL base leva o ID token e o token da API: só https, e http apenas no próprio computador (testes, API local). */
    private static function ensureSecureUrl(string $baseUrl): string
    {
        $scheme = parse_url($baseUrl, PHP_URL_SCHEME);
        $host = parse_url($baseUrl, PHP_URL_HOST);
        $local = $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        if (!is_string($host) || $host === '' || !($scheme === 'https' || $local)) {
            throw new AccountOpeningException('baseUrl precisa ser https (http só em localhost).', ErrorKind::InvalidRequest);
        }

        return $baseUrl;
    }

    private static function required(string $value, string $name): string
    {
        if (trim($value) === '') {
            throw new AccountOpeningException("Informe {$name} ao criar o cliente.", ErrorKind::InvalidRequest);
        }

        return $value;
    }
}
