<?php

declare(strict_types=1);

namespace PayZu\Onboarding;

use PayZu\Onboarding\Generated\Api\FaceAuthenticationsApi;
use PayZu\Onboarding\Generated\Configuration;
use PayZu\Onboarding\Generated\Model\CreateFaceAuthenticationRequest;
use PayZu\Onboarding\Generated\Model\FaceAuthentication;
use PayZu\Onboarding\Generated\Model\FaceAuthenticationCreated;
use PayZu\Onboarding\Generated\Model\FaceAuthenticationPage;

/** Autenticação facial avulsa: um CPF conferido pela face, sem proposta. */
final class FaceAuthenticationsResource extends Resource
{
    /** @param \Closure(): string $token */
    public function __construct(Configuration $config, \Closure $token, private readonly FaceAuthenticationsApi $api)
    {
        parent::__construct($config, $token);
    }

    /**
     * Idempotente por `external_id`: com a tentativa aberta, o mesmo corpo a devolve com `capture_url` nova (a anterior
     * deixa de abrir); outro corpo, ou tentativa encerrada, é recusado. Abra a `capture_url` na sua página ou no seu
     * app.
     *
     * @param CreateFaceAuthenticationRequest|array<string, mixed> $request
     */
    public function create(CreateFaceAuthenticationRequest|array $request): FaceAuthenticationCreated
    {
        $body = Contract::model(CreateFaceAuthenticationRequest::class, $request);

        return $this->call(
            FaceAuthenticationCreated::class,
            fn(): mixed => $this->api->createFaceAuthenticationWithHttpInfo($body),
        );
    }

    /** Todas as tentativas, mais novas primeiro. */
    public function list(
        ?string $status = null,
        ?string $taxId = null,
        ?string $companyTaxId = null,
        ?\DateTimeInterface $createdFrom = null,
        ?\DateTimeInterface $createdTo = null,
        ?int $limit = null,
        ?string $cursor = null,
    ): FaceAuthenticationPage {
        $from = $createdFrom === null ? null : \DateTime::createFromInterface($createdFrom);
        $to = $createdTo === null ? null : \DateTime::createFromInterface($createdTo);
        $arguments = [$status, $taxId, $companyTaxId, $from, $to, $cursor, $limit];
        self::checked(fn(): mixed => $this->api->listFaceAuthenticationsRequest(...$arguments));

        return $this->call(
            FaceAuthenticationPage::class,
            fn(): mixed => $this->api->listFaceAuthenticationsWithHttpInfo(...$arguments),
        );
    }

    public function get(string $authenticationId): FaceAuthentication
    {
        return $this->call(
            FaceAuthentication::class,
            fn(): mixed => $this->api->getFaceAuthenticationWithHttpInfo($authenticationId),
        );
    }
}
