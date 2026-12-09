<?php

namespace App\Http\Controllers;

use App\Models\SocialCredential;
use App\Models\User;
use App\Models\WhatsappBot;
use App\Models\WhatsappContact;
use App\Models\WhatsappMessage;
use App\Models\WhatsappRule;
use App\Services\WhatsappBotEngine;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Bot de WhatsApp: el número se conecta, Meta avisa cada mensaje por webhook y el bot responde solo. */
class WhatsappController extends Controller
{
    private function graph(): string
    {
        return 'https://graph.facebook.com/' . config('meta.graph_api_version', 'v20.0');
    }

    /** Token que se pega en Meta al configurar el webhook. Derivado de APP_KEY: no hace falta otra variable. */
    public static function verifyToken(): string
    {
        return config('services.whatsapp.verify_token') ?: substr(hash_hmac('sha256', 'whatsapp-webhook', (string) config('app.key')), 0, 32);
    }

    // ── Configuración (con sesión) ─────────────────────────────────────────

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $cred = $user->socialCredential('whatsapp');

        return response()->json([
            'connection' => $cred ? [
                'connected' => true,
                'phone_number_id' => $cred->meta_user_id,
                'waba_id' => $cred->metadata['waba_id'] ?? null,
                'phone' => $cred->metadata['display_phone_number'] ?? null,
                'name' => $cred->metadata['verified_name'] ?? null,
            ] : ['connected' => false],
            'webhook' => ['url' => url('/api/whatsapp/webhook'), 'verify_token' => self::verifyToken()],
            'bot' => $this->bot($user),
            'rules' => WhatsappRule::where('user_id', $user->id)->orderBy('position')->orderBy('id')->get(),
            'templates' => collect(WhatsappBotEngine::TEMPLATES)->map(fn ($t, $key) => ['key' => $key, 'label' => $t['label'], 'rules' => array_column($t['rules'], 'name')])->values(),
            // Meta regala 1.000 mensajes de servicio al mes por número (desde oct-2026); el resto se cobra.
            'usage' => [
                'month_sent' => WhatsappMessage::where('user_id', $user->id)->where('author', '!=', 'customer')->where('created_at', '>=', now()->startOfMonth())->count(),
                'free_limit' => 1000,
            ],
        ]);
    }

    /** Crea las reglas de una plantilla; las que ya existen con el mismo nombre no se duplican. */
    public function applyTemplate(Request $request): JsonResponse
    {
        $key = $request->validate(['template' => ['required', 'in:' . implode(',', array_keys(WhatsappBotEngine::TEMPLATES))]])['template'];
        $userId = $request->user()->id;
        $existing = WhatsappRule::where('user_id', $userId)->pluck('name')->map(fn ($n) => WhatsappBotEngine::normalize($n))->all();
        $position = (int) WhatsappRule::where('user_id', $userId)->max('position');

        foreach (WhatsappBotEngine::TEMPLATES[$key]['rules'] as $r) {
            if (!in_array(WhatsappBotEngine::normalize($r['name']), $existing, true)) {
                WhatsappRule::create($r + ['user_id' => $userId, 'position' => ++$position]);
            }
        }

        return response()->json(WhatsappRule::where('user_id', $userId)->orderBy('position')->orderBy('id')->get());
    }

    // ── Bandeja: ver los chats y responder como persona ─────────────────────

    public function conversations(Request $request): JsonResponse
    {
        $contacts = WhatsappContact::where('user_id', $request->user()->id)->whereNotNull('last_inbound_at')
            ->orderByDesc('last_inbound_at')->limit(50)->get();
        $last = WhatsappMessage::whereIn('id', WhatsappMessage::selectRaw('max(id)')->whereIn('whatsapp_contact_id', $contacts->pluck('id'))->groupBy('whatsapp_contact_id'))
            ->get()->keyBy('whatsapp_contact_id');

        return response()->json($contacts->map(fn (WhatsappContact $c) => $this->contactJson($c) + [
            'last_message' => $last->get($c->id)?->only(['author', 'body', 'created_at']),
        ]));
    }

    public function messages(Request $request, WhatsappContact $contact): JsonResponse
    {
        abort_unless($contact->user_id === $request->user()->id, 404);

        return response()->json([
            'contact' => $this->contactJson($contact),
            'messages' => WhatsappMessage::where('whatsapp_contact_id', $contact->id)->latest('id')->limit(100)->get(['id', 'author', 'body', 'created_at'])->reverse()->values(),
        ]);
    }

    /** Respuesta escrita por una persona desde Teko. El bot sigue en pausa mientras la persona atiende. */
    public function reply(Request $request, WhatsappContact $contact): JsonResponse
    {
        abort_unless($contact->user_id === $request->user()->id, 404);
        $text = trim($request->validate(['text' => 'required|string|max:4096'])['text']);
        // Fuera de las 24 h desde el último mensaje del cliente, Meta solo admite plantillas aprobadas.
        if (!$contact->last_inbound_at || $contact->last_inbound_at->lt(now()->subDay())) {
            return response()->json(['error' => 'Pasaron más de 24 h desde el último mensaje del cliente: WhatsApp no permite responderle con texto libre hasta que vuelva a escribir.'], 422);
        }
        $cred = $request->user()->socialCredential('whatsapp');
        if (!$cred) {
            return response()->json(['error' => 'WhatsApp no está conectado.'], 422);
        }
        $error = $this->send($cred, $contact->wa_id, ['type' => 'text', 'text' => ['body' => $text]]);
        if ($error) {
            return response()->json(['error' => 'Meta rechazó el mensaje: ' . $error], 422);
        }

        WhatsappMessage::create(['user_id' => $contact->user_id, 'whatsapp_contact_id' => $contact->id, 'author' => 'human', 'body' => $text]);
        $minutes = max(5, (int) (WhatsappBot::where('user_id', $contact->user_id)->value('handoff_minutes') ?? 120));
        $contact->fill(['handoff_at' => null, 'paused_until' => now()->addMinutes($minutes)])->save();

        return $this->messages($request, $contact);
    }

    /** Devuelve el chat al bot: quita la pausa y el aviso de "pidió una persona". */
    public function resume(Request $request, WhatsappContact $contact): JsonResponse
    {
        abort_unless($contact->user_id === $request->user()->id, 404);
        $contact->fill(['handoff_at' => null, 'paused_until' => null, 'fallback_count' => 0])->save();

        return response()->json($this->contactJson($contact));
    }

    public function connect(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone_number_id' => ['required', 'regex:/^\d{5,20}$/'],
            'waba_id' => ['required', 'regex:/^\d{5,20}$/'],
            'access_token' => ['required', 'string', 'min:20', 'max:600'],
        ]);

        // Validar contra Meta antes de guardar: así un dato mal copiado no queda como "conectado".
        $phone = Http::timeout(15)->withToken($data['access_token'])
            ->get("{$this->graph()}/{$data['phone_number_id']}", ['fields' => 'display_phone_number,verified_name']);
        if ($phone->failed() || !$phone->json('display_phone_number')) {
            return response()->json(['error' => 'Meta rechazó los datos: ' . ($phone->json('error.message') ?? 'revisa el ID del número y el token.')], 422);
        }

        // Que Meta envíe a esta app los mensajes de esa cuenta de WhatsApp.
        $sub = Http::timeout(15)->withToken($data['access_token'])->post("{$this->graph()}/{$data['waba_id']}/subscribed_apps");
        if ($sub->failed()) {
            return response()->json(['error' => 'No se pudo suscribir la app a tu cuenta de WhatsApp: ' . ($sub->json('error.message') ?? 'revisa el ID de la cuenta (WABA) y los permisos del token.')], 422);
        }

        $request->user()->socialCredentials()->updateOrCreate(['platform' => 'whatsapp'], [
            'access_token' => $data['access_token'],
            'meta_user_id' => $data['phone_number_id'],
            'meta_username' => $phone->json('verified_name'),
            'metadata' => [
                'waba_id' => $data['waba_id'],
                'display_phone_number' => $phone->json('display_phone_number'),
                'verified_name' => $phone->json('verified_name'),
            ],
        ]);

        return $this->show($request);
    }

    public function disconnect(Request $request): JsonResponse
    {
        $request->user()->socialCredentials()->where('platform', 'whatsapp')->delete();

        return response()->json(['success' => true]);
    }

    public function updateBot(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => 'boolean',
            'timezone' => 'timezone:all',
            'business_hours' => 'nullable|array',
            'business_hours.*' => 'nullable|array|size:2',
            'business_hours.*.*' => ['string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'welcome_text' => 'nullable|string|max:1024',
            'fallback_text' => 'nullable|string|max:1024',
            'away_text' => 'nullable|string|max:1024',
            'handoff_text' => 'nullable|string|max:1024',
            'handoff_keywords' => 'nullable|array|max:20',
            'handoff_keywords.*' => 'string|max:40',
            'handoff_minutes' => 'integer|min:5|max:10080',
        ]);
        if (array_key_exists('business_hours', $data) && $data['business_hours']) {
            $data['business_hours'] = array_filter($data['business_hours'], fn ($r, $d) => $r && in_array((string) $d, ['0', '1', '2', '3', '4', '5', '6'], true) && $r[0] < $r[1], ARRAY_FILTER_USE_BOTH);
        }

        $bot = WhatsappBot::firstOrCreate(['user_id' => $request->user()->id]);
        $bot->fill($data)->save();

        return response()->json(['bot' => $this->bot($request->user())]);
    }

    public function storeRule(Request $request): JsonResponse
    {
        $rule = WhatsappRule::create($this->ruleData($request) + [
            'user_id' => $request->user()->id,
            'position' => (int) WhatsappRule::where('user_id', $request->user()->id)->max('position') + 1,
        ]);

        return response()->json($rule, 201);
    }

    public function updateRule(Request $request, WhatsappRule $rule): JsonResponse
    {
        abort_unless($rule->user_id === $request->user()->id, 404);
        $rule->fill($this->ruleData($request, partial: true))->save();

        return response()->json($rule);
    }

    public function destroyRule(Request $request, WhatsappRule $rule): JsonResponse
    {
        abort_unless($rule->user_id === $request->user()->id, 404);
        $rule->delete();

        return response()->json(['success' => true]);
    }

    /** Prueba el bot sin WhatsApp: mismo motor, estado del contacto llevado por el cliente. */
    public function simulate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'text' => 'nullable|string|max:1000',
            'reply_id' => 'nullable|string|max:60',
            'state' => 'nullable|array',
            'at' => 'nullable|date',
        ]);
        $user = $request->user();

        return response()->json(WhatsappBotEngine::decide(
            $this->bot($user),
            $this->activeRules($user->id),
            $data['state'] ?? [],
            ['text' => $data['text'] ?? '', 'reply_id' => $data['reply_id'] ?? ''],
            isset($data['at']) ? CarbonImmutable::parse($data['at']) : CarbonImmutable::now(),
        ));
    }

    // ── Webhook público de Meta ────────────────────────────────────────────

    public function verify(Request $request): Response
    {
        $ok = $request->query('hub_mode') === 'subscribe' && hash_equals(self::verifyToken(), (string) $request->query('hub_verify_token'));

        return $ok ? response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain') : response('Forbidden', 403);
    }

    public function receive(Request $request): Response
    {
        // Solo Meta firma con el secreto de la app: sin firma válida no se procesa nada.
        $secret = (string) config('meta.app_secret');
        $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $secret);
        if ($secret === '' || !hash_equals($expected, (string) $request->header('X-Hub-Signature-256'))) {
            return response('Invalid signature', 401);
        }

        // shortcut: se responde dentro de la misma petición; con mucho volumen, pasar a una cola (Laravel Queues).
        foreach ($request->input('entry', []) as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                if (($change['field'] ?? '') !== 'messages' || empty($value['messages'])) {
                    continue; // estados de entrega, etc.
                }
                try {
                    $this->handleValue($value);
                } catch (\Throwable $e) {
                    Log::error('WhatsApp webhook: ' . $e->getMessage());
                }
            }
        }

        // Siempre 200 tras validar: si no, Meta reintenta y duplicaría respuestas.
        return response('OK', 200);
    }

    private function handleValue(array $value): void
    {
        $phoneId = (string) ($value['metadata']['phone_number_id'] ?? '');
        $cred = SocialCredential::where('platform', 'whatsapp')->where('meta_user_id', $phoneId)->first();
        if (!$cred) {
            return;
        }
        $user = User::find($cred->user_id);
        $bot = $this->bot($user);
        // Los contactos se indexan por teléfono (`wa_id`) o, si falta, por BSUID (`user_id`).
        $names = collect($value['contacts'] ?? [])->mapWithKeys(fn ($c) => [(string) ($c['wa_id'] ?? $c['user_id'] ?? '') => $c['profile']['name'] ?? null]);

        foreach ($value['messages'] as $msg) {
            // Meta puede entregar el mismo mensaje dos veces.
            if (!Cache::add('wa:msg:' . ($msg['id'] ?? ''), 1, now()->addDay())) {
                continue;
            }
            // Meta omite el teléfono (`from`) si el usuario lo oculta; entonces solo viene su BSUID en `from_user_id`.
            $phone = (string) ($msg['from'] ?? '');
            $from = $phone !== '' ? $phone : (string) ($msg['from_user_id'] ?? '');
            if ($from === '') {
                Log::warning('WhatsApp inbound sin remitente: msg=' . json_encode(array_keys($msg)));
                continue;
            }
            $type = (string) ($msg['type'] ?? '');
            $incoming = match ($type) {
                'text' => ['text' => $msg['text']['body'] ?? ''],
                'interactive' => [
                    'text' => $msg['interactive']['button_reply']['title'] ?? $msg['interactive']['list_reply']['title'] ?? '',
                    'reply_id' => $msg['interactive']['button_reply']['id'] ?? $msg['interactive']['list_reply']['id'] ?? '',
                ],
                'button' => ['text' => $msg['button']['text'] ?? ''],
                default => ['text' => ''], // audio, imagen…: se trata como mensaje sin texto
            };

            $contact = WhatsappContact::firstOrCreate(['user_id' => $user->id, 'wa_id' => $from]);
            $contact->name = $names[$from] ?? $contact->name;
            WhatsappMessage::create([
                'user_id' => $user->id, 'whatsapp_contact_id' => $contact->id, 'author' => 'customer',
                'body' => ($incoming['text'] ?? '') !== '' ? $incoming['text'] : '[' . ($type ?: 'mensaje') . ']',
            ]);
            // Bot pausado: el chat igual queda en la bandeja para responderlo a mano.
            if (!$bot['enabled']) {
                $contact->fill(['last_inbound_at' => now()])->save();
                continue;
            }
            $state = [
                'welcomed_at' => $contact->welcomed_at?->toIso8601String(),
                'last_away_at' => $contact->last_away_at?->toIso8601String(),
                'paused_until' => $contact->paused_until?->toIso8601String(),
                'fallbacks' => $contact->fallback_count,
                'name' => $contact->name,
            ];
            $result = WhatsappBotEngine::decide($bot, $this->activeRules($user->id), $state, $incoming, CarbonImmutable::now());

            foreach ($result['replies'] as $reply) {
                if (!$this->send($cred, $from, $reply)) {
                    WhatsappMessage::create(['user_id' => $user->id, 'whatsapp_contact_id' => $contact->id, 'author' => 'bot', 'body' => WhatsappBotEngine::bodyOf($reply)]);
                }
            }

            $contact->fill([
                'last_inbound_at' => now(),
                'welcomed_at' => $result['state']['welcomed_at'] ?? null,
                'last_away_at' => $result['state']['last_away_at'] ?? null,
                'paused_until' => $result['state']['paused_until'] ?? null,
                'fallback_count' => $result['state']['fallbacks'] ?? 0,
                'handoff_at' => $result['matched'] === 'handoff' ? now() : $contact->handoff_at,
            ])->save();
        }
    }

    /**
     * Envía un mensaje. Los teléfonos van en `to`; los BSUID ("US.1234…", cuando el cliente oculta su número) en `recipient`.
     * Devuelve null si salió bien, o el error de Meta.
     */
    private function send(SocialCredential $cred, string $waId, array $payload): ?string
    {
        $res = Http::timeout(15)->withToken($cred->access_token)->post("{$this->graph()}/{$cred->meta_user_id}/messages", [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
        ] + (ctype_digit($waId) ? ['to' => $waId] : ['recipient' => $waId]) + $payload);
        if ($res->failed()) {
            Log::warning('WhatsApp send failed: ' . $res->body());

            return (string) ($res->json('error.message') ?? 'error desconocido');
        }

        return null;
    }

    private function contactJson(WhatsappContact $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            // Solo se muestra el teléfono; el BSUID es un identificador interno sin valor para el usuario.
            'phone' => ctype_digit($c->wa_id) ? '+' . $c->wa_id : null,
            'last_inbound_at' => $c->last_inbound_at,
            'paused' => (bool) $c->paused_until?->isFuture(),
            'handoff_at' => $c->handoff_at,
        ];
    }

    // ── Utilidades ─────────────────────────────────────────────────────────

    private function bot(User $user): array
    {
        $bot = WhatsappBot::firstOrNew(['user_id' => $user->id]);

        return [
            'enabled' => (bool) $bot->enabled,
            'timezone' => $bot->timezone ?? 'America/Santo_Domingo',
            'business_hours' => $bot->business_hours,
            'welcome_text' => $bot->welcome_text,
            'fallback_text' => $bot->fallback_text,
            'away_text' => $bot->away_text,
            'handoff_text' => $bot->handoff_text,
            'handoff_keywords' => $bot->handoff_keywords,
            'handoff_minutes' => $bot->handoff_minutes ?? 120,
            'defaults' => WhatsappBotEngine::DEFAULTS,
        ];
    }

    private function activeRules(int $userId): array
    {
        return WhatsappRule::where('user_id', $userId)->where('enabled', true)->orderBy('position')->orderBy('id')->get()->toArray();
    }

    private function ruleData(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => "$req|string|max:60",
            'enabled' => 'boolean',
            'keywords' => 'nullable|array|max:30',
            'keywords.*' => 'string|max:60',
            'reply_text' => "$req|string|max:1024",
            'buttons' => 'nullable|array|max:3',
            'buttons.*' => 'string|max:20',
            // Meta descarga el archivo desde esta URL: debe ser pública y https (imagen o PDF).
            'media_url' => ['nullable', 'url', 'starts_with:https://', 'max:500'],
            'position' => 'integer|min:0',
        ]);
    }
}
