<?php

declare(strict_types=1);

namespace PayZu\Onboarding;

use PayZu\Onboarding\Generated\Api\ProposalsApi;
use PayZu\Onboarding\Generated\Configuration;
use PayZu\Onboarding\Generated\Model\CreateProposalRequest;
use PayZu\Onboarding\Generated\Model\IssueLinkRequest;
use PayZu\Onboarding\Generated\Model\LookupProposalRequest;
use PayZu\Onboarding\Generated\Model\ProposalActionRequest;
use PayZu\Onboarding\Generated\Model\ProposalCreated;
use PayZu\Onboarding\Generated\Model\ProposalDetail;
use PayZu\Onboarding\Generated\Model\ProposalFiles;
use PayZu\Onboarding\Generated\Model\ProposalJourney;
use PayZu\Onboarding\Generated\Model\ProposalLinkIssued;
use PayZu\Onboarding\Generated\Model\ProposalPage;
use PayZu\Onboarding\Generated\Model\ProposalSummary;

/** Propostas: criar, acompanhar, emitir links e cancelar. */
final class ProposalsResource extends Resource
{
    /** @param \Closure(): string $token */
    public function __construct(Configuration $config, \Closure $token, private readonly ProposalsApi $api)
    {
        parent::__construct($config, $token);
    }

    /**
     * Idempotente por `clientCode`: o mesmo corpo devolve a existente (sem link); outro corpo é recusado. Com `embed`,
     * a jornada é embutida e o link vem em `embedUrl`; sem ele, em `journeyUrl`.
     *
     * @param CreateProposalRequest|array<string, mixed> $request
     */
    public function create(CreateProposalRequest|array $request): ProposalCreated
    {
        $body = Contract::model(CreateProposalRequest::class, $request);

        return $this->call(ProposalCreated::class, fn(): mixed => $this->api->createProposalWithHttpInfo($body));
    }

    /**
     * Todas as propostas, mais novas primeiro; `status` filtra por um ou vários.
     *
     * @param list<string>|null $status
     */
    public function list(?array $status = null, ?int $limit = null, ?string $cursor = null): ProposalPage
    {
        $arguments = [$limit, $cursor, $status];
        self::checked(fn(): mixed => $this->api->listProposalsRequest(...$arguments));

        return $this->call(ProposalPage::class, fn(): mixed => $this->api->listProposalsWithHttpInfo(...$arguments));
    }

    /**
     * Use `get(id: $id)` ou `get(clientCode: $code)` para consultar uma proposta específica.
     * `get(taxId: $document)` envia o CPF ou CNPJ no corpo do POST e devolve a proposta mais recente do titular.
     */
    public function get(?string $id = null, ?string $clientCode = null, ?string $taxId = null): ProposalDetail
    {
        $given = array_values(array_filter([$id, $clientCode, $taxId], static fn(?string $value): bool => $value !== null));
        if (count($given) !== 1 || trim($given[0]) === '') {
            throw new AccountOpeningException('Informe só um entre id, clientCode e taxId.', ErrorKind::InvalidRequest);
        }
        if ($taxId !== null) {
            $body = new LookupProposalRequest();
            self::checked(static fn(): mixed => $body->setTaxId($taxId));

            return $this->call(ProposalDetail::class, fn(): mixed => $this->api->lookupProposalWithHttpInfo($body));
        }
        self::checked(fn(): mixed => $this->api->getProposalRequest($id, $clientCode));

        return $this->call(
            ProposalDetail::class,
            fn(): mixed => $this->api->getProposalWithHttpInfo($id, $clientCode),
        );
    }

    public function journey(string $proposalId): ProposalJourney
    {
        return $this->call(ProposalJourney::class, fn(): mixed => $this->api->getProposalJourneyWithHttpInfo($proposalId));
    }

    public function files(string $proposalId): ProposalFiles
    {
        return $this->call(ProposalFiles::class, fn(): mixed => $this->api->listProposalFilesWithHttpInfo($proposalId));
    }

    /**
     * Troca o link da jornada (o anterior para de abrir) sem mensagem ao titular. Na jornada embutida, `embed` muda o
     * destino para outra página ou app cadastrado.
     *
     * @param IssueLinkRequest|array<string, mixed> $request
     */
    public function issueLink(string $proposalId, IssueLinkRequest|array $request = []): ProposalLinkIssued
    {
        $body = Contract::model(IssueLinkRequest::class, $request);

        return $this->call(
            ProposalLinkIssued::class,
            fn(): mixed => $this->api->issueProposalLinkWithHttpInfo($proposalId, $body),
        );
    }

    /** @param ProposalActionRequest|array<string, mixed> $request */
    public function cancel(string $proposalId, ProposalActionRequest|array $request): ProposalSummary
    {
        $body = Contract::model(ProposalActionRequest::class, $request);

        return $this->call(ProposalSummary::class, fn(): mixed => $this->api->cancelProposalWithHttpInfo($proposalId, $body));
    }
}
