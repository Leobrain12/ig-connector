<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The login finished, but it does not say which single Instagram account to connect.
 * The message is shown to the person who is connecting the account.
 */
class InstagramAccountChoiceException extends RuntimeException
{
    public static function nothingShared(): self
    {
        return new self(
            'Meta не передала ни одного аккаунта Instagram. Подключите заново: выберите бизнес-портфолио, '
            .'которому принадлежит аккаунт, и отметьте профессиональный аккаунт Instagram.',
        );
    }

    /**
     * @param  list<array{id: string, username: string|null}>  $accounts
     */
    public static function severalShared(array $accounts): self
    {
        $names = array_map(
            fn (array $account): string => filled($account['username']) ? '@'.$account['username'] : $account['id'],
            $accounts,
        );

        return new self(
            'Доступ открыт сразу к нескольким аккаунтам Instagram ('.implode(', ', $names).'), '
            .'а открытая линия обслуживает один. Подключите заново и отметьте только нужный аккаунт.',
        );
    }
}
