<?php

namespace App\Http\Controllers;

use App\Enums\BundleKind;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Bundle;
use App\Models\Offer;
use App\Support\Money;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Bundles that a shop adds for itself. Only its own page shows them, and only its own phones send them. */
class ShopBundleController extends Controller
{
    private const MOST = 60;

    public function form(Request $request, ?int $bundle = null)
    {
        $agent = $request->user()->agent;
        $bundle = $bundle ? $agent->bundles()->findOrFail($bundle) : new Bundle;

        return view('agent.bundle', [
            'bundle' => $bundle,
            'price' => $bundle->exists ? $agent->offers()->where('bundle_id', $bundle->id)->value('price_cents') : null,
            'sold' => $bundle->exists && $bundle->sold(),
            // Bundles of one type mostly differ in a single step.
            'samples' => Bundle::forShop($agent)->whereNotNull('menu_steps')->orderBy('kind')->orderBy('id')->get()
                ->filter(fn (Bundle $other) => ! $other->is($bundle) && in_array(Bundle::PHONE, $other->menu_steps, true)),
        ]);
    }

    public function save(Request $request, ?int $bundle = null)
    {
        $agent = $request->user()->agent;
        $said = DB::transaction(function () use ($request, $agent, $bundle) {
            Agent::lockForUpdate()->findOrFail($agent->id);
            $bundle = $bundle ? $agent->bundles()->findOrFail($bundle) : new Bundle;
            if (! $bundle->exists && $agent->bundles()->count() >= self::MOST) {
                throw ValidationException::withMessages(['name' => 'You have '.self::MOST.' bundles of your own, which is the most a shop can add. Remove one first.']);
            }
            $data = $this->read($request, $agent, $bundle);
            // Hidden with its steps in place means that our team hid it. Then it stays hidden.
            $hidden = $bundle->exists && ! $bundle->is_active && $bundle->menu_steps;
            $new = ! $bundle->exists;

            $bundle->fill($data['bundle'])->forceFill(['agent_id' => $agent->id, 'is_active' => $data['bundle']['menu_steps'] && ! $hidden])->save();
            $agent->offers()->where('bundle_id', $bundle->id)->delete();
            if ($data['price']) {
                Offer::make(['bundle_id' => $bundle->id, 'price_cents' => $data['price'] * 100])->forceFill(['agent_id' => $agent->id])->save();
            }
            // Not the steps themselves, because they can hold a private code.
            AuditLog::record($new ? 'shop.bundle_added' : 'shop.bundle_saved', $bundle, ['name' => $bundle->title(), 'price' => $data['price'], 'steps' => count($bundle->menu_steps ?? [])]);

            return $bundle->title().match (true) {
                (bool) $hidden => ' is saved. Our team has hidden it, so it is not on sale.',
                ! $bundle->menu_steps => ' is saved. It goes on sale when you add its menu steps.',
                ! $data['price'] => ' is saved. It is not on sale, because it has no price.',
                default => ' is on sale for '.Money::kes($data['price'] * 100).'. Buy it once yourself to test it, before a customer does.',
            };
        });

        return redirect()->route('agent.offers')->with('status', $said);
    }

    public function remove(Request $request, int $bundle)
    {
        $agent = $request->user()->agent;
        $title = DB::transaction(function () use ($agent, $bundle) {
            Agent::lockForUpdate()->findOrFail($agent->id);
            $bundle = $agent->bundles()->findOrFail($bundle);
            if ($bundle->sold()) {
                throw ValidationException::withMessages(['name' => 'This bundle has orders, so it stays in your records. Leave its price empty to stop selling it.']);
            }
            $agent->offers()->where('bundle_id', $bundle->id)->delete();
            $bundle->delete();
            AuditLog::record('shop.bundle_removed', $agent, ['name' => $bundle->title()]);

            return $bundle->title();
        });

        return redirect()->route('agent.offers')->with('status', "$title is removed.");
    }

    /** @return array{bundle: array<string, mixed>, price: ?int} */
    private function read(Request $request, Agent $agent, Bundle $bundle): array
    {
        $request->merge(['steps' => $steps = Bundle::readSteps($request->input('menu_steps'))]);
        // Old orders show what the customer bought, so that part can no longer change.
        $what = $bundle->exists && $bundle->sold() ? [] : [
            'kind' => ['required', Rule::enum(BundleKind::class)],
            // These end up on a poster, a web page and a text message.
            'name' => $words = ['required', 'string', 'max:30', 'regex:/^[\pL\pN][\pL\pN .,+&\/()\-]*$/u'],
            'validity' => $words,
        ];
        $data = $request->validate($what + [
            'once_daily' => ['nullable', 'boolean'],
            'price' => [$bundle->exists ? 'nullable' : 'required', 'integer', 'min:1', 'max:100000'],
            'menu_steps' => ['nullable', 'string', 'max:1000'],
            'steps' => ['nullable', 'array', 'max:12', function (string $name, array $steps, Closure $fail) {
                if (preg_grep('/^\d+$/', $steps)) {
                    $fail('Write the words beside the number, not the number itself. If Safaricom moves its menu, the words still find the right place.');
                } elseif (count(array_keys($steps, Bundle::PHONE, true)) !== 1) {
                    $fail('Write {phone} on a line of its own, once, where the menu asks for the customer\'s number.');
                } elseif (max(array_map(mb_strlen(...), $steps)) > 60) {
                    $fail('A menu step has at most 60 letters. Write one step on each line.');
                }
            }],
        ], [
            'name.regex' => 'Write the bundle in plain letters and numbers, such as 1GB.',
            'validity.regex' => 'Write how long it is valid in plain letters and numbers, such as 1 hour.',
            'price.required' => 'Enter the price that your customer pays.',
            'price.integer' => 'Enter the price in whole shillings.',
            'steps.max' => 'A bundle has at most 12 menu steps.',
        ], ['kind' => 'type', 'name' => 'bundle', 'validity' => 'valid for']);

        $bundle = (clone $bundle)->fill(array_intersect_key($data, $what));
        $twin = Bundle::forShop($agent)->where(['kind' => $bundle->kind, 'name' => $bundle->name, 'validity' => $bundle->validity])->when($bundle->exists, fn ($q) => $q->whereKeyNot($bundle->id))->exists();
        if ($twin) {
            throw ValidationException::withMessages(['name' => $bundle->title().' is already on your list. Set its price there.']);
        }
        $price = isset($data['price']) ? (int) $data['price'] : null;
        $taken = $price ? $agent->offers()->with('bundle')->where('price_cents', $price * 100)->when($bundle->exists, fn ($q) => $q->where('bundle_id', '!=', $bundle->id))->first() : null;
        if ($taken) {
            throw ValidationException::withMessages(['price' => "{$taken->bundle->title()} already costs ".Money::kes($price * 100).'. The amount paid tells us what to send, so every price must be different.']);
        }

        return ['bundle' => array_intersect_key($data, $what) + ['once_daily' => $data['once_daily'] ?? null, 'menu_steps' => $steps], 'price' => $price];
    }
}
