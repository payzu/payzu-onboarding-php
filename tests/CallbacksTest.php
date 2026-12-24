<?php

declare(strict_types=1);

namespace PayZu\Onboarding\Tests;

use PayZu\Onboarding\AccountOpeningException;
use PayZu\Onboarding\Callbacks;
use PayZu\Onboarding\ErrorKind;
use PayZu\Onboarding\Generated\Model\CallbackAccountOpeningDelivered;
use PayZu\Onboarding\Generated\Model\CallbackFaceAuthenticationUpdated;
use PayZu\Onboarding\Generated\Model\CallbackProposalDecided;
use PayZu\Onboarding\Generated\Model\CallbackProposalKycRevoked;
use PayZu\Onboarding\Generated\Model\CallbackProposalWaitingData;
use PayZu\Onboarding\UnknownCallback;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CallbacksTest extends TestCase
{
    private const SECRET = 'segredo-do-tenant';
    private const NOW = 1_760_000_000;

    #[Test]
    public function aceita_a_entrega_assinada_e_devolve_o_evento_no_tipo_dele(): void
    {
        $event = $this->verify(json_encode(self::decided(), JSON_THROW_ON_ERROR));
        self::assertInstanceOf(CallbackProposalDecided::class, $event);
        self::assertSame('APPROVED', $event->getData()->getStatus());
        self::assertSame('prop_1', $event->getProposal()->getId());
    }

    #[Test]
    public function aceita_a_conta_aberta_no_tipo_dela(): void
    {
        $delivered = [
            ...self::decided(),
            'event' => 'account_opening.delivered',
            'data' => [
                'status' => 'DELIVERED',
                'bankReference' => 'prop_1',
                'account' => ['branch' => '0001', 'accountNumber' => '12345-6', 'providerAccountId' => 'acc_1'],
                'holder' => ['name' => 'Maria Silva', 'email' => 'maria@exemplo.com.br', 'emailVerifiedAt' => null],
            ],
        ];
        $event = $this->verify(json_encode($delivered, JSON_THROW_ON_ERROR));
        self::assertInstanceOf(CallbackAccountOpeningDelivered::class, $event);
        self::assertSame('acc_1', $event->getData()->getAccount()->getProviderAccountId());
        self::assertSame('maria@exemplo.com.br', $event->getData()->getHolder()->getEmail());
    }

    #[Test]
    public function aceita_o_resultado_da_autenticacao_facial_que_nao_tem_proposta(): void
    {
        $updated = [
            'id' => 'cb_2',
            'event' => 'face_authentication.updated',
            'occurredAt' => '2026-10-09T11:59:58.000Z',
            'attempt' => 1,
            'face_authentication' => FakeApi::face(),
            'data' => ['status' => 'approved', 'rejection_reason' => null],
        ];
        $event = $this->verify(json_encode($updated, JSON_THROW_ON_ERROR));
        self::assertInstanceOf(CallbackFaceAuthenticationUpdated::class, $event);
        self::assertSame('login-1', $event->getFaceAuthentication()->getExternalId());
        self::assertSame('approved', $event->getData()->getStatus());

        unset($updated['face_authentication']);
        $this->expectException(AccountOpeningException::class);
        $this->verify(json_encode([...$updated, 'proposal' => FakeApi::summary()], JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function cabecalhos_valem_em_qualquer_caixa_e_em_lista(): void
    {
        $body = json_encode(self::decided(), JSON_THROW_ON_ERROR);
        $timestamp = (string) (self::NOW - 2);
        $event = Callbacks::verify(
            ['x-callback-timestamp' => [$timestamp], 'X-CALLBACK-SIGNATURE' => [Callbacks::sign(self::SECRET, $timestamp, $body)]],
            $body,
            self::SECRET,
            now: self::NOW,
        );
        self::assertInstanceOf(CallbackProposalDecided::class, $event);
    }

    #[Test]
    public function recusa_assinatura_que_nao_confere_ou_ausente(): void
    {
        $body = json_encode(self::decided(), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('não confere', $this->refusal(fn() => $this->verify($body, signature: 'sha256=' . str_repeat('0', 64)))->getMessage());
        self::assertStringContainsString('sem assinatura', $this->refusal(
            static fn() => Callbacks::verify(['X-Callback-Timestamp' => (string) self::NOW], '{}', self::SECRET, now: self::NOW),
        )->getMessage());
    }

    #[Test]
    public function segredo_vazio_e_recusa_tipada(): void
    {
        $body = json_encode(self::decided(), JSON_THROW_ON_ERROR);
        $timestamp = (string) (self::NOW - 2);
        $error = $this->refusal(static fn() => Callbacks::verify(
            ['X-Callback-Timestamp' => $timestamp, 'X-Callback-Signature' => Callbacks::sign('', $timestamp, $body)],
            $body,
            '',
            now: self::NOW,
        ));
        self::assertStringContainsString('segredo', $error->getMessage());
    }

    #[Test]
    public function recusa_timestamp_fora_da_janela_ou_que_nao_e_numero(): void
    {
        $body = json_encode(self::decided(), JSON_THROW_ON_ERROR);
        foreach ([(string) (self::NOW - 301), '²', '-5', '99999999999999999999'] as $timestamp) {
            self::assertStringContainsString('fora da janela', $this->refusal(fn() => $this->verify($body, $timestamp))->getMessage());
        }
    }

    #[Test]
    public function aceita_evento_que_esta_versao_nao_conhece_sem_tipo_e_recusa_o_sem_envelope(): void
    {
        $renamed = [...self::decided(), 'event' => 'proposal.renamed', 'data' => ['newName' => 'Loja']];
        $event = $this->verify(json_encode($renamed, JSON_THROW_ON_ERROR));
        self::assertInstanceOf(UnknownCallback::class, $event);
        self::assertSame('proposal.renamed', $event->event);
        self::assertSame('cb_1', $event->id);
        self::assertSame(1, $event->attempt);
        self::assertSame('prop_1', $event->proposal['id']);
        self::assertSame(['newName' => 'Loja'], $event->data);

        $body = json_encode($renamed, JSON_THROW_ON_ERROR);
        $withoutProposal = $renamed;
        unset($withoutProposal['proposal']);
        $listData = [...$renamed, 'data' => []];
        self::assertStringContainsString('não confere', $this->refusal(fn() => $this->verify($body, signature: 'sha256=' . str_repeat('0', 64)))->getMessage());
        self::assertStringContainsString('fora da janela', $this->refusal(fn() => $this->verify($body, (string) (self::NOW - 301)))->getMessage());
        foreach ([$withoutProposal, $listData, [...$renamed, 'attempt' => '1']] as $broken) {
            $refused = json_encode($broken, JSON_THROW_ON_ERROR);
            self::assertSame(ErrorKind::InvalidRequest, $this->refusal(fn() => $this->verify($refused))->kind);
        }
    }

    #[Test]
    public function evento_desconhecido_so_passa_com_occurred_at_em_data_e_hora_rfc_3339(): void
    {
        $renamed = [...self::decided(), 'event' => 'proposal.renamed'];
        foreach (['2026-10-09T11:59:58Z', '2026-10-09T08:59:58.123456-03:00'] as $occurredAt) {
            $event = $this->verify(json_encode([...$renamed, 'occurredAt' => $occurredAt], JSON_THROW_ON_ERROR));
            self::assertInstanceOf(UnknownCallback::class, $event);
            self::assertSame($occurredAt, $event->occurredAt);
        }
        $malformed = ['invalido', '', '2026-10-09', '2026-10-09 11:59:58', '1760000000', '2026-13-45T25:61:61Z'];
        foreach ($malformed as $occurredAt) {
            $body = json_encode([...$renamed, 'occurredAt' => $occurredAt], JSON_THROW_ON_ERROR);
            self::assertSame(ErrorKind::InvalidRequest, $this->refusal(fn() => $this->verify($body))->kind, $occurredAt);
        }
    }

    #[Test]
    public function recusa_corpo_assinado_fora_do_formato_do_evento(): void
    {
        $empty = json_encode([...self::decided(), 'data' => new \stdClass()], JSON_THROW_ON_ERROR);
        $objectId = json_encode([...self::decided(), 'id' => new \stdClass()], JSON_THROW_ON_ERROR);
        foreach ([$empty, $objectId, 'texto', '{não é json', '[]', '1', 'null', "\xff\xfe"] as $body) {
            self::assertSame(ErrorKind::InvalidRequest, $this->refusal(fn() => $this->verify($body))->kind);
        }
    }

    #[Test]
    public function recusa_motivo_sem_codigo_ou_com_descricao_fora_do_tipo_e_etapa_que_nao_e_texto(): void
    {
        $waitingData = static fn(array $reasons, array $steps = ['DOCUMENTS']): string => json_encode(
            [...self::decided(), 'event' => 'proposal.waiting_data', 'data' => ['status' => 'WAITING_DATA', 'reasons' => $reasons, 'steps' => $steps]],
            JSON_THROW_ON_ERROR,
        );
        $revoked = static fn(array $reasons): string => json_encode(
            [...self::decided(), 'event' => 'proposal.kyc_revoked', 'data' => ['reasons' => $reasons]],
            JSON_THROW_ON_ERROR,
        );
        $reasons = [['code' => '50', 'description' => null]];
        self::assertInstanceOf(CallbackProposalWaitingData::class, $this->verify($waitingData($reasons)));
        self::assertInstanceOf(CallbackProposalKycRevoked::class, $this->verify($revoked($reasons)));
        $badReasons = [
            null,
            '50',
            new \stdClass(),
            ['description' => 'Documento ilegível'],
            ['code' => 50, 'description' => 'Documento ilegível'],
            ['code' => null, 'description' => 'Documento ilegível'],
            ['code' => '50'],
            ['code' => '50', 'description' => 5],
        ];
        $malformed = [$waitingData([], [1]), $waitingData([], [null])];
        foreach ($badReasons as $reason) {
            $malformed = [...$malformed, $waitingData([$reason]), $revoked([$reason])];
        }
        foreach ($malformed as $body) {
            self::assertSame(ErrorKind::InvalidRequest, $this->refusal(fn() => $this->verify($body))->kind, $body);
        }
    }

    /** @return array<string, mixed> */
    private static function decided(): array
    {
        return [
            'id' => 'cb_1',
            'event' => 'proposal.decided',
            'occurredAt' => '2026-10-09T11:59:58.000Z',
            'attempt' => 1,
            'proposal' => FakeApi::summary(),
            'data' => ['status' => 'APPROVED'],
        ];
    }

    private function verify(string $body, ?string $timestamp = null, ?string $signature = null): object
    {
        $timestamp ??= (string) (self::NOW - 2);

        return Callbacks::verify(
            [
                'X-Callback-Timestamp' => $timestamp,
                'X-Callback-Signature' => $signature ?? Callbacks::sign(self::SECRET, $timestamp, $body),
            ],
            $body,
            self::SECRET,
            now: self::NOW,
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
