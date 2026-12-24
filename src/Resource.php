<?php

declare(strict_types=1);

namespace PayZu\Onboarding;

use PayZu\Onboarding\Generated\ApiException;
use PayZu\Onboarding\Generated\Configuration;
use PayZu\Onboarding\Generated\Model\ModelInterface;
use PayZu\Onboarding\Generated\ObjectSerializer;

/** O que os recursos têm em comum: o token em cada chamada e toda recusa como `AccountOpeningException`. */
abstract class Resource
{
    /** @param \Closure(): string $token */
    public function __construct(
        private readonly Configuration $config,
        private readonly \Closure $token,
    ) {}

    /**
     * Chama a variante `WithHttpInfo` da operação gerada e entrega a resposta de sucesso no tipo dela: recusa da API
     * (Problem Details), da rede ou resposta fora do contrato viram `AccountOpeningException`. Argumento fora do
     * contrato é recusado antes, por `checked`, então o que escapa daqui veio da leitura da resposta.
     *
     * @template T of object
     *
     * @param class-string<T> $type
     * @param \Closure(): mixed $operation
     *
     * @return T
     */
    protected function call(string $type, \Closure $operation): object
    {
        [$data, $status] = $this->send($operation);
        if (!$data instanceof $type || ($data instanceof ModelInterface && Contract::problemsOf($data) !== [])) {
            throw new AccountOpeningException('A resposta da API está fora do contrato.', ErrorKind::Api, $status);
        }

        return $data;
    }

    /**
     * A chamada e as recusas dela, sem olhar o corpo: é o que basta à operação que responde 204.
     *
     * @param \Closure(): mixed $operation
     *
     * @return array{mixed, int}
     */
    protected function send(\Closure $operation): array
    {
        $this->config->setAccessToken(($this->token)());
        try {
            $result = $operation();
        } catch (ApiException $error) {
            $body = $error->getResponseBody();
            if ($error->getCode() === 0 && $body === null) {
                throw new AccountOpeningException('A chamada não chegou à API.', ErrorKind::Network, previous: $error);
            }

            throw AccountOpeningException::fromProblem($error->getCode(), self::jsonOf($body), $error);
        } catch (AccountOpeningException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new AccountOpeningException('A resposta da API está fora do contrato.', ErrorKind::Api, previous: $error);
        }
        $data = is_array($result) ? ($result[0] ?? null) : null;
        $status = is_array($result) ? ($result[1] ?? null) : null;
        if (!is_int($status) || $status < 200 || $status > 299) {
            throw AccountOpeningException::fromProblem(is_int($status) ? $status : 0, self::jsonOf($data));
        }

        return [$data, $status];
    }

    /**
     * Monta o pedido sem enviar: o que a operação gerada confere nos argumentos (limites da listagem, por exemplo)
     * vira recusa do pedido, e não da resposta.
     *
     * @param \Closure(): mixed $build
     */
    protected static function checked(\Closure $build): void
    {
        try {
            $build();
        } catch (\InvalidArgumentException $error) {
            throw new AccountOpeningException(
                "Argumento fora do contrato: {$error->getMessage()}",
                ErrorKind::InvalidRequest,
                previous: $error,
            );
        }
    }

    private static function jsonOf(mixed $body): ?string
    {
        if ($body === null || is_string($body)) {
            return $body;
        }
        $json = json_encode(ObjectSerializer::sanitizeForSerialization($body));

        return $json === false ? null : $json;
    }
}
