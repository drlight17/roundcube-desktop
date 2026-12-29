<?php

namespace App\Exceptions;

use App\Models\Account;
use RuntimeException;

class MissingAccountPasswordException extends RuntimeException
{
    public function __construct(public readonly Account $account)
    {
        parent::__construct(__('app.error.password_missing', ['account' => $account->name]));
    }
}
