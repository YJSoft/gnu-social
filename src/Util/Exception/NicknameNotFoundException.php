<?php

declare(strict_types = 1);

namespace App\Util\Exception;

use function App\Core\I18n\_m;

class NicknameNotFoundException extends NicknameException
{
    public function __construct(?string $msg = null)
    {
        parent::__construct(msg: $msg, code: 404);
    }

    protected function defaultMessage(): string
    {
        return _m('No user with that nickname was found.');
    }
}
