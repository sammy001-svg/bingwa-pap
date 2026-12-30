{{-- needs: $account (the saved details, or null). Saved keys are never put on the page. --}}
@php($kept = ! empty($account['key']))
<label>Client ID<input name="client_id" id="client_id" maxlength="200" value="{{ old('client_id', $account['client_id'] ?? '') }}" spellcheck="false" autocapitalize="none" required></label>
<label>API key<input name="api_key" id="api_key" type="password" maxlength="200" autocomplete="new-password" placeholder="{{ $kept ? 'Saved. Leave empty to keep it' : '' }}" data-peek @required(! $kept)></label>
<label>Access key (if you got one)<input name="access_key" id="access_key" type="password" maxlength="200" autocomplete="new-password" placeholder="{{ empty($account['access_key']) ? 'Leave empty if you have none' : 'Saved. Leave empty to keep it' }}" data-peek></label>
<label>Sender ID<input name="sender" id="sender" maxlength="11" value="{{ old('sender', $account['sender'] ?? '') }}" placeholder="Exactly as approved" spellcheck="false" required></label>
