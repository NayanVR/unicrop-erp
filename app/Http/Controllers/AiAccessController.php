<?php

namespace App\Http\Controllers;

use App\Models\AiRequest;
use App\Models\AiToken;
use App\Models\User;
use App\Services\CurrentCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Where an admin hands an assistant a key, and sees what it has been doing. */
class AiAccessController extends Controller
{
    public function index(Request $request): Response
    {
        $companyId = app(CurrentCompany::class)->id();

        // Migrations are allowed to fail without taking the site down, so a
        // page can outrun its own tables. Say so instead of throwing.
        if (! Schema::hasTable('ai_tokens')) {
            return Inertia::render('erp/ai-access/index', [
                'pageTitle'    => 'AI Access',
                'tokens'       => [],
                'activity'     => [],
                'users'        => [],
                'allAbilities' => AiToken::ABILITIES,
                'schemaUrl'    => rtrim(config('app.url'), '/').'/api/ai/openapi.json',
                'notReady'     => true,
            ]);
        }

        return Inertia::render('erp/ai-access/index', [
            'pageTitle' => 'AI Access',
            'tokens'    => AiToken::query()
                ->with(['user:id,name', 'creator:id,name'])
                ->where('company_id', $companyId)
                ->latest('id')
                ->get()
                ->map(fn ($t) => [
                    'id'           => $t->id,
                    'name'         => $t->name,
                    'hint'         => $t->hint(),
                    'acts_as'      => $t->user?->name,
                    'abilities'    => $t->abilities,
                    'is_active'    => $t->is_active,
                    'last_used_at' => $t->last_used_at?->toIso8601String(),
                    'created_by'   => $t->creator?->name,
                    'created_at'   => $t->created_at?->toIso8601String(),
                ])->values(),
            'activity'  => AiRequest::query()
                ->with('token:id,name')
                ->where('company_id', $companyId)
                ->latest('id')
                ->limit(100)
                ->get()
                ->map(fn ($r) => [
                    'id'         => $r->id,
                    'token'      => $r->token?->name,
                    'action'     => $r->action,
                    'status'     => $r->status,
                    'result'     => $r->result,
                    'created_at' => $r->created_at?->toIso8601String(),
                ])->values(),
            'users'     => User::query()
                ->where('is_active', true)
                ->whereHas('companies', fn ($q) => $q->where('companies.id', $companyId))
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])
                ->values(),
            'allAbilities' => AiToken::ABILITIES,
            // Where to point Open WebUI.
            'schemaUrl'    => rtrim(config('app.url'), '/').'/api/ai/openapi.json',
            'notReady'     => false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = app(CurrentCompany::class)->id();

        $data = $request->validate([
            'name'        => ['required', 'string', 'max:100'],
            'user_id'     => ['required', 'integer', Rule::exists('users', 'id')],
            'abilities'   => ['required', 'array', 'min:1'],
            'abilities.*' => ['required', 'string', Rule::in(array_keys(AiToken::ABILITIES))],
        ]);

        // A key can only stand for someone already in this company.
        $belongs = User::query()
            ->whereKey($data['user_id'])
            ->whereHas('companies', fn ($q) => $q->where('companies.id', $companyId))
            ->exists();

        abort_unless($belongs, 422, 'That user is not in this company.');

        $issued = AiToken::issue(
            $companyId,
            (int) $data['user_id'],
            $data['name'],
            $data['abilities'],
            $request->user()?->id,
        );

        // Shown once, right now. Only the hash is kept.
        return redirect()->back()->with('new_ai_key', [
            'name' => $issued['token']->name,
            'key'  => $issued['plain'],
        ]);
    }

    public function update(Request $request, AiToken $aiToken): RedirectResponse
    {
        $this->assertSameCompany($aiToken);

        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        $aiToken->update(['is_active' => $data['is_active']]);

        return redirect()->back()->with(
            'success',
            $data['is_active'] ? "\"{$aiToken->name}\" switched back on." : "\"{$aiToken->name}\" switched off.",
        );
    }

    public function destroy(Request $request, AiToken $aiToken): RedirectResponse
    {
        $this->assertSameCompany($aiToken);

        $name = $aiToken->name;
        $aiToken->delete();

        return redirect()->back()->with('success', "\"{$name}\" deleted. Anything using it stops working now.");
    }

    private function assertSameCompany(AiToken $token): void
    {
        abort_unless($token->company_id === app(CurrentCompany::class)->id(), 404);
    }
}
