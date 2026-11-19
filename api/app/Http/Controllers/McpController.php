<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * Servidor MCP (Model Context Protocol, transporte Streamable HTTP sin estado).
 * Cada herramienta llama internamente a la API REST existente con el mismo token,
 * así la IA pasa por la misma validación y permisos que la web.
 */
class McpController extends Controller
{
    private const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    // ── Tokens personales para conectar una IA ─────────────────────────────

    public function tokens(Request $request): JsonResponse
    {
        return response()->json(['tokens' => $request->user()->tokens()
            ->where('name', 'like', 'mcp:%')->latest()->get()
            ->map(fn ($t) => ['id' => $t->id, 'name' => substr($t->name, 4), 'last_used_at' => $t->last_used_at, 'created_at' => $t->created_at])]);
    }

    public function createToken(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);
        $token = $request->user()->createToken('mcp:' . trim($data['name']), ['mcp']);

        // El valor solo se muestra esta vez; en la base queda su hash.
        return response()->json(['token' => $token->plainTextToken, 'id' => $token->accessToken->id], 201);
    }

    public function revokeToken(Request $request, int $id): JsonResponse
    {
        $deleted = $request->user()->tokens()->where('id', $id)->where('name', 'like', 'mcp:%')->delete();
        abort_unless($deleted, 404);

        return response()->json(['success' => true]);
    }

    // ── Endpoint JSON-RPC ──────────────────────────────────────────────────

    public function handle(Request $request): JsonResponse|Response
    {
        $msg = $request->json()->all();
        if (array_is_list($msg) || !isset($msg['method'])) {
            return $this->rpcError($msg['id'] ?? null, -32600, 'Petición JSON-RPC no válida.');
        }

        // Notificaciones (sin id): se aceptan sin respuesta.
        if (!array_key_exists('id', $msg)) {
            return response('', 202);
        }

        $id = $msg['id'];
        $params = $msg['params'] ?? [];

        try {
            return match ($msg['method']) {
                'initialize' => $this->rpcResult($id, [
                    'protocolVersion' => in_array($params['protocolVersion'] ?? '', self::PROTOCOL_VERSIONS, true)
                        ? $params['protocolVersion'] : self::PROTOCOL_VERSIONS[0],
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => 'teko-social', 'title' => 'Teko Social', 'version' => '1.0.0'],
                    'instructions' => 'Gestiona Teko Social: planifica el feed de Instagram/Facebook (borradores, carruseles, campañas, programación), '
                        . 'responde mensajes y comentarios, y consulta estadísticas. Empieza con get_overview. Fechas en ISO 8601. '
                        . 'Las imágenes deben ser URLs públicas (https). Antes de borrar o publicar, confirma con la persona.',
                ]),
                'ping' => $this->rpcResult($id, new \stdClass()),
                'tools/list' => $this->rpcResult($id, ['tools' => $this->tools()]),
                'tools/call' => $this->rpcResult($id, $this->callTool($request, (string) ($params['name'] ?? ''), (array) ($params['arguments'] ?? []))),
                default => $this->rpcError($id, -32601, "Método no soportado: {$msg['method']}"),
            };
        } catch (Throwable $e) {
            report($e);

            return $this->rpcError($id, -32603, 'Error interno del servidor.');
        }
    }

    // ── Herramientas ────────────────────────────────────────────────────────

    private function tools(): array
    {
        $id = ['type' => 'integer', 'description' => 'ID del post'];
        $read = ['readOnlyHint' => true, 'openWorldHint' => false];
        $write = ['readOnlyHint' => false, 'destructiveHint' => false];

        $tool = fn (string $name, string $desc, array $props = [], array $required = [], array $ann = []) => [
            'name' => $name,
            'description' => $desc,
            'inputSchema' => ['type' => 'object', 'properties' => (object) $props, 'required' => $required, 'additionalProperties' => false],
            'annotations' => $ann ?: $write,
        ];

        return [
            $tool('get_overview', 'Resumen rápido: cuentas conectadas, posts por estado, próximos programados, fallidos y campañas. Úsalo primero.', [], [], $read),
            $tool('list_posts', 'Lista posts del plan (sin los publicados por defecto). Filtra por estado o campaña.', [
                'status' => ['type' => 'string', 'enum' => ['draft', 'pending', 'failed', 'published', 'all'], 'description' => 'Por defecto: todos menos publicados'],
                'campaign_id' => ['type' => 'integer'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Por defecto 30'],
            ], [], $read),
            $tool('create_post', 'Crea un post. Sin scheduled_at queda como borrador; con fecha queda programado.', [
                'type' => ['type' => 'string', 'enum' => ['photo', 'carousel', 'reel', 'text']],
                'media_urls' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'URLs https públicas. Carrusel: 2-10'],
                'caption' => ['type' => 'string'],
                'platform' => ['type' => 'string', 'enum' => ['instagram', 'facebook', 'both'], 'description' => 'Por defecto instagram'],
                'campaign_id' => ['type' => 'integer'],
                'scheduled_at' => ['type' => 'string', 'description' => 'ISO 8601, en el futuro'],
            ], ['type']),
            $tool('update_post', 'Edita un post no publicado (texto, láminas, tipo, campaña o fecha).', [
                'id' => $id,
                'caption' => ['type' => 'string'],
                'media_urls' => ['type' => 'array', 'items' => ['type' => 'string']],
                'type' => ['type' => 'string', 'enum' => ['photo', 'carousel', 'reel', 'text']],
                'campaign_id' => ['type' => ['integer', 'null']],
                'scheduled_at' => ['type' => ['string', 'null']],
            ], ['id']),
            $tool('schedule_post', 'Programa un borrador para una fecha y hora (ISO 8601).', ['id' => $id, 'scheduled_at' => ['type' => 'string']], ['id', 'scheduled_at']),
            $tool('unschedule_post', 'Devuelve un post programado a borrador (no se publicará).', ['id' => $id], ['id']),
            $tool('auto_schedule', 'Automatización: reparte borradores en el calendario. Asigna fechas desde start_date, N posts por día a las horas indicadas, saltando las horas pasadas.', [
                'post_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'En el orden de publicación. Si se omite: todos los borradores con imagen, en el orden del feed'],
                'start_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD; por defecto mañana'],
                'times' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Horas HH:MM; por defecto ["10:00","19:00"]'],
                'days_of_week' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 6], 'description' => '0=domingo…6=sábado; por defecto todos'],
                'timezone' => ['type' => 'string', 'description' => 'Zona horaria IANA; por defecto America/Santo_Domingo'],
                'dry_run' => ['type' => 'boolean', 'description' => 'true = solo muestra el plan sin guardar'],
            ]),
            $tool('duplicate_post', 'Duplica un post como borrador nuevo.', ['id' => $id], ['id']),
            $tool('publish_post_now', 'Publica ya un post en Instagram/Facebook. Pide confirmación a la persona antes.', ['id' => $id], ['id'], ['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => true]),
            $tool('delete_post', 'Elimina un post del plan (no se puede deshacer). Pide confirmación antes.', ['id' => $id], ['id'], ['readOnlyHint' => false, 'destructiveHint' => true]),
            $tool('reorder_feed', 'Cambia el orden del feed planificado. El primer ID va arriba a la izquierda (lo próximo en salir).', [
                'ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
            ], ['ids']),
            $tool('list_campaigns', 'Lista las campañas con su número de posts.', [], [], $read),
            $tool('create_campaign', 'Crea una campaña para agrupar posts.', [
                'name' => ['type' => 'string'],
                'color' => ['type' => 'string', 'description' => 'Hex #RRGGBB'],
                'description' => ['type' => 'string'],
                'starts_on' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'ends_on' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
            ], ['name']),
            $tool('get_instagram_profile', 'Perfil de Instagram conectado: usuario, seguidores, publicaciones.', [], [], $read + ['openWorldHint' => true]),
            $tool('get_instagram_insights', 'Estadísticas de Instagram (alcance, interacciones, seguidores) de los últimos días.', [
                'days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 90, 'description' => 'Por defecto 28'],
            ], [], $read + ['openWorldHint' => true]),
            $tool('get_best_posting_times', 'Horas en que tus seguidores están más activos, para elegir cuándo publicar.', [], [], $read + ['openWorldHint' => true]),
            $tool('list_recent_media', 'Últimas publicaciones ya publicadas en Instagram (con IDs para ver comentarios).', [
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Por defecto 12'],
            ], [], $read + ['openWorldHint' => true]),
            $tool('list_comments', 'Comentarios de una publicación de Instagram.', ['media_id' => ['type' => 'string']], ['media_id'], $read + ['openWorldHint' => true]),
            $tool('reply_to_comment', 'Publica un comentario de respuesta en una publicación de Instagram.', [
                'media_id' => ['type' => 'string'], 'message' => ['type' => 'string'],
            ], ['media_id', 'message'], ['readOnlyHint' => false, 'openWorldHint' => true]),
            $tool('hide_comment', 'Oculta (o vuelve a mostrar) un comentario de Instagram.', [
                'comment_id' => ['type' => 'string'], 'hide' => ['type' => 'boolean', 'description' => 'Por defecto true'],
            ], ['comment_id'], ['readOnlyHint' => false, 'openWorldHint' => true]),
            $tool('list_conversations', 'Conversaciones del inbox (Instagram y Facebook), las más recientes primero.', [], [], $read + ['openWorldHint' => true]),
            $tool('get_conversation', 'Mensajes de una conversación.', [
                'conversation_id' => ['type' => 'string'], 'channel' => ['type' => 'string', 'enum' => ['instagram', 'facebook']],
            ], ['conversation_id', 'channel'], $read + ['openWorldHint' => true]),
            $tool('send_message', 'Envía un mensaje directo. Instagram solo permite responder dentro de 24 h desde el último mensaje de la persona.', [
                'conversation_id' => ['type' => 'string'],
                'channel' => ['type' => 'string', 'enum' => ['instagram', 'facebook']],
                'recipient_id' => ['type' => 'string', 'description' => 'participant_id de list_conversations'],
                'message' => ['type' => 'string', 'maxLength' => 1000],
            ], ['conversation_id', 'channel', 'recipient_id', 'message'], ['readOnlyHint' => false, 'openWorldHint' => true]),
        ];
    }

    private function callTool(Request $request, string $name, array $a): array
    {
        $fail = fn (string $text) => ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true];

        try {
            $result = match ($name) {
                'get_overview' => $this->overview($request),
                'list_posts' => $this->listPosts($request, $a),
                'create_post' => $this->api($request, 'POST', '/scheduled-posts', $this->only($a, ['type', 'media_urls', 'caption', 'platform', 'campaign_id', 'scheduled_at']) + [
                    'platform' => $a['platform'] ?? 'instagram',
                    'status' => empty($a['scheduled_at']) ? 'draft' : 'pending',
                    'media_urls' => $a['media_urls'] ?? [],
                ]),
                'update_post' => $this->api($request, 'PATCH', '/scheduled-posts/' . (int) $a['id'], $this->only($a, ['caption', 'media_urls', 'type', 'campaign_id', 'scheduled_at'])),
                'schedule_post' => $this->api($request, 'PATCH', '/scheduled-posts/' . (int) $a['id'], ['scheduled_at' => $a['scheduled_at'], 'status' => 'pending']),
                'unschedule_post' => $this->api($request, 'PATCH', '/scheduled-posts/' . (int) $a['id'], ['status' => 'draft']),
                'auto_schedule' => $this->autoSchedule($request, $a),
                'duplicate_post' => $this->api($request, 'POST', '/scheduled-posts/' . (int) $a['id'] . '/duplicate'),
                'publish_post_now' => $this->api($request, 'POST', '/scheduled-posts/' . (int) $a['id'] . '/publish'),
                'delete_post' => $this->api($request, 'DELETE', '/scheduled-posts/' . (int) $a['id']),
                'reorder_feed' => $this->api($request, 'POST', '/scheduled-posts/reorder', ['ids' => array_map('intval', $a['ids'] ?? [])]),
                'list_campaigns' => $this->api($request, 'GET', '/campaigns'),
                'create_campaign' => $this->api($request, 'POST', '/campaigns', $this->only($a, ['name', 'color', 'description', 'starts_on', 'ends_on'])),
                'get_instagram_profile' => $this->api($request, 'GET', '/instagram/profile'),
                'get_instagram_insights' => $this->api($request, 'GET', '/instagram/insights', ['days' => (int) ($a['days'] ?? 28)]),
                'get_best_posting_times' => $this->api($request, 'GET', '/instagram/online-followers'),
                'list_recent_media' => $this->api($request, 'GET', '/instagram/media', ['limit' => (int) ($a['limit'] ?? 12)]),
                'list_comments' => $this->api($request, 'GET', '/instagram/media/' . rawurlencode((string) $a['media_id']) . '/comments'),
                'reply_to_comment' => $this->api($request, 'POST', '/instagram/media/' . rawurlencode((string) $a['media_id']) . '/comments/reply', ['message' => $a['message'] ?? '']),
                'hide_comment' => $this->api($request, 'POST', '/instagram/comments/' . rawurlencode((string) $a['comment_id']) . '/hide', ['hide' => $a['hide'] ?? true]),
                'list_conversations' => $this->compactConversations($this->api($request, 'GET', '/messages/conversations')),
                'get_conversation' => $this->api($request, 'GET', '/messages/' . rawurlencode((string) $a['conversation_id']), ['channel' => $a['channel'] ?? 'instagram']),
                'send_message' => $this->api($request, 'POST', '/messages/send', $this->only($a, ['conversation_id', 'channel', 'recipient_id', 'message'])),
                default => null,
            };
        } catch (McpToolError $e) {
            return $fail($e->getMessage());
        }

        if ($result === null) {
            return $fail("Herramienta desconocida: {$name}");
        }

        return ['content' => [['type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]]];
    }

    // ── Automatizaciones y resúmenes ───────────────────────────────────────

    private function overview(Request $request): array
    {
        $posts = collect($this->api($request, 'GET', '/scheduled-posts'));
        $now = now();
        $status = $this->api($request, 'GET', '/auth/status');

        return [
            'connected' => [
                'instagram' => (bool) data_get($status, 'instagram.connected'),
                'facebook' => (bool) data_get($status, 'facebook.connected'),
                'facebook_page' => data_get($status, 'facebook.pageName'),
            ],
            'counts' => $posts->countBy('status')->all(),
            'next_scheduled' => $posts->where('status', 'pending')->filter(fn ($p) => $p['scheduled_at'] && $p['scheduled_at'] >= $now->toIso8601String())
                ->sortBy('scheduled_at')->take(5)->map(fn ($p) => $this->slim($p))->values(),
            'failed' => $posts->where('status', 'failed')->take(5)->map(fn ($p) => $this->slim($p) + ['error' => $p['error_message'] ?? null])->values(),
            'drafts_without_media' => $posts->where('status', 'draft')->filter(fn ($p) => empty($p['media_urls']))->count(),
            'campaigns' => collect($this->api($request, 'GET', '/campaigns'))->map(fn ($c) => [
                'id' => $c['id'], 'name' => $c['name'], 'posts' => $c['posts_count'] ?? null, 'starts_on' => $c['starts_on'] ?? null, 'ends_on' => $c['ends_on'] ?? null,
            ])->values(),
        ];
    }

    private function listPosts(Request $request, array $a): array
    {
        $status = $a['status'] ?? null;

        return collect($this->api($request, 'GET', '/scheduled-posts'))
            ->filter(fn ($p) => match ($status) {
                null => $p['status'] !== 'published',
                'all' => true,
                default => $p['status'] === $status,
            })
            ->when(isset($a['campaign_id']), fn ($c) => $c->where('campaign_id', (int) $a['campaign_id']))
            ->take(min(100, max(1, (int) ($a['limit'] ?? 30))))
            ->map(fn ($p) => $this->slim($p) + ['media_urls' => $p['media_urls'] ?? []])
            ->values()->all();
    }

    private function autoSchedule(Request $request, array $a): array
    {
        $tz = $a['timezone'] ?? 'America/Santo_Domingo';
        if (!in_array($tz, timezone_identifiers_list(), true)) {
            throw new McpToolError("Zona horaria no válida: {$tz}");
        }

        $times = $a['times'] ?? ['10:00', '19:00'];
        foreach ($times as $t) {
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) {
                throw new McpToolError("Hora no válida: {$t} (usa HH:MM)");
            }
        }
        sort($times);
        $days = $a['days_of_week'] ?? [0, 1, 2, 3, 4, 5, 6];
        if (!$days) {
            throw new McpToolError('days_of_week no puede estar vacío.');
        }

        $all = collect($this->api($request, 'GET', '/scheduled-posts'))->keyBy('id');
        $ids = isset($a['post_ids'])
            ? array_map('intval', $a['post_ids'])
            : $all->where('status', 'draft')->filter(fn ($p) => !empty($p['media_urls']))->sortBy('feed_position')->keys()->all();

        foreach ($ids as $id) {
            $p = $all->get($id);
            if (!$p || $p['status'] === 'published') {
                throw new McpToolError("El post {$id} no existe o ya está publicado.");
            }
            if (empty($p['media_urls']) && $p['type'] !== 'text') {
                throw new McpToolError("El post {$id} no tiene imagen; añádela antes de programarlo.");
            }
        }
        if (!$ids) {
            return ['scheduled' => [], 'note' => 'No hay borradores con imagen para programar.'];
        }

        $slots = self::slots(
            count($ids),
            CarbonImmutable::parse($a['start_date'] ?? now($tz)->addDay()->toDateString(), $tz)->startOfDay(),
            $times,
            $days,
            CarbonImmutable::now($tz)->addMinutes(10),
        );

        $plan = array_map(fn ($id, $when) => ['id' => $id, 'scheduled_at' => $when->toIso8601String()], $ids, $slots);
        if (!empty($a['dry_run'])) {
            return ['dry_run' => true, 'plan' => $plan];
        }

        $done = [];
        foreach ($plan as $step) {
            try {
                $this->api($request, 'PATCH', "/scheduled-posts/{$step['id']}", ['scheduled_at' => $step['scheduled_at'], 'status' => 'pending']);
                $done[] = $step;
            } catch (McpToolError $e) {
                return ['scheduled' => $done, 'stopped_at' => $step['id'], 'error' => $e->getMessage()];
            }
        }

        return ['scheduled' => $done];
    }

    /** Siguientes $n huecos de publicación: días permitidos × horas, sin pasar por fechas anteriores a $notBefore. */
    public static function slots(int $n, CarbonImmutable $start, array $times, array $days, CarbonImmutable $notBefore): array
    {
        $out = [];
        for ($day = $start; count($out) < $n && $day->diffInDays($start, true) <= 366 * 2; $day = $day->addDay()) {
            if (!in_array($day->dayOfWeek, $days, true)) {
                continue;
            }
            foreach ($times as $t) {
                [$h, $m] = array_map('intval', explode(':', $t));
                $slot = $day->setTime($h, $m);
                if ($slot->greaterThanOrEqualTo($notBefore) && count($out) < $n) {
                    $out[] = $slot;
                }
            }
        }

        return $out;
    }

    // ── Utilidades ─────────────────────────────────────────────────────────

    /** Llama a la API REST existente con el mismo token: misma validación y permisos que la web. */
    private function api(Request $outer, string $method, string $uri, array $data = []): array
    {
        $isGet = $method === 'GET';
        $sub = Request::create('/api' . $uri, $method, $isGet ? $data : [], [], [], [], $isGet ? null : json_encode($data));
        $sub->headers->set('Authorization', (string) $outer->header('Authorization'));
        $sub->headers->set('Accept', 'application/json');
        $sub->headers->set('Content-Type', 'application/json');

        $response = app()->handle($sub);
        app()->instance('request', $outer);
        $body = json_decode($response->getContent(), true);

        if ($response->getStatusCode() >= 400) {
            $msg = $body['error'] ?? $body['message'] ?? 'Error ' . $response->getStatusCode();
            if (!empty($body['errors'])) {
                $msg .= ' ' . collect($body['errors'])->flatten()->implode(' ');
            }
            throw new McpToolError(is_string($msg) ? $msg : json_encode($msg));
        }

        return is_array($body) ? $body : ['result' => $body];
    }

    private function only(array $a, array $keys): array
    {
        return array_intersect_key($a, array_flip($keys));
    }

    private function slim(array $p): array
    {
        return array_filter([
            'id' => $p['id'],
            'status' => $p['status'],
            'type' => $p['type'],
            'platform' => $p['platform'],
            'scheduled_at' => $p['scheduled_at'] ?? null,
            'campaign_id' => $p['campaign_id'] ?? null,
            'slides' => count($p['media_urls'] ?? []),
            'caption' => isset($p['caption']) ? mb_strimwidth($p['caption'], 0, 140, '…') : null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    private function compactConversations(array $data): array
    {
        return collect($data['conversations'] ?? [])->take(30)->map(fn ($c) => array_filter([
            'conversation_id' => $c['id'],
            'channel' => $c['channel'],
            'participant_id' => $c['participant_id'] ?? null,
            'participant' => $c['participant_name'] ?? null,
            'last_message' => mb_strimwidth($c['last_message'] ?? '', 0, 160, '…'),
            'updated_time' => $c['updated_time'] ?? null,
        ]))->values()->all();
    }

    private function rpcResult($id, $result): JsonResponse
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private function rpcError($id, int $code, string $message): JsonResponse
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }
}

/** Error de herramienta que se devuelve a la IA como resultado (isError), no como fallo del protocolo. */
class McpToolError extends \RuntimeException
{
}
