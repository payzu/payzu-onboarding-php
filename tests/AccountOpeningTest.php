<?php

declare(strict_types=1);

namespace PayZu\Onboarding\Tests;

use GuzzleHttp\Exception\ConnectException;
use PayZu\Onboarding\AccountOpening;
use PayZu\Onboarding\AccountOpeningException;
use PayZu\Onboarding\Auth;
use PayZu\Onboarding\ErrorKind;
use PayZu\Onboarding\Generated\Model\CreateProposalRequest;
use PayZu\Onboarding\ProposalsResource;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class AccountOpeningTest extends TestCase
{
    private FakeApi $api;

    protected function setUp(): void
    {
        $this->api = new FakeApi();
    }

    #[Test]
    public function monta_rota_query_e_bearer_das_leituras(): void
    {
        $this->api->respond = static fn(RequestInterface $request): array => match ($request->getUri()->getPath()) {
            '/v1/proposals' => [200, ['items' => [FakeApi::summary()], 'nextCursor' => null]],
            '/v1/proposals/lookup' => [200, FakeApi::detail()],
            '/v1/proposals/prop_1/journey' => [200, FakeApi::journey()],
            default => [200, ['proposalId' => 'prop_1', 'files' => []]],
        };
        $client = $this->client();
        $page = $client->proposals->list(status: ['IN_ANALYSIS', 'WAITING_DATA'], limit: 10, cursor: 'c_2');
        $proposal = $client->proposals->get(id: 'prop_1');
        $client->proposals->get(clientCode: 'erp:1');
        $latest = $client->proposals->get(taxId: '12.345.678/0001-95');
        $journey = $client->proposals->journey('prop_1');
        $client->proposals->files('prop_1');
        self::assertSame('prop_1', $page->getItems()[0]->getId());
        self::assertSame('IN_ANALYSIS', $page->getItems()[0]->getStatus());
        self::assertSame('erp:1', $proposal->getClientCode());
        self::assertSame('prop_1', $latest->getId());
        self::assertSame(['taxId' => '12.345.678/0001-95'], $this->api->body(3));
        self::assertSame('application/json', $this->api->requests[3]->getHeaderLine('content-type'));
        self::assertSame('MEMBERS', $journey->getCurrentStep());
        self::assertSame(
            [
                'GET /v1/proposals?limit=10&cursor=c_2&status=IN_ANALYSIS&status=WAITING_DATA',
                'GET /v1/proposals/lookup?id=prop_1',
                'GET /v1/proposals/lookup?clientCode=erp%3A1',
                'POST /v1/proposals/lookup',
                'GET /v1/proposals/prop_1/journey',
                'GET /v1/proposals/prop_1/files',
            ],
            $this->api->calls(),
        );
        foreach ($this->api->requests as $request) {
            self::assertSame('Bearer api-token', $request->getHeaderLine('authorization'));
        }
        self::assertStringStartsWith('payzu-onboarding-php/', $this->api->requests[0]->getHeaderLine('user-agent'));
    }

    #[Test]
    public function autenticacao_facial_cria_lista_com_filtros_e_consulta_por_id(): void
    {
        $captureUrl = 'https://verificacao.cliente.com.br/embed/k3N9xQ2vL7bT5wR8?h=app&s=y';
        $this->api->respond = static fn(RequestInterface $request): array => match (true) {
            $request->getMethod() === 'POST' => [201, [
                'id' => 'face_1',
                'external_id' => 'login-1',
                'status' => 'pending',
                'capture_url' => $captureUrl,
                'expires_at' => '2026-12-16T14:15:00.000Z',
            ]],
            $request->getUri()->getQuery() !== '' => [200, ['items' => [], 'next_cursor' => null]],
            default => [200, FakeApi::face()],
        };
        $input = [
            'external_id' => 'login-1',
            'tax_id' => '52998224725',
            'embed' => ['host' => 'app', 'return_url' => 'meuapp://face'],
        ];
        $faces = $this->client()->faceAuthentications;
        self::assertSame($captureUrl, $faces->create($input)->getCaptureUrl());
        $faces->list(status: 'approved', createdFrom: new \DateTimeImmutable('2026-12-16T00:00:00-03:00'), limit: 10);
        $face = $faces->get('face_1');
        self::assertSame('login-1', $face->getExternalId());
        self::assertSame('52998224725', $face->getTaxId());
        self::assertSame($input, $this->api->body(0));
        self::assertSame(
            [
                'POST /v1/face/authentications',
                'GET /v1/face/authentications?status=approved&created_from=2026-12-16T00%3A00%3A00-03%3A00&limit=10',
                'GET /v1/face/authentications/face_1',
            ],
            $this->api->calls(),
        );
    }

    #[Test]
    public function documento_sem_proposta_nao_dispara_outra_consulta(): void
    {
        $this->api->respond = static fn(): array => [404, ['code' => 'proposal_not_found', 'status' => 404]];
        $error = $this->refusal(fn() => $this->client()->proposals->get(taxId: '52998224725'));
        self::assertSame(404, $error->status);
        self::assertSame('proposal_not_found', $error->errorCode);
        self::assertSame(['POST /v1/proposals/lookup'], $this->api->calls());
        self::assertSame(['taxId' => '52998224725'], $this->api->body(0));
    }

    #[Test]
    public function consulta_por_um_so_identificador_nenhum_ou_mais_de_um_nem_chega_a_api(): void
    {
        $proposals = $this->client()->proposals;
        $attempts = [
            static fn() => $proposals->get(),
            static fn() => $proposals->get(id: ''),
            static fn() => $proposals->get(clientCode: ' '),
            static fn() => $proposals->get(taxId: '           '),
            static fn() => $proposals->get(id: 'prop_1', taxId: '52998224725'),
            static fn() => $proposals->get(id: 'prop_1', clientCode: 'erp:1', taxId: '52998224725'),
        ];
        foreach ($attempts as $attempt) {
            $error = $this->refusal($attempt);
            self::assertSame(ErrorKind::InvalidRequest, $error->kind);
            self::assertSame('Informe só um entre id, clientCode e taxId.', $error->getMessage());
        }
        self::assertSame([], $this->api->requests);
    }

    #[Test]
    public function lista_filtra_so_por_status_e_a_busca_saiu(): void
    {
        $list = (new \ReflectionMethod(ProposalsResource::class, 'list'))->getParameters();
        self::assertSame(
            ['status', 'limit', 'cursor'],
            array_map(static fn(\ReflectionParameter $parameter): string => $parameter->getName(), $list),
        );
        self::assertNotContains('search', get_class_methods(ProposalsResource::class));
    }

    #[Test]
    public function corpo_em_array_sai_no_formato_do_contrato(): void
    {
        $this->api->respond = static fn(): array => [
            201,
            [...FakeApi::summary(), 'status' => 'CREATED', 'journeyUrl' => 'https://p/k3N9xQ2vL7', 'embedUrl' => null],
        ];
        $created = $this->client()->proposals->create([
            'clientCode' => 'erp:1',
            'type' => 'COMPANY',
            'taxId' => '12345678000195',
            'callbackUrl' => 'https://erp.exemplo.com.br/callbacks',
            'prefill' => ['terms' => ['accepted' => true]],
        ]);
        self::assertSame('https://p/k3N9xQ2vL7', $created->getJourneyUrl());
        self::assertNull($created->getEmbedUrl());
        self::assertSame('LINK', $created->getDelivery());
        $body = $this->api->body(0);
        self::assertSame('erp:1', $body['clientCode']);
        self::assertSame('https://erp.exemplo.com.br/callbacks', $body['callbackUrl']);
        self::assertEquals(['terms' => ['accepted' => true]], $body['prefill']);
    }

    #[Test]
    public function dominio_proprio_pede_le_e_remove(): void
    {
        $domain = ['active' => null, 'pending' => [
            'host' => 'conta.loja.exemplo',
            'status' => 'pending_dns',
            'problem' => 'cname_not_found',
            'record' => ['type' => 'CNAME', 'name' => 'conta.loja.exemplo', 'value' => '4f1c.dominios.exemplo'],
            'requested_at' => '2026-12-22T14:00:00.000Z',
            'last_checked_at' => null,
        ]];
        $this->api->respond = static fn(RequestInterface $request): array => $request->getMethod() === 'DELETE' ? [204, null] : [200, $domain];
        $settings = $this->client()->settings;
        $settings->updateDomain(['host' => 'conta.loja.exemplo']);
        $read = $settings->domain();
        $settings->deleteDomain();
        self::assertNull($read->getActive());
        self::assertSame('4f1c.dominios.exemplo', $read->getPending()?->getRecord()->getValue());
        self::assertSame(
            ['PUT /v1/settings/domain', 'GET /v1/settings/domain', 'DELETE /v1/settings/domain'],
            $this->api->calls(),
        );
        self::assertSame(['host' => 'conta.loja.exemplo'], $this->api->body(0));
    }

    #[Test]
    public function jornada_embutida_cadastro_criacao_e_link_novo(): void
    {
        $embedUrl = 'https://p/embed/t?o=https%3A%2F%2Ferp.exemplo.com.br&s=y';
        $settings = ['allowedOrigins' => ['https://erp.exemplo.com.br'], 'returnUrls' => ['meuapp://abertura']];
        $embedded = [...FakeApi::summary(), 'status' => 'CREATED', 'delivery' => 'EMBEDDED', 'journeyUrl' => null, 'embedUrl' => $embedUrl];
        $this->api->respond = static fn(RequestInterface $request): array => $request->getUri()->getPath() === '/v1/settings/embed'
            ? [200, $settings]
            : [200, $embedded];
        $client = $this->client();
        $saved = $client->settings->updateEmbed($settings);
        $client->settings->embed();
        $created = $client->proposals->create([
            'clientCode' => 'erp:2',
            'type' => 'COMPANY',
            'taxId' => '12345678000195',
            'embed' => ['origin' => 'https://erp.exemplo.com.br'],
        ]);
        $moved = $client->proposals->issueLink('prop_1', ['embed' => ['host' => 'app', 'returnUrl' => 'meuapp://abertura']]);
        self::assertSame(['https://erp.exemplo.com.br'], $saved->getAllowedOrigins());
        self::assertSame('EMBEDDED', $created->getDelivery());
        self::assertNull($created->getJourneyUrl());
        self::assertSame($embedUrl, $created->getEmbedUrl());
        self::assertSame($embedUrl, $moved->getEmbedUrl());
        self::assertSame(
            ['PUT /v1/settings/embed', 'GET /v1/settings/embed', 'POST /v1/proposals', 'POST /v1/proposals/prop_1/actions/issue-link'],
            $this->api->calls(),
        );
        self::assertEquals($settings, $this->api->body(0));
        self::assertEquals(['origin' => 'https://erp.exemplo.com.br'], $this->api->body(2)['embed']);
        self::assertArrayNotHasKey('journey', $this->api->body(2));
        self::assertEquals(['host' => 'app', 'returnUrl' => 'meuapp://abertura'], $this->api->body(3)['embed']);
    }

    #[Test]
    public function modelo_gerado_tambem_serve_de_corpo(): void
    {
        $this->api->respond = static fn(): array => [
            201,
            [...FakeApi::summary(), 'status' => 'CREATED', 'journeyUrl' => 'https://p/k3N9xQ2vL7', 'embedUrl' => null],
        ];
        $request = (new CreateProposalRequest())->setClientCode('erp:1')->setType('PERSON')->setTaxId('52998224725');
        $this->client()->proposals->create($request);
        self::assertEquals(['clientCode' => 'erp:1', 'type' => 'PERSON', 'taxId' => '52998224725'], $this->api->body(0));
    }

    #[Test]
    public function corpo_fora_do_contrato_e_recusado_sem_ir_a_api(): void
    {
        $error = $this->refusal(fn() => $this->client()->proposals->create(['clientCode' => 'erp:1']));
        self::assertSame(ErrorKind::InvalidRequest, $error->kind);
        self::assertSame([], $this->api->requests);
        $nested = $this->refusal(fn() => $this->client()->proposals->create([
            'clientCode' => 'erp:1',
            'type' => 'PERSON',
            'taxId' => '52998224725',
            'prefill' => ['members' => ['members' => [['role' => 'ADMIN']]]],
        ]));
        self::assertSame(ErrorKind::InvalidRequest, $nested->kind);
        self::assertStringContainsString('prefill.members.members.', $nested->getMessage());
    }

    #[Test]
    public function campo_desconhecido_e_recusado_com_o_caminho_sem_ir_a_api(): void
    {
        $base = ['clientCode' => 'erp:1', 'type' => 'PERSON', 'taxId' => '52998224725'];
        $cases = [
            'clientcode' => [...$base, 'clientcode' => 'erp:1'],
            'prefill.terms.aceito' => [...$base, 'prefill' => ['terms' => ['accepted' => true, 'aceito' => true]]],
            'prefill.members.members[0].nome' => [
                ...$base,
                'prefill' => ['members' => ['members' => [['taxId' => '52998224725', 'name' => 'Ana Lima', 'role' => 'ADMIN', 'nome' => 'x']]]],
            ],
        ];
        foreach ($cases as $path => $body) {
            $error = $this->refusal(fn() => $this->client()->proposals->create($body));
            self::assertSame(ErrorKind::InvalidRequest, $error->kind);
            self::assertStringContainsString("'{$path}'", $error->getMessage());
        }
        self::assertSame([], $this->api->requests);
    }

    #[Test]
    public function enum_que_a_versao_nao_conhece_passa_na_leitura_e_na_serializacao(): void
    {
        $this->api->respond = static fn(): array => [200, [...FakeApi::summary(), 'status' => 'STATUS_NOVO']];
        $proposal = $this->client()->proposals->cancel('prop_1', ['expectedVersion' => 3]);
        self::assertSame('STATUS_NOVO', $proposal->getStatus());
        self::assertStringContainsString('STATUS_NOVO', json_encode($proposal, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function data_que_nao_abre_na_resposta_vira_erro_da_api(): void
    {
        $this->api->respond = static fn(): array => [200, [...FakeApi::summary(), 'createdAt' => 'não é data']];
        self::assertSame(ErrorKind::Api, $this->refusal(fn() => $this->client()->proposals->cancel('prop_1', ['expectedVersion' => 3]))->kind);
    }

    #[Test]
    public function resposta_com_valor_fora_do_tipo_vira_erro_da_api(): void
    {
        $answers = [
            [...FakeApi::summary(), 'id' => ['k' => 'v']],
            [...FakeApi::summary(), 'status' => null],
        ];
        foreach ($answers as $answer) {
            $this->api->respond = static fn(): array => [200, $answer];
            self::assertSame(ErrorKind::Api, $this->refusal(fn() => $this->client()->proposals->cancel('prop_1', ['expectedVersion' => 3]))->kind);
        }
    }

    #[Test]
    public function campo_com_valor_fora_do_tipo_e_recusado_com_o_caminho_sem_ir_a_api(): void
    {
        $base = ['clientCode' => 'erp:1', 'type' => 'PERSON', 'taxId' => '52998224725'];
        $cases = [
            'clientCode' => [...$base, 'clientCode' => ['erp:1']],
            'taxId' => [...$base, 'taxId' => ['k' => 'v']],
            'prefill.complianceQuestions.monthlyIncome' => [...$base, 'prefill' => ['complianceQuestions' => ['monthlyIncome' => ['24']]]],
            'prefill.terms.accepted' => [...$base, 'prefill' => ['terms' => ['accepted' => 'sim']]],
        ];
        foreach ($cases as $path => $body) {
            $error = $this->refusal(fn() => $this->client()->proposals->create($body));
            self::assertSame(ErrorKind::InvalidRequest, $error->kind);
            self::assertStringContainsString("'{$path}'", $error->getMessage());
        }
        $nullItem = $this->refusal(fn() => $this->client()->proposals->create([...$base, 'prefill' => ['members' => ['members' => [null]]]]));
        self::assertStringContainsString("'prefill.members.members'", $nullItem->getMessage());
        $version = $this->refusal(fn() => $this->client()->proposals->cancel('prop_1', ['expectedVersion' => true]));
        self::assertStringContainsString("'expectedVersion'", $version->getMessage());
        self::assertSame([], $this->api->requests);
    }

    #[Test]
    public function argumento_da_listagem_ou_da_consulta_fora_do_contrato_e_erro_do_pedido(): void
    {
        $proposals = $this->client()->proposals;
        $attempts = [
            static fn() => $proposals->list(limit: 0),
            static fn() => $proposals->list(status: []),
            static fn() => $proposals->get(taxId: '123'),
        ];
        foreach ($attempts as $attempt) {
            $error = $this->refusal($attempt);
            self::assertSame(ErrorKind::InvalidRequest, $error->kind);
            self::assertStringStartsWith('Argumento fora do contrato', $error->getMessage());
        }
        self::assertSame([], $this->api->requests);
    }

    #[Test]
    public function problem_details_vira_erro_com_codigo(): void
    {
        $this->api->respond = static fn(): array => [410, [
            'type' => 'about:blank',
            'title' => 'proposal_expired',
            'status' => 410,
            'code' => 'proposal_expired',
            'detail' => 'O prazo da proposta venceu.',
            'requestId' => 'req_1',
        ]];
        $error = $this->refusal(fn() => $this->client()->proposals->issueLink('prop_1'));
        self::assertSame(
            [ErrorKind::Api, 410, 'proposal_expired', 'req_1'],
            [$error->kind, $error->status, $error->errorCode, $error->requestId],
        );
        self::assertSame('O prazo da proposta venceu.', $error->getMessage());
        self::assertSame('proposal_expired', $error->problem['code'] ?? null);
    }

    #[Test]
    public function resposta_de_sucesso_fora_do_contrato_vira_erro_da_api(): void
    {
        $this->api->respond = static fn(): array => [200, 'texto'];
        $error = $this->refusal(fn() => $this->client()->proposals->get(id: 'prop_1'));
        self::assertSame(ErrorKind::Api, $error->kind);
        self::assertCount(1, $this->api->requests);
    }

    #[Test]
    public function api_fora_do_ar_e_erro_de_rede(): void
    {
        $this->api->respond = static fn(RequestInterface $request): \Throwable => new ConnectException('recusada', $request);
        $error = $this->refusal(fn() => $this->client()->proposals->get(id: 'prop_1'));
        self::assertSame(ErrorKind::Network, $error->kind);
    }

    #[Test]
    public function opcoes_obrigatorias(): void
    {
        $error = $this->refusal(static fn() => new AccountOpening(' ', 'tenant-a', Auth::staticToken('t')));
        self::assertSame(ErrorKind::InvalidRequest, $error->kind);
    }

    #[Test]
    public function credencial_so_sai_por_https_fora_do_proprio_computador(): void
    {
        foreach (['http://api.exemplo.com.br', 'ftp://api', 'api.exemplo.com.br'] as $baseUrl) {
            $error = $this->refusal(static fn() => new AccountOpening($baseUrl, 'tenant-a', Auth::staticToken('t')));
            self::assertStringContainsString('https', $error->getMessage());
        }
        foreach (['http://localhost:8090', 'http://127.0.0.1:8090', 'http://[::1]:8090'] as $baseUrl) {
            self::assertSame('t', (new AccountOpening($baseUrl, 'tenant-a', Auth::staticToken('t')))->token());
        }
    }

    #[Test]
    public function id_token_e_trocado_antes_da_primeira_chamada(): void
    {
        $this->api->respond = static fn(RequestInterface $request): array => $request->getUri()->getPath() === '/oauth/token'
            ? [200, FakeApi::tokenAnswer()]
            : [200, FakeApi::summary()];
        $client = new AccountOpening('https://api.test', 'tenant-a', Auth::idToken('google-id-token'), http: $this->api->client());
        $client->proposals->cancel('prop_1', ['expectedVersion' => 3]);
        [$exchange, $cancel] = $this->api->requests;
        $sent = $this->api->body(0);
        self::assertSame('google-id-token', $sent['subject_token']);
        self::assertSame('tenant-a', $sent['audience']);
        self::assertSame('/oauth/token', $exchange->getUri()->getPath());
        self::assertSame('/v1/proposals/prop_1/actions/cancel', $cancel->getUri()->getPath());
        self::assertSame(['expectedVersion' => 3], $this->api->body(1));
        self::assertSame('Bearer api-token', $cancel->getHeaderLine('authorization'));
    }

    private function client(): AccountOpening
    {
        return new AccountOpening('https://api.test/', 'tenant-a', Auth::staticToken('api-token'), http: $this->api->client());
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
