# PayZu Onboarding para PHP

No servidor, use PHP 8.1 ou superior com as extensões `curl`, `json` e `mbstring` para criar propostas de abertura de conta, iniciar autenticações faciais, acompanhar a análise e verificar callbacks. Você pode entregar a jornada por link ou abrir o cadastro dentro do seu site ou app.

IA: leia o [AGENTS.md](AGENTS.md).

## Instalação

Na pasta que contém o `composer.json` do seu projeto, cadastre o repositório público da PayZu e instale o SDK pela tag.

```sh
composer config repositories.payzu-onboarding vcs https://github.com/payzu/payzu-onboarding-php.git
composer require payzu/onboarding:0.3.1
```

## Consultar uma proposta

No servidor, configure `PAYZU_ONBOARDING_TOKEN` com o token de acesso, `PAYZU_ONBOARDING_AUDIENCE` com o identificador da sua organização e `PAYZU_PROPOSAL_ID` com o ID devolvido ao criar a proposta.

Salve este exemplo como `consulta.php` ao lado do `composer.json` e rode `php consulta.php` para ver o status da proposta.

```php
<?php

use PayZu\Onboarding\AccountOpening;
use PayZu\Onboarding\Auth;

require __DIR__ . '/vendor/autoload.php';

$api = new AccountOpening(
    'https://api.abrirconta.payzu.com.br',
    (string) getenv('PAYZU_ONBOARDING_AUDIENCE'),
    Auth::staticToken((string) getenv('PAYZU_ONBOARDING_TOKEN')),
);

$proposal = $api->proposals->get(id: (string) getenv('PAYZU_PROPOSAL_ID'));
echo $proposal->getStatus(), PHP_EOL;
```

Escolha um argumento nomeado por consulta. Cada chamada devolve uma única `ProposalDetail`.

| O que você tem                    | Chamada                                   | Como o SDK consulta                                                                                        |
| --------------------------------- | ----------------------------------------- | ---------------------------------------------------------------------------------------------------------- |
| ID da proposta                    | `$api->proposals->get(id: $id)`           | `GET /v1/proposals/lookup?id=...`                                                                          |
| Código enviado na criação         | `$api->proposals->get(clientCode: $code)` | `GET /v1/proposals/lookup?clientCode=...`                                                                  |
| CPF ou CNPJ, com ou sem pontuação | `$api->proposals->get(taxId: $document)`  | Envia apenas `taxId` no corpo de `POST /v1/proposals/lookup` e devolve a proposta mais recente do titular. |

O SDK recusa a consulta com `ErrorKind::InvalidRequest` se faltar o identificador, se ele estiver em branco ou se você informar mais de um. Se a busca não encontrar a proposta, trate `AccountOpeningException` com `status` 404 e `errorCode` igual a `proposal_not_found`.

## Criar e listar propostas

Reutilize o cliente `$api` do exemplo anterior. Passe os campos em um array com os nomes da API ou em um modelo de `PayZu\Onboarding\Generated\Model`.

```php
$created = $api->proposals->create([
    'clientCode' => 'conta:42:1',
    'type' => 'COMPANY',
    'taxId' => '12345678000195',
    'contact' => '5511999990000',
]);

$statuses = ['IN_ANALYSIS', 'WAITING_DATA'];
$page = $api->proposals->list(status: $statuses, limit: 20);
if ($page->getNextCursor() !== null) {
    $next = $api->proposals->list(status: $statuses, limit: 20, cursor: $page->getNextCursor());
}
```

Guarde `$created->getId()` para acompanhar esta tentativa. Escolha um `clientCode` único por tentativa e sem dados pessoais, pois o código pode aparecer na URL de consulta. Repetir o mesmo corpo com esse código devolve a proposta existente sem o link. Mudar os dados e manter o código gera `409 client_code_conflict`.

Na primeira criação, entregue `$created->getJourneyUrl()` ao titular. Evite registrar o link em logs. Se precisar de outro, use `$api->proposals->issueLink($created->getId())`. O link anterior deixa de funcionar.

