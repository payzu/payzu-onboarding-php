<?php

declare(strict_types=1);

namespace PayZu\Onboarding;

use PayZu\Onboarding\Generated\Model\ModelInterface;
use PayZu\Onboarding\Generated\ObjectSerializer;

/**
 * Os corpos no formato do contrato: um array com os nomes da API vira o modelo gerado, conferido antes de sair.
 *
 * @internal
 */
final class Contract
{
    /**
     * @template T of ModelInterface
     *
     * @param class-string<T> $type
     * @param T|array<string, mixed> $value
     *
     * @return T
     */
    public static function model(string $type, ModelInterface|array $value): ModelInterface
    {
        $stray = is_array($value) ? self::strayFieldsOf($type, $value) : [];
        if ($stray !== []) {
            throw new AccountOpeningException("Corpo fora do contrato: {$stray[0]}.", ErrorKind::InvalidRequest);
        }
        $model = is_array($value) ? self::deserialize($type, $value) : $value;
        if (!$model instanceof $type) {
            throw new AccountOpeningException('Corpo fora do contrato.', ErrorKind::InvalidRequest);
        }
        $problems = self::problemsOf($model);
        if ($problems !== []) {
            throw new AccountOpeningException("Corpo fora do contrato: {$problems[0]}.", ErrorKind::InvalidRequest);
        }

        return $model;
    }

    /**
     * O que falta ou sobra no modelo e nos modelos dentro dele, com o caminho de cada campo.
     *
     * @return list<string>
     */
    public static function problemsOf(ModelInterface $model, string $path = ''): array
    {
        $problems = array_map(static fn(mixed $problem): string => $path . (is_string($problem) ? $problem : ''), $model->listInvalidProperties());
        foreach ($model::getters() as $property => $getter) {
            $value = $model->{$getter}();
            foreach (is_array($value) ? $value : [$value] as $item) {
                if ($item instanceof ModelInterface) {
                    $problems = [...$problems, ...self::problemsOf($item, "{$path}{$property}.")];
                }
            }
        }

        return array_values($problems);
    }

    /**
     * Os campos do array que o modelo não conhece ou cujo valor não é do tipo declarado, com o caminho de cada um,
     * descendo nos modelos aninhados: o desserializador gerado descartaria o campo desconhecido em silêncio e
     * converteria o valor errado (`['x']` vira o texto `"Array"`, `true` vira `1`). Uma união (modelo com
     * discriminador) aceita as chaves de todas as variantes e não é varrida.
     *
     * @param class-string<ModelInterface> $type
     * @param array<mixed> $value
     *
     * @return list<string>
     */
    private static function strayFieldsOf(string $type, array $value, string $path = ''): array
    {
        if ($type::DISCRIMINATOR !== null) {
            return [];
        }
        $properties = array_flip($type::attributeMap());
        $types = $type::openAPITypes();
        $stray = [];
        foreach ($value as $key => $item) {
            $property = $properties[$key] ?? null;
            if ($property === null) {
                $stray[] = "campo desconhecido '{$path}{$key}'";
                continue;
            }
            $declared = $types[$property];
            if (!self::fits($declared, $item)) {
                $stray[] = "campo '{$path}{$key}' fora do tipo {$declared}";
                continue;
            }
            if (is_array($item)) {
                $stray = [...$stray, ...self::nestedStrayFieldsOf($declared, $item, "{$path}{$key}")];
            }
        }

        return $stray;
    }

    /**
     * Desce no modelo, em cada elemento da lista ou em cada valor do mapa, com o índice ou a chave no caminho.
     *
     * @param array<mixed> $item
     *
     * @return list<string>
     */
    private static function nestedStrayFieldsOf(string $declared, array $item, string $path): array
    {
        $element = self::elementOf($declared);
        $model = ltrim($element ?? $declared, '\\');
        if (!is_subclass_of($model, ModelInterface::class)) {
            return [];
        }
        $isList = str_ends_with($declared, '[]');
        $stray = [];
        foreach ($element === null ? ['' => $item] : $item as $key => $child) {
            $prefix = match (true) {
                $element === null => "{$path}.",
                $isList => "{$path}[{$key}].",
                default => "{$path}.{$key}.",
            };
            if (is_array($child)) {
                $stray = [...$stray, ...self::strayFieldsOf($model, $child, $prefix)];
            }
        }

        return $stray;
    }

    /** O tipo do elemento de uma lista (`x[]`) ou do valor de um mapa (`array<string,x>`); nulo nos demais. */
    private static function elementOf(string $declared): ?string
    {
        if (str_ends_with($declared, '[]')) {
            return substr($declared, 0, -2);
        }

        return preg_match('/^array<string,(.+)>$/', $declared, $match) === 1 ? $match[1] : null;
    }

    /** Elemento de lista e valor de mapa não são nulos, salvo em `mixed` e `object`. */
    private static function elementFits(string $element, mixed $child): bool
    {
        return $child === null ? in_array($element, ['mixed', 'object'], true) : self::fits($element, $child);
    }

    /** O valor cabe no tipo declarado; nulo fica para a conferência de obrigatórios do modelo. */
    private static function fits(string $declared, mixed $item): bool
    {
        if ($item === null) {
            return true;
        }
        $element = self::elementOf($declared);
        if ($element !== null) {
            $isList = str_ends_with($declared, '[]');

            return is_array($item) && (!$isList || array_is_list($item))
                && array_filter($item, static fn(mixed $child): bool => !self::elementFits($element, $child)) === [];
        }
        $name = ltrim($declared, '\\');

        return match ($name) {
            'string' => is_string($item),
            'int' => is_int($item),
            'float' => is_int($item) || is_float($item),
            'bool' => is_bool($item),
            'DateTime' => is_string($item) || $item instanceof \DateTimeInterface,
            default => !is_subclass_of($name, ModelInterface::class) || is_array($item) || $item instanceof $name,
        };
    }

    /** @param array<string, mixed> $value */
    private static function deserialize(string $type, array $value): mixed
    {
        try {
            $decoded = $value === [] ? new \stdClass() : json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);

            return ObjectSerializer::deserialize($decoded, $type);
        } catch (\Throwable $error) {
            throw new AccountOpeningException('Corpo fora do contrato.', ErrorKind::InvalidRequest, previous: $error);
        }
    }
}
