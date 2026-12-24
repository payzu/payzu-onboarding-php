<?php

declare(strict_types=1);

namespace PayZu\Onboarding\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/** A API de mentira: responde pela função `respond` (status e corpo, ou o erro de rede) e guarda cada pedido. */
final class FakeApi
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var \Closure(RequestInterface): (array{0: int, 1: mixed}|\Throwable) */
    public \Closure $respond;

    public function __construct()
    {
        $this->respond = static fn(RequestInterface $request): array => [200, new \stdClass()];
    }

    public function client(): Client
    {
        $stack = HandlerStack::create(function (RequestInterface $request): PromiseInterface {
            $this->requests[] = $request;
            $answer = ($this->respond)($request);
            if ($answer instanceof \Throwable) {
                return Create::rejectionFor($answer);
            }
            [$status, $body] = $answer;

            return Create::promiseFor(new Response(
                $status,
                ['content-type' => $status >= 400 ? 'application/problem+json' : 'application/json'],
                $status === 204 ? '' : json_encode($body, JSON_THROW_ON_ERROR),
            ));
        });

        return new Client(['handler' => $stack]);
    }

    /** @return list<string> */
    public function calls(): array
    {
        return array_map(
            static fn(RequestInterface $request): string => $request->getMethod() . ' ' . $request->getRequestTarget(),
            $this->requests,
        );
    }

    /** @return array<string, mixed> */
    public function body(int $index): array
    {
        $decoded = json_decode((string) $this->requests[$index]->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    /** @return array<string, mixed> */
    public static function tokenAnswer(string $token = 'api-token', int|float|null $expiresIn = 900): array
    {
        $answer = [
            'access_token' => $token,
            'issued_token_type' => 'urn:ietf:params:oauth:token-type:access_token',
            'token_type' => 'Bearer',
            'scope' => 'proposals:read proposals:write',
        ];

        return $expiresIn === null ? $answer : [...$answer, 'expires_in' => $expiresIn];
    }

    /** @return array<string, mixed> */
    public static function summary(): array
    {
        return [
            'id' => 'prop_1',
            'clientCode' => 'erp:1',
            'type' => 'COMPANY',
            'taxId' => '12345678000195',
            'contact' => '5511999990000',
            'status' => 'IN_ANALYSIS',
            'delivery' => 'LINK',
            'expiresAt' => '2026-10-23T18:40:12.000Z',
            'submittedAt' => '2026-10-16T18:51:03.000Z',
            'decidedAt' => null,
            'version' => 3,
            'createdAt' => '2026-10-16T18:40:12.000Z',
            'updatedAt' => '2026-10-16T18:52:41.000Z',
        ];
    }

    /** @return array<string, mixed> */
    public static function face(): array
    {
        return [
            'id' => 'face_1',
            'external_id' => 'login-1',
            'status' => 'approved',
            'tax_id' => '52998224725',
            'rejection_reason' => null,
            'finished_at' => '2026-12-16T14:02:41.000Z',
        ];
    }

    /** @return array<string, mixed> */
    public static function detail(): array
    {
        return [...self::summary(), 'metadata' => null, 'contactVerifiedAt' => null, 'steps' => [], 'documents' => []];
    }

    /** @return array<string, mixed> */
    public static function journey(): array
    {
        return [
            'proposalId' => 'prop_1',
            'status' => 'IN_PROGRESS',
            'currentStep' => 'MEMBERS',
            'steps' => [[
                'step' => 'MEMBERS',
                'type' => 'MEMBERS',
                'position' => 3,
                'status' => 'IN_PROGRESS',
                'startedAt' => '2026-10-16T18:52:41.000Z',
                'completedAt' => null,
            ]],
        ];
    }
}
