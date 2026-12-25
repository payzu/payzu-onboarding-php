# Changelog

## 0.4.0

### Novo

- O SDK sai no Packagist. Troque a instalação pelo GitHub por `composer require payzu/onboarding`.

### Correções

- `check_kind` da lista de autenticações faciais aceita nulo no tipo.

## 0.3.1

- Sem mudança nesta linguagem.

## 0.3.0

### Novo

- Autenticação facial avulsa, sem proposta. Os SDKs de servidor ganham `faceAuthentications` (`create`, `list` e `get`; `face_authentications` em Python e Ruby, `FaceAuthentications` em Go, `faceAuthentications()` em Java), sobre `POST` e `GET /v1/face/authentications` e `GET /v1/face/authentications/{id}`, com os escopos `face:write` e `face:read`. A `capture_url` abre no navegador, na página (`embed.origin`) ou no app (`embed.host = 'app'`).
- Callback `face_authentication.updated` nos tipos e nos verificadores de todas as linguagens. Ele traz `face_authentication` no lugar de `proposal`. A versão 0.2.0 recusa esse evento: atualize o SDK do servidor antes de usar a autenticação facial.
- Domínio próprio: `settings.domain`, `settings.updateDomain` e `settings.deleteDomain` (com o nome de cada linguagem) pedem, leem e removem o domínio em que os links saem. Os SDKs de página e de app abrem o link em qualquer domínio, sem opção nova.

### Mudanças incompatíveis

- `baseUrl` sai de `settings/embed` (leitura e gravação): o domínio dos links agora é pedido em `settings/domain`, que confere o DNS e emite o certificado. Mandar `baseUrl` responde `400`.

### Correções

- Os filtros de data da lista saem em ISO 8601 na consulta.
