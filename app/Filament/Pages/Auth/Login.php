<?php

namespace App\Filament\Pages\Auth;

use App\Support\PhoneNumber;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use SensitiveParameter;

/**
 * F185 (owner, 11 Dec): the team logs in with their phone number or their email —
 * so a trainee can be logged in quickly (staging: 0130000000x admin, 0160000000x
 * Operation Head, 0150000000x Customer Experience).
 */
class Login extends BaseLogin
{
    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')
            ->label('ফোন নম্বর বা ইমেইল')
            ->required()
            ->autocomplete('username')
            ->autofocus();
    }

    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        $login = trim((string) $data['email']);
        $phone = str_contains($login, '@') ? null : PhoneNumber::normalize($login);

        return $phone
            ? ['phone' => $phone, 'password' => $data['password']]
            : ['email' => mb_strtolower($login), 'password' => $data['password']];
    }
}
