<?php

namespace App\Http\Controllers;

use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Support\Phone;
use App\Support\Poster;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PosterController extends Controller
{
    public function show(Request $request)
    {
        $agent = $request->user()->agent;

        return view('agent.poster', ['agent' => $agent, 'left' => $this->left($agent)]);
    }

    public function save(Request $request)
    {
        $agent = $request->user()->agent;
        $data = $request->validate(['contact_phone' => ['required', 'string', 'max:20'], 'slogan' => ['nullable', 'string', 'max:40']]);
        if (! $phone = Phone::normalize($data['contact_phone'])) {
            throw ValidationException::withMessages(['contact_phone' => 'Enter a Kenyan mobile number, such as 0712 345 678.']);
        }
        $agent->update(['contact_phone' => $phone, 'slogan' => $data['slogan']]);
        AuditLog::record('shop.poster', $agent, ['contact' => $phone]);

        return back()->with('status', 'Poster saved.');
    }

    public function picture(Request $request)
    {
        $agent = $request->user()->agent;
        abort_if($this->left($agent), 404);

        // The font travels inside the picture, because a picture may not load anything else.
        return response()->view('poster', [
            'p' => Poster::make($agent, $agent->onSale()),
            'font' => base64_encode(file_get_contents(resource_path('fonts/gabarito.woff2'))),
        ])->header('Content-Type', 'image/svg+xml');
    }

    /** What is still missing before a poster makes sense. @return list<string> */
    private function left(Agent $agent): array
    {
        return array_keys(array_filter([
            'approval' => $agent->status !== AgentStatus::Approved,
            'number' => ! $agent->pay_number,
            'prices' => $agent->onSale()->isEmpty(),
        ]));
    }
}
