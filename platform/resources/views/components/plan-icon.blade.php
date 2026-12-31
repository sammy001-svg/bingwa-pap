@props(['plan', 'icon' => null])
<span class="ico {{ $icon ? 'plus' : ($plan ? 'plan' : 'tokens') }}" aria-hidden="true"><x-icon :name="$icon ?? ($plan ? 'infinity' : 'ticket')"/></span>
