<?php

namespace App\Enums;

/**
 * Card 10.2: the client's own developer accounts we publish their app from. The client invites
 * YottoCode to each one ("I've invited YottoCode" on Setup, {store}_invited_at); staff confirm the
 * invite was accepted ({store}_invite_accepted_at) or send it back with a reason the client sees
 * ({store}_invite_problem). The App store accounts step of SetupChecklist is done when both are accepted.
 */
enum StoreAccount: string
{
    case Apple = 'apple';
    case Google = 'google';

    public function label(): string
    {
        return match ($this) {
            self::Apple => 'Apple Developer',
            self::Google => 'Google Play Console',
        };
    }

    /** Where the client sends the invite, and the role we need. */
    public function inviteHow(): string
    {
        return match ($this) {
            self::Apple => 'App Store Connect > Users and Access, role Admin',
            self::Google => 'Play Console > Users and permissions, Admin (all permissions)',
        };
    }

    /** The part of the developer accounts guide (Guide::DeveloperAccounts) that explains the invite. */
    public function guideSection(): string
    {
        return $this->value.'-invite';
    }

    public function invitedColumn(): string
    {
        return $this->value.'_invited_at';
    }

    public function acceptedColumn(): string
    {
        return $this->value.'_invite_accepted_at';
    }

    public function problemColumn(): string
    {
        return $this->value.'_invite_problem';
    }

    /** @return list<string> every client column behind the invites */
    public static function columns(): array
    {
        return array_merge(...array_map(
            fn (self $store): array => [$store->invitedColumn(), $store->acceptedColumn(), $store->problemColumn()],
            self::cases(),
        ));
    }
}
