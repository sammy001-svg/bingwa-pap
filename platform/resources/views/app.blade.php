@extends('layouts.app')
@use('App\Support\{SellerApp, Seo}')
@php($seo = [
    'title' => 'Pap Seller app for Bingwa Sokoni agents',
    'about' => 'Get Pap Seller for Android. It reads each M-Pesa payment on your phone and sends the right bundle from your own Bingwa Sokoni line, by itself.',
    'path' => route('app', absolute: false),
    'image' => 'share-app',
    'alt' => 'The Pap Seller app on a phone, waiting for payments',
    'data' => ['@type' => 'MobileApplication', 'name' => 'Pap Seller', 'operatingSystem' => 'Android 7.0 or newer', 'applicationCategory' => 'BusinessApplication', 'url' => Seo::link(route('app', absolute: false)), 'image' => Seo::link('img/share-app.png'), 'publisher' => Seo::us(), 'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'KES']] + (SellerApp::ready() ? ['downloadUrl' => Seo::link('files/PapSeller.apk')] : []),
])
@section('content')
<div class="band"><div class="in getapp"><div class="st"><h1>Pap Seller</h1><p style="font-size:19px">The Android app for agents. It stays on the phone with your Bingwa Sokoni line and sends each bundle by itself after the customer pays.</p>
@include('partials.get-app')
<p><a href="{{ route('guide') }}">How it works guide (PDF)</a></p><p class="s">Only paying for a bundle? You do not need an app.</p></div>
<img class="handset" src="{{ asset('img/example-app.webp') }}" width="540" height="1170" loading="lazy" alt="Example of the Pap Seller app while it is selling, with today's payments, delivered bundles and problems">
<div class="card"><h2 style="font-size:26px">Install it in 5 steps</h2>
<details open><summary>1. Download and open the file</summary><p>Use the phone that has your Bingwa Sokoni line. If Android asks, allow your browser to install apps, then tap <b>Install</b>. Android shows a warning because the app does not come from the Play Store.</p></details>
<details><summary>2. Pair it with your shop</summary><p>Sign in to your shop, open <b>Phones</b> and get a pairing code. Type it in the app.</p></details>
<details><summary>3. Clear the list of things to fix</summary><p>The app shows a button beside each one. Allow SMS and phone access, and unrestricted battery. Switch on the menu helper, which answers the bundle menu for you. If Android says the setting is restricted, open the phone's <b>Settings, Apps, Pap Seller</b>, tap the three dots, then <b>Allow restricted settings</b>.</p></details>
<details><summary>4. Prepare the phone</summary><p>Remove the screen lock, because the app cannot answer the menu on a locked screen. Keep the phone charging, online and in a safe place, with airtime on the Bingwa line. Do not use it for anything private.</p><p>On Tecno, Infinix, itel, Xiaomi, Oppo and Vivo phones, also allow <b>auto-start</b> for Pap Seller in the phone's settings.</p></details>
<details><summary>5. Start selling</summary><p>Tap <b>Start selling</b>, and switch selling on in your shop. The ring in the app turns green while it waits for payments. Make one small sale to your own number first.</p><p>Then you can close the app and your shop page. Selling goes on day and night until you stop it, and starts again by itself if the phone restarts.</p></details>
<details><summary>What does the app read?</summary><p>It sends us only M-Pesa messages about money received or reversed. All your other messages stay on the phone. It reads the screen only while it is sending a bundle.</p></details></div></div></div>
@endsection
