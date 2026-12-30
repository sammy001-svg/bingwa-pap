@use('App\Support\{Contact, SellerApp}')
{{-- The one place that knows whether there is an app to download. --}}
@if (SellerApp::ready())<p><a class="btn" href="{{ SellerApp::link() }}" download="PapSeller.apk"><x-icon name="save"/>Download Pap Seller</a></p><p class="s">Android 7 or newer, {{ SellerApp::facts() }}. Download it only from this website. Never install a copy that somebody sends you.</p>
@elseif (SellerApp::practice())<p><a class="btn" href="{{ route('app.practice') }}"><x-icon name="save"/>Download the practice app</a></p><p class="note">Practice only. It uses a made-up menu and never dials Safaricom. In the app, type this website address: <b>{{ url('/') }}</b></p>
@else<p class="note">The app is not ready to download yet.@if ($ask = Contact::whatsapp('Please tell me when the Pap Seller app is ready')) <a href="{{ $ask }}" target="_blank" rel="noopener">Ask us on WhatsApp</a>@endif</p>@endif