A lista começa pelas propostas mais recentes. Para filtrar, passe um ou mais status. Preserve os filtros ao avançar com `getNextCursor()` e pare quando ele for nulo.

O SDK valida o corpo do pedido antes de enviar e devolve respostas tipadas. Se a API devolver um valor de enum que o SDK ainda não conhece, você o recebe como texto.

| Recurso               | Métodos                                                            |
| --------------------- | ------------------------------------------------------------------ |
| `proposals`           | `create`, `list`, `get`, `journey`, `files`, `issueLink`, `cancel` |
| `faceAuthentications` | `create`, `list`, `get`                                            |
| `settings`            | `embed`, `updateEmbed`, `domain`, `updateDomain`, `deleteDomain`   |

## Jornada embutida

Com `embed`, a jornada aparece dentro da sua página (iframe) ou do seu app (WebView) e o serviço nunca manda link ao titular. A resposta traz `delivery = EMBEDDED` e `embedUrl`. Sem `embed`, a resposta traz `delivery = LINK` e `journeyUrl`.

Cadastre as origens do site e os endereços de retorno do app com uma conta autorizada para `settings:read` e `settings:write`. A atualização substitui as duas listas. Leia os destinos atuais e acrescente os novos sem duplicar entradas.

```php
$atual = $api->settings->embed();
$origens = [...$atual->getAllowedOrigins(), 'https://app.suaempresa.com.br'];
$retornos = [...$atual->getReturnUrls(), 'suaempresa://abertura'];
$api->settings->updateEmbed([
    'allowedOrigins' => array_values(array_unique($origens)),
    'returnUrls' => array_values(array_unique($retornos)),
]);

$embedded = $api->proposals->create([
    'clientCode' => 'conta:42:2',
    'type' => 'COMPANY',
    'taxId' => '12345678000195',
    'contact' => '5511999990000',
    'embed' => ['origin' => 'https://app.suaempresa.com.br'], // ou ['host' => 'app', 'returnUrl' => 'suaempresa://abertura']
]);
// Entregue $embedded->getEmbedUrl() à página ou ao app somente na primeira criação.
```

`embed.origin` precisa estar em `allowedOrigins`. Se informar `embed.returnUrl`, cadastre o endereço em `returnUrls`. Com `host: app` sem `returnUrl`, o app dispensa esse cadastro. O modo fica fixado na criação, e `issueLink($id, ['embed' => ...])` emite um link novo (o anterior deixa de abrir) e pode trocar o destino. A página e o app abrem a `embedUrl` com `@payzu/onboarding-web` e `@payzu/onboarding-react-native`.

## Autenticação facial

Confira pela face a identidade de quem já é seu cliente, sem criar proposta. A credencial precisa do escopo `face:write` para iniciar e de `face:read` para consultar.

```php
$face = $api->faceAuthentications->create([
    'external_id' => 'login:8842',
    'tax_id' => '52998224725',
    'embed' => ['origin' => 'https://app.suaempresa.com.br'],
]);
$link = $face->getCaptureUrl();
```

Entregue a `capture_url` pela sessão autenticada do cliente e mantenha o link fora de logs. Ele vale até `expires_at`. Na página, abra com `mountFaceVerification`, de `@payzu/onboarding-web`. No app, com `FaceVerificationView`, dos SDKs de React Native, iOS e Android.

| Onde a captura abre               | O que enviar                                                                                                 |
| --------------------------------- | ------------------------------------------------------------------------------------------------------------ |
| Por link, no navegador do cliente | Nada em `embed`.                                                                                             |
| Dentro do seu app                 | `embed.host` igual a `app` e, para mostrar **Voltar ao app**, `embed.return_url` cadastrada em `returnUrls`. |
| Dentro da sua página              | `embed.origin` com uma origem cadastrada em `allowedOrigins`.                                                |

