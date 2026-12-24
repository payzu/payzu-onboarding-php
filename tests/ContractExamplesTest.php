<?php

declare(strict_types=1);

namespace PayZu\Onboarding\Tests;

use PayZu\Onboarding\Contract;
use PayZu\Onboarding\Generated\Model\ModelInterface;
use PayZu\Onboarding\Generated\ObjectSerializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ContractExamplesTest extends TestCase
{
    private const CONTRACT = __DIR__ . '/../openapi.json';

    /** @return \Generator<string, array{0: string, 1: \stdClass}> */
    public static function examples(): \Generator
    {
        $contract = json_decode((string) file_get_contents(self::CONTRACT), false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $contract);
        foreach ((array) $contract->paths as $operations) {
            foreach ((array) $operations as $operation) {
                if (!$operation instanceof \stdClass || !isset($operation->responses)) {
                    continue;
                }
                foreach ((array) $operation->responses as $status => $response) {
                    $content = $response->content->{'application/json'} ?? null;
                    if (!str_starts_with((string) $status, '2') || !isset($content->schema->{'$ref'}, $content->example)) {
                        continue;
                    }
                    $class = 'PayZu\\Onboarding\\Generated\\Model\\' . basename((string) $content->schema->{'$ref'});
                    if ($content->example instanceof \stdClass) {
                        yield "{$operation->operationId} {$status}" => [$class, $content->example];
                    }
                }
            }
        }
    }

    #[Test]
    public function o_contrato_tem_exemplos_de_resposta(): void
    {
        self::assertNotEmpty(iterator_to_array(self::examples()));
    }

    #[Test]
    #[DataProvider('examples')]
    public function exemplo_de_resposta_do_contrato_passa_na_conferencia_do_sdk(string $class, \stdClass $example): void
    {
        self::assertTrue(is_subclass_of($class, ModelInterface::class), "esquema sem modelo gerado: {$class}");
        $model = ObjectSerializer::deserialize($example, $class);
        self::assertInstanceOf($class, $model);
        self::assertSame([], Contract::problemsOf($model));
    }
}
