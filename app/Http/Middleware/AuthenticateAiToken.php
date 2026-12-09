<?php

namespace App\Http\Middleware;

use App\Models\AiRequest;
use App\Models\AiToken;
use App\Services\CurrentCompany;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets an outside assistant in, as the user its key stands for.
 *
 * The key is signed in as that user rather than given access of its own, so
 * the company scope, the role and every permission apply exactly as they do
 * when that person uses the screens. `abilities` narrows it further.
 *
 * Every call is written to ai_requests, successful or not, so there is a
 * record of what the assistant did.
 */
class AuthenticateAiToken
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $ability = null): Response
    {
        $plain = $this->keyFrom($request);

        if (! $plain) {
            return $this->refuse($request, null, 401, 'No key was sent. Put it in the Authorization header as "Bearer <key>".');
        }

        $token = AiToken::findByPlain($plain);

        if (! $token) {
            return $this->refuse($request, null, 401, 'That key is not valid, or it has been switched off.');
        }

        $token->loadMissing('user.roles');

        if (! $token->user || ! $token->user->is_active) {
            return $this->refuse($request, $token, 403, 'The user this key belongs to is no longer active.');
        }

        if ($ability && ! $token->allows($ability)) {
            return $this->refuse($request, $token, 403, "This key is not allowed to do that ({$ability}).");
        }

        // From here on the request is that user, with their company.
        Auth::setUser($token->user);
        $company = $token->user->companies()->where('companies.id', $token->company_id)->first();

        if (! $company) {
            return $this->refuse($request, $token, 403, 'The user this key belongs to is not in that company any more.');
        }

        app(CurrentCompany::class)->set($company);
        $request->attributes->set('ai_token', $token);

        $response = $next($request);

        $token->forceFill(['last_used_at' => now()])->saveQuietly();
        $this->record($request, $token, $response->getStatusCode(), $this->summarise($response));

        return $response;
    }

    private function keyFrom(Request $request): ?string
    {
        $header = trim((string) $request->header('Authorization'));

        if (str_starts_with(strtolower($header), 'bearer ')) {
            return trim(substr($header, 7));
        }

        // Open WebUI can be set up to send it as a plain header instead.
        return $request->header('X-AI-Key') ?: null;
    }

    private function refuse(Request $request, ?AiToken $token, int $status, string $message): Response
    {
        $this->record($request, $token, $status, $message);

        return response()->json(['error' => $message], $status);
    }

    private function record(Request $request, ?AiToken $token, int $status, ?string $result): void
    {
        AiRequest::create([
            'ai_token_id' => $token?->id,
            'company_id'  => $token?->company_id,
            'action'      => $request->method().' '.$request->path(),
            'payload'     => $this->safePayload($request),
            'status'      => $status,
            'result'      => $result ? mb_substr($result, 0, 250) : null,
        ]);
    }

    /**
     * What was asked for, minus anything that should not sit in a log.
     *
     * @return array<string, mixed>
     */
    private function safePayload(Request $request): array
    {
        return collect($request->all())
            ->except(['password', 'token', 'key', 'authorization'])
            ->take(40)
            ->all();
    }

    private function summarise(Response $response): ?string
    {
        $body = json_decode((string) $response->getContent(), true);

        if (! is_array($body)) {
            return null;
        }

        foreach (['message', 'error', 'order_number', 'id'] as $key) {
            if (isset($body[$key]) && is_scalar($body[$key])) {
                return (string) $body[$key];
            }
        }

        return isset($body['data']) && is_array($body['data'])
            ? count($body['data']).' result(s)'
            : null;
    }
}