- Escolha um `external_id` por tentativa. Enquanto ela está aberta, repetir o mesmo corpo devolve uma `capture_url` nova, e a anterior deixa de abrir. Mudar os dados ou repetir uma tentativa encerrada gera `409 face_authentication_conflict`.
- Com `company_tax_id`, a tentativa só é aprovada se a pessoa for sócia ou administradora da empresa.
- O resultado chega no callback `face_authentication.updated`, que traz `face_authentication` no lugar de `proposal`. Você também pode consultar com `$api->faceAuthentications->get($face->getId())`. O `status` termina em `approved`, `rejected`, `expired` ou `canceled`. A tela fechada, por si só, não confirma a aprovação.

## Domínio próprio

Os links da abertura de conta e da autenticação facial podem sair no endereço da sua empresa. Peça um subdomínio seu com uma conta autorizada para `settings:write` e crie no DNS o CNAME que a resposta traz, sem proxy nem CDN na frente.

```php
$settings = $api->settings->updateDomain(['host' => 'conta.suaempresa.com.br']);
$record = $settings->getPending()->getRecord(); // getType(), getName() e getValue()
```

O serviço confere o registro, emite o certificado e passa a gerar os links nesse domínio. Você não muda nada na criação, na página nem no app. Até lá, os links saem no endereço em uso. `$api->settings->domain()` mostra o domínio ativo, o que está em ativação e, em `pending.problem`, o que falta. Mantenha o CNAME enquanto houver link enviado. Para voltar ao endereço padrão, use `$api->settings->deleteDomain()`.

## Autenticação

Mantenha as credenciais no servidor. No parâmetro `audience` de `AccountOpening`, informe o ID da organização para a qual a PayZu autorizou a conta de serviço.

Se usar `Auth::google()`, rode `composer require google/auth`. Para `Auth::idToken($token)`, solicite ao Google um ID token com `aud` igual a `https://api.abrirconta.payzu.com.br`, sem barra final.

| `auth`                      | Quando                                                                                                    |
| --------------------------- | --------------------------------------------------------------------------------------------------------- |
| `Auth::google()`            | O processo roda com a conta de serviço (Application Default Credentials: Google Cloud ou `gcloud` local). |
| `Auth::idToken($token)`     | Você já tem um ID token Google (ou uma função que devolve um).                                            |
| `Auth::staticToken($token)` | Você já tem um token da própria API.                                                                      |

O ID token é trocado pelo token da API (RFC 8693) e guardado até um minuto antes de vencer. `scopes:` limita os escopos pedidos. `http:` aceita um cliente Guzzle próprio (proxy, testes).

## Erros

Toda recusa é `AccountOpeningException` com `kind` (`ErrorKind::Api`, `Auth`, `Network`, `InvalidRequest`), `status`, `errorCode` (estável: decida por ele), `requestId` e `problem` (o corpo como a API mandou).

```php
use PayZu\Onboarding\AccountOpeningException;

try {
    $api->proposals->issueLink($proposalId);
} catch (AccountOpeningException $error) {
    if ($error->errorCode !== 'proposal_expired') {
        throw $error;
    }
    createNewProposal();
}
```

## Callbacks

Verifique sobre o corpo cru, antes de qualquer parse. O retorno já vem no modelo do evento:

```php
use PayZu\Onboarding\Callbacks;
use PayZu\Onboarding\Generated\Model\CallbackProposalDecided;

$event = Callbacks::verify(getallheaders(), file_get_contents('php://input'), getenv('PAYZU_CALLBACK_SECRET'));
if ($event instanceof CallbackProposalDecided) {
    decide($event->getProposal()->getId(), $event->getData()->getStatus());
}
```

Eventos novos podem chegar a qualquer momento: o que esta versão não conhece volta como `UnknownCallback` (assinatura e envelope conferidos, `event` como chegou e `data` num array sem tipo); ignore os que não conhece e responda 2xx. Assinatura que não confere, timestamp com mais de 5 minutos (`toleranceSeconds:` ajusta) e evento conhecido com corpo fora do formato dele são recusados com `ErrorKind::InvalidRequest`. A mesma entrega pode chegar mais de uma vez: decida pelo `getId()` do evento.

## Desenvolvimento

```sh
composer install
composer lint && composer analyse && composer test
```

`generated/` sai do contrato e nunca é editado à mão.
