<?php

declare(strict_types=1);

namespace PayZu\Onboarding;

/** De onde veio a recusa: decida por ela e, nas recusas da API, pelo `errorCode`. */
enum ErrorKind: string
{
    case Api = 'api';
    case Auth = 'auth';
    case Network = 'network';
    case InvalidRequest = 'invalid_request';
}
