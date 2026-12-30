<?php

namespace App\Support;

use Illuminate\Http\Request;

/** The Onfon account form: the installer, the control room and a shop all use the same one. */
final class SmsForm
{
    /** Never put back into the form or shown again. */
    public const SECRETS = ['api_key', 'access_key'];

    /**
     * A key left empty keeps its saved value, but only for the same client ID: keys must never go to another account.
     *
     * @param  ?array<string, mixed>  $saved
     * @return array{client_id: string, key: string, access_key: string, sender: string}
     */
    public static function read(Request $request, ?array $saved): array
    {
        $kept = ! empty($saved['key']) && $saved['client_id'] === $request->input('client_id') ? $saved : null;
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:200'],
            'api_key' => [$kept ? 'nullable' : 'required', 'string', 'max:200'],
            'access_key' => ['nullable', 'string', 'max:200'],
            'sender' => ['required', 'string', 'max:11'],
        ], ['api_key.required' => 'Enter the API key of this Onfon account.'], ['client_id' => 'client ID', 'sender' => 'sender ID']);

        return [
            'client_id' => $data['client_id'],
            'key' => $data['api_key'] ?? $kept['key'],
            'access_key' => $data['access_key'] ?? $kept['access_key'] ?? '',
            'sender' => $data['sender'],
        ];
    }
}
