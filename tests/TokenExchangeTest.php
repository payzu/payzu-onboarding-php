<?php

declare(strict_types=1);

namespace PayZu\Onboarding\Tests;

use GuzzleHttp\Exception\ConnectException;
use PayZu\Onboarding\AccountOpeningException;
use PayZu\Onboarding\ErrorKind;
use PayZu\Onboarding\TokenExchange;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class TokenExchangeTest extends TestCase
{
    private FakeApi $api;
    private float $now = 0.0;

    protected function setUp(): void
    {
        $this->api = new FakeApi();
    }

    #[Test]
    public function guarda_o_token_e_renova_um_minuto_antes_de_vencer(): void
    {
        $issued = ['t1', 't2'];
        $this->api->respond = static function () use (&$issued): array {
            return [200, FakeApi::tokenAnswer((string) array_shift($issued), 900)];
        };
        $exchange = $this->exchange();
        $first = $exchange->token();
        $this->now = 839.0;
        $cached = $exchange->token();
        $this->now = 841.0;
        $renewed = $exchange->token();
        self::assertSame(['t1', 't1', 't2'], [$first, $cached, $renewed]);
        self::assertCount(2, $this->api->requests);
    }

    #[Test]
    public function expires_in_zero_renova_na_proxima_chamada_e_ausente_vale_o_padrao(): void
    {
        $answers = [FakeApi::tokenAnswer('t1', 0), FakeApi::tokenAnswer('t2', null), FakeApi::tokenAnswer('t3')];
        $this->api->respond = static function () use (&$answers): array {
            return [200, array_shift($answers)];
        };
        $exchange = $this->exchange();
        $first = $exchange->token();
        $second = $exchange->token();
        $this->now = 839.0;
        $cached = $exchange->token();
        self::assertSame(['t1', 't2', 't2'], [$first, $second, $cached]);
    }

    #[Test]
    public function escopos_vao_na_troca(): void
    {
        $this->api->respond = static fn(): array => [200, FakeApi::tokenAnswer()];
        $this->exchange(['proposals:read', 'proposals:write'])->token();
        $sent = $this->api->body(0);
        self::assertSame('urn:ietf:params:oauth:grant-type:token-exchange', $sent['grant_type']);
        self::assertSame('urn:ietf:params:oauth:token-type:id_token', $sent['subject_token_type']);
        self::assertSame('proposals:read proposals:write', $sent['scope']);
        self::assertArrayNotHasKey('actor', $sent);
    }

    #[Test]
    public function recusa_da_troca_vira_erro_de_autenticacao(): void
    {
        $this->api->respond = static fn(): array => [400, ['error' => 'invalid_grant', 'error_description' => 'grant revogado']];
        $error = $this->refusal(fn() => $this->exchange()->token());
        self::assertSame([ErrorKind::Auth, 400, 'invalid_grant'], [$error->kind, $error->status, $error->errorCode]);
    }

    #[Test]
    public function troca_que_nao_chega_a_api_e_erro_de_rede(): void
    {
        $this->api->respond = static fn(RequestInterface $request): \Throwable => new ConnectException('recusada', $request);
        self::assertSame(ErrorKind::Network, $this->refusal(fn() => $this->exchange()->token())->kind);
    }

    /** @param list<string> $scopes */
    private function exchange(array $scopes = []): TokenExchange
    {
        return new TokenExchange(
            $this->api->client(),
            'https://api.test',
            'tenant-a',
            static fn(): string => 'google-id-token',
            $scopes,
            fn(): float => $this->now,
        );
    }

    private function refusal(\Closure $attempt): AccountOpeningException
    {
        try {
            $attempt();
        } catch (AccountOpeningException $error) {
            return $error;
        }
        self::fail('esperava AccountOpeningException');
    }
}
