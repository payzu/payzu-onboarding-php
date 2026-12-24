<?php

declare(strict_types=1);

namespace PayZu\Onboarding;

use Google\Auth\ApplicationDefaultCredentials;

/**
 * O ID token da conta de serviço do processo, pela biblioteca oficial do Google (opcional, carregada só quando usada).
 *
 * @internal
 */
final class GoogleIdTokens
{
    /** @return \Closure(): string */
    public static function of(string $audience): \Closure
    {
        return static function () use ($audience): string {
            if (!class_exists(ApplicationDefaultCredentials::class)) {
                throw new AccountOpeningException(
                    'Adicione google/auth (composer require google/auth) para usar Auth::google().',
                    ErrorKind::Auth,
                );
            }
            try {
                $token = ApplicationDefaultCredentials::getIdTokenCredentials($audience)->fetchAuthToken();
            } catch (\Throwable $error) {
                throw self::unavailable($error);
            }
            $idToken = $token['id_token'] ?? null;
            if (!is_string($idToken) || $idToken === '') {
                throw self::unavailable(null);
            }

            return $idToken;
        };
    }

    private static function unavailable(?\Throwable $cause): AccountOpeningException
    {
        return new AccountOpeningException(
            'Não foi possível obter o ID token da conta de serviço: rode com credenciais do Google.',
            ErrorKind::Auth,
            previous: $cause,
        );
    }
}
