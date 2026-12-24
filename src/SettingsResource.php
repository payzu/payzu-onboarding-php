<?php

declare(strict_types=1);

namespace PayZu\Onboarding;

use PayZu\Onboarding\Generated\Api\TenantSettingsApi;
use PayZu\Onboarding\Generated\Configuration;
use PayZu\Onboarding\Generated\Model\DomainSettings;
use PayZu\Onboarding\Generated\Model\EmbedSettings;
use PayZu\Onboarding\Generated\Model\UpdateEmbedSettingsRequest;
use PayZu\Onboarding\Generated\Model\UpdateTenantDomainRequest;

/**
 * A configuração do tenant: as páginas e os apps em que a jornada pode ser embutida (gravar troca a seção inteira) e o
 * domínio próprio em que os links abrem.
 */
final class SettingsResource extends Resource
{
    /** @param \Closure(): string $token */
    public function __construct(Configuration $config, \Closure $token, private readonly TenantSettingsApi $api)
    {
        parent::__construct($config, $token);
    }

    public function embed(): EmbedSettings
    {
        return $this->call(EmbedSettings::class, fn(): mixed => $this->api->getEmbedSettingsWithHttpInfo());
    }

    /** @param UpdateEmbedSettingsRequest|array<string, mixed> $request */
    public function updateEmbed(UpdateEmbedSettingsRequest|array $request): EmbedSettings
    {
        $body = Contract::model(UpdateEmbedSettingsRequest::class, $request);

        return $this->call(EmbedSettings::class, fn(): mixed => $this->api->updateEmbedSettingsWithHttpInfo($body));
    }

    /** O domínio em uso (`active`) e o que está em ativação (`pending`), com o registro de DNS a criar. */
    public function domain(): DomainSettings
    {
        return $this->call(DomainSettings::class, fn(): mixed => $this->api->getDomainSettingsWithHttpInfo());
    }

    /**
     * Pede um domínio. Com o CNAME criado, os links passam a sair nele sozinhos; repetir o pedido confere o registro
     * na hora.
     *
     * @param UpdateTenantDomainRequest|array<string, mixed> $request
     */
    public function updateDomain(UpdateTenantDomainRequest|array $request): DomainSettings
    {
        $body = Contract::model(UpdateTenantDomainRequest::class, $request);

        return $this->call(DomainSettings::class, fn(): mixed => $this->api->updateDomainSettingsWithHttpInfo($body));
    }

    /** Os próximos links voltam ao endereço padrão. Mantenha o CNAME enquanto houver link enviado no domínio. */
    public function deleteDomain(): void
    {
        $this->send(fn(): mixed => $this->api->deleteDomainSettingsWithHttpInfo());
    }
}
